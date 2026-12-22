<?php

namespace App\Jobs\Ecom;

use App\Models\SyncMapping;
use App\Models\SyncQueueState;
use App\Services\ChannelMappingService;
use App\Services\Ecom\EcomInterface;
use App\Services\SettingsService;
use App\Services\Sync\EntityPairScope;
use App\Services\Sync\InventoryItemCatalog;
use App\Services\Sync\InventorySyncService;
use App\Services\Sync\SyncEntityState;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Pull inventory levels from Shopify and store as pending.
 * Used when inventory_sync_mode = ecom_to_erp (Shopify → Odoo).
 * Post Stock button then pushes pending rows to Odoo.
 */
class FetchEcomInventoryJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct()
    {
        $this->onQueue('sync');
    }

    public function handle(EcomInterface $ecom, SettingsService $settings): void
    {
        $state  = SyncQueueState::forType('inventory');
        $driver = $ecom->driverName();

        Log::info("FetchEcomInventoryJob [{$driver}]: fetching inventory levels from Shopify");

        $locationId = app(ChannelMappingService::class)->defaultShopifyWarehouseLocationId();

        if (!$locationId) {
            Log::error("FetchEcomInventoryJob [{$driver}]: no Shopify warehouse location configured — aborting.");
            $state->update(['notes' => 'error:no_location_id', 'last_poll_at' => now()]);
            return;
        }

        [$inventoryItemIds, $itemToProduct] = InventoryItemCatalog::collectForDriver($driver, $ecom);

        if (empty($inventoryItemIds)) {
            $productCount = SyncMapping::where('entity_type', 'product')
                ->where('ecom_driver', $driver)
                ->whereNotNull('ecom_id')
                ->count();

            $note = $productCount > 0
                ? 'error:no_tracked_inventory'
                : 'error:fetch_products_first';

            Log::info("FetchEcomInventoryJob [{$driver}]: no inventory item IDs found ({$note}).");
            $state->update(['notes' => $note, 'last_poll_at' => now()]);
            return;
        }

        $inventoryItemIds = array_values(array_unique($inventoryItemIds));
        $chunks           = array_chunk($inventoryItemIds, 100);
        $stored           = 0;
        $skipped          = 0;
        $reported         = 0;

        $inventorySync = app(InventorySyncService::class);

        foreach ($chunks as $chunk) {
            $levels    = $ecom->getInventoryLevels($chunk, $locationId);
            $reported += count($levels);

            foreach ($levels as $level) {
                $inventoryItemId = $inventorySync->resolveSyncEntityEcomId($level);
                if (!$inventoryItemId) {
                    continue;
                }

                $existing = SyncMapping::findStoreEntityRow('inventory', [
                    'ecom_id'     => $inventoryItemId,
                    'ecom_driver' => $driver,
                ], 'ecom_to_erp');

                // Each ERP keeps its own copy of the stock: compare with this pair's row, not another ERP's.
                if (app(\App\Services\ConnectorAccountContext::class)->erpAccountId()) {
                    $existing = SyncMapping::findForAccountStrict('inventory', [
                        'ecom_id'     => $inventoryItemId,
                        'ecom_driver' => $driver,
                    ]);
                }

                $productEcomId = $itemToProduct[$inventoryItemId]['ecom_id'] ?? null;
                $templateErpId = null;

                if ($productEcomId) {
                    $productRow = SyncMapping::findForAccountStrict('product', [
                        'ecom_id'     => (string) $productEcomId,
                        'ecom_driver' => $driver,
                    ]);
                    $templateErpId = filled($productRow?->erp_id) ? (string) $productRow->erp_id : null;
                }

                $levelMeta = $inventorySync->buildMappingSourcePayload($level, $locationId, array_filter([
                    'product_ecom_id'  => $productEcomId,
                    'sku'              => $itemToProduct[$inventoryItemId]['sku'] ?? null,
                    'template_erp_id'  => $templateErpId,
                ], fn ($v) => $v !== null && $v !== ''));

                if ($existing && !SyncEntityState::inventorySourceChanged($existing, $levelMeta, 'ecom_to_erp')) {
                    EntityPairScope::pruneInvalidRows('inventory', 'ecom_to_erp', [
                        'ecom_id'     => $inventoryItemId,
                        'ecom_driver' => $driver,
                    ]);
                    $skipped++;
                    continue;
                }

                $changed = SyncEntityState::markFetched(
                    'inventory',
                    ['ecom_id' => $inventoryItemId, 'ecom_driver' => $driver],
                    $levelMeta,
                    $existing,
                    'ecom_to_erp'
                );

                EntityPairScope::pruneInvalidRows('inventory', 'ecom_to_erp', [
                    'ecom_id'     => $inventoryItemId,
                    'ecom_driver' => $driver,
                ]);

                if ($changed) {
                    $stored++;
                } else {
                    $skipped++;
                }
            }
        }

        $ctx           = app(\App\Services\ConnectorAccountContext::class);
        $ecomAccountId = $ctx->ecomAccountId();

        $ecomToErpDirections = ['ecom_to_erp', 'shopify_to_erp', 'shopify_to_odoo'];

        if ($inventoryItemIds !== []) {
            SyncMapping::query()
                ->where('entity_type', 'inventory')
                ->where('ecom_driver', $driver)
                ->whereIn('last_sync_direction', $ecomToErpDirections)
                ->when($ecomAccountId, fn ($q) => $q->where('ecom_account_id', $ecomAccountId))
                ->whereNotIn('ecom_id', $inventoryItemIds)
                ->delete();
        }

        $rowCount      = SyncMapping::query()
            ->where('entity_type', 'inventory')
            ->where('ecom_driver', $driver)
            ->whereIn('last_sync_direction', $ecomToErpDirections)
            ->when($ecomAccountId, fn ($q) => $q->where('ecom_account_id', $ecomAccountId))
            ->count();

        if ($stored === 0 && $rowCount === 0 && $inventoryItemIds !== [] && $reported === 0) {
            // The ecommerce side / 3PL answered but holds no stock for these products yet.
            $notes = 'error:no_stock_reported';
        } elseif ($stored === 0 && $rowCount === 0 && $inventoryItemIds !== []) {
            $notes = 'error:fetch_products_first';
        } else {
            $notes = $stored === 0 ? 'nothing_changed' : "fetched:{$stored}";
            if ($skipped > 0) {
                $notes .= ":skipped:{$skipped}";
            }
        }

        $state->update([ 
            'last_ecom_write_date' => now()->toIso8601String(),
            'last_poll_at'         => now(),
            'notes'                => $notes,
        ]);

        Log::info("FetchEcomInventoryJob [{$driver}]: stored={$stored} skipped={$skipped}");
    }
}
