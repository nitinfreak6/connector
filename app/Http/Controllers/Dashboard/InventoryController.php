<?php

namespace App\Http\Controllers\Dashboard;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Dashboard\Concerns\HandlesAjaxSyncResponses;
use App\Jobs\Ecom\PushInventoryToEcomJob;
use App\Jobs\Erp\FetchErpInventoryJob;
use App\Support\ErpId;
use App\Models\ProductCache;
use App\Models\SyncLog;
use App\Models\SyncMapping;
use App\Models\SyncQueueState;
use App\Services\SettingsService;
use App\Services\Sync\InventorySyncService;
use App\Services\Sync\SyncEntityState;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class InventoryController extends Controller
{
    use HandlesAjaxSyncResponses;
    use Concerns\ResolvesSyncEntityMapping;
    use Concerns\RunsForAllConnectorAccounts;
    use Concerns\ResolvesSyncListingContext;

    public function __construct(private readonly SettingsService $settings) {}

    public function index(Request $request)
    {
        if ($redirect = $this->redirectIfStaleListingDirection($request, 'inventory', 'dashboard.inventory')) {
            return $redirect;
        }

        $ctx = $this->listingContext($request);
        $variants = $this->queryInventory($ctx);

        return view('dashboard.inventory', array_merge($ctx, [
            'variants' => $variants,
        ]));
    }

    public function rows(Request $request): JsonResponse
    {
        $ctx = $this->listingContext($request);

        return response()->json([
            'html' => $this->renderInventoryRowsHtml($this->queryInventory($ctx), $ctx),
        ]);
    }

    public function fetchStock(Request $request)
    {
        $syncMode = $this->settings->inventorySyncMode();

        if (!$request->attributes->get('_account_loop')) {
            if ($syncMode === 'ecom_to_erp') {
                return $this->forAllEntityEcomStores($request, 'inventory', 'ecom_to_erp', function ($req) {
                    $req->attributes->set('_account_loop', true);

                    return $this->fetchStock($req);
                });
            }

            return $this->forAllEntityPairs($request, 'inventory', 'erp_to_ecom', function ($req) {
                $req->attributes->set('_account_loop', true);

                return $this->fetchStock($req);
            });
        }

        try {
            if ($syncMode === 'ecom_to_erp') {
                \App\Jobs\Ecom\FetchEcomInventoryJob::dispatchSync();
            } else {
                FetchErpInventoryJob::dispatchSync(autoPush: false);
            }

            $notes = trim((string) (SyncQueueState::forType('inventory')->fresh()->notes ?? ''));

            if (str_starts_with($notes, 'error:')) {
                return match ($notes) {
                    'error:fetch_products_first' => $this->syncActionResponse(
                        $request,
                        'error',
                        'No products with inventory items found. Fetch products from '
                            . $this->settings->ecomDisplayName()
                            . ' first, then fetch stock again.',
                        ['fetched' => 0],
                        redirectRoute: 'dashboard.inventory'
                    ),
                    'error:no_stock_reported' => $this->syncActionResponse(
                        $request,
                        'warning',
                        $this->settings->ecomDisplayName()
                            . ' has no stock for these products yet. Nothing was changed in '
                            . $this->settings->erpDisplayName() . '.',
                        ['fetched' => 0],
                        redirectRoute: 'dashboard.inventory'
                    ),
                    'error:no_tracked_inventory' => $this->syncActionResponse(
                        $request,
                        'error',
                        'Products are fetched but none have tracked inventory items in '
                            . $this->settings->ecomDisplayName()
                            . '. Enable inventory tracking on product variants in Shopify, then fetch stock again.',
                        ['fetched' => 0],
                        redirectRoute: 'dashboard.inventory'
                    ),
                    'error:no_location_id' => $this->syncActionResponse(
                        $request,
                        'error',
                        'No Shopify location configured. Add shopify_location_id in Settings or Channel Mapping → Warehouse.',
                        ['fetched' => 0],
                        redirectRoute: 'dashboard.inventory'
                    ),
                    'error:no_synced_products' => $this->syncActionResponse(
                        $request,
                        'error',
                        'No products synced for this store×ERP pair. Push products to '
                            . $this->settings->ecomDisplayName()
                            . ' first, then fetch stock.',
                        ['fetched' => 0],
                        redirectRoute: 'dashboard.inventory'
                    ),
                    'error:no_variants' => $this->syncActionResponse(
                        $request,
                        'error',
                        'Synced products exist but no variants were found in '
                            . $this->settings->erpDisplayName()
                            . '. Check that product ERP IDs are valid for this ERP account.',
                        ['fetched' => 0],
                        redirectRoute: 'dashboard.inventory'
                    ),
                    'error:no_warehouse_mapping' => $this->syncActionResponse(
                        $request,
                        'error',
                        'No warehouse mapping for this store×ERP pair. Add an active warehouse mapping in Channel Mapping, then fetch stock again.',
                        ['fetched' => 0],
                        redirectRoute: 'dashboard.inventory'
                    ),
                    'error:quants_missing_erp_id' => $this->syncActionResponse(
                        $request,
                        'error',
                        'Stock rows were read from '
                            . $this->settings->erpDisplayName()
                            . ' but could not be stored (missing product reference). Add an inventory field config for the product identity field (e.g. product_id or item_code), then fetch again.',
                        ['fetched' => 0],
                        redirectRoute: 'dashboard.inventory'
                    ),
                    default => $this->syncActionResponse(
                        $request,
                        'error',
                        'Fetch stock failed: ' . $notes,
                        ['fetched' => 0],
                        redirectRoute: 'dashboard.inventory'
                    ),
                };
            }

            if ($notes === 'nothing_changed' || str_starts_with($notes, 'nothing_changed:') || str_starts_with($notes, 'fetched:0') || $notes === '') {
                $source = $syncMode === 'ecom_to_erp'
                    ? $this->settings->ecomDisplayName()
                    : $this->settings->erpDisplayName();
                $skippedNote = '';
                if (preg_match('/:skipped:(\d+)/', $notes, $skipMatch) && (int) ($skipMatch[1] ?? 0) > 0) {
                    $skippedNote = ' (' . $skipMatch[1] . ' unchanged skipped)';
                }

                $hasRows = SyncMapping::where('entity_type', 'inventory')
                    ->whereIn('last_sync_direction', $this->inventoryLastSyncDirections($syncMode))
                    ->exists();

                return $this->syncActionResponse(
                    $request,
                    'info',
                    'No stock changes in ' . $source . ' since last fetch.' . $skippedNote,
                    ['fetched' => 0, 'refresh_table' => $hasRows],
                    redirectRoute: 'dashboard.inventory'
                );
            }

            if (preg_match('/^fetched:(\d+)(?::skipped:(\d+))?/', $notes, $m)) {
                $fetched = (int) ($m[1] ?? 0);
                $skipped = isset($m[2]) ? ' (' . $m[2] . ' unchanged skipped)' : '';
                $pushTo  = $syncMode === 'ecom_to_erp'
                    ? $this->settings->erpDisplayName()
                    : $this->settings->ecomDisplayName();

                return $this->syncActionResponse(
                    $request,
                    $fetched > 0 ? 'success' : 'info',
                    "{$fetched} stock update(s) fetched{$skipped}. Click Post to push to {$pushTo}.",
                    ['fetched' => $fetched, 'refresh_table' => $fetched > 0],
                    redirectRoute: 'dashboard.inventory'
                );
            }

            return $this->syncActionResponse(
                $request,
                'error',
                'Fetch stock failed: ' . ($notes !== '' ? $notes : 'Unknown fetch state — check storage/logs/laravel.log.'),
                ['fetched' => 0],
                redirectRoute: 'dashboard.inventory'
            );
        } catch (\Throwable $e) {
            return $this->syncActionResponse(
                $request,
                'error',
                'Fetch stock failed: ' . $this->syncErrorMessage($e),
                status: 500,
                redirectRoute: 'dashboard.inventory'
            );
        }
    }

    public function postStock(Request $request)
    {
        $syncMode = $this->settings->inventorySyncMode();

        if (!$request->attributes->get('_account_loop')) {
            return $this->forAllEntityPairs($request, 'inventory', $syncMode, function ($req) {
                $req->attributes->set('_account_loop', true);

                return $this->postStock($req);
            });
        }

        try {
            $this->ensurePendingInventoryPairMappings();

            $syncMode  = $this->settings->inventorySyncMode();
            $erpDriver = $this->settings->erpDriver();
            $ctx       = app(\App\Services\ConnectorAccountContext::class);

            if ($syncMode === 'ecom_to_erp') {
                $pending = SyncMapping::where('entity_type', 'inventory')
                    ->whereIn('last_sync_direction', $this->inventoryLastSyncDirections('ecom_to_erp'))
                    ->whereIn('ecom_status', SyncEntityState::PUSHABLE_STATUSES)
                    ->whereNotNull('ecom_id')
                    ->when($ctx->ecomAccountId(), fn ($q) => $q->where('ecom_account_id', $ctx->ecomAccountId()))
                    ->when($ctx->erpAccountId(), function ($q) use ($ctx) {
                        $q->where(function ($inner) use ($ctx) {
                            $inner->where('erp_account_id', $ctx->erpAccountId())
                                ->orWhereNull('erp_account_id');
                        });
                    })
                    ->get();
            } else {
                $pending = SyncMapping::where('entity_type', 'inventory')
                    ->where('last_sync_direction', 'erp_to_ecom')
                    ->whereIn('ecom_status', SyncEntityState::PUSHABLE_STATUSES)
                    ->whereNotNull('erp_id')
                    ->where('erp_driver', $erpDriver)
                    ->when($ctx->erpAccountId(), fn ($q) => $q->where('erp_account_id', $ctx->erpAccountId()))
                    ->where(function ($q) use ($ctx) {
                        $q->whereNull('ecom_account_id');
                        if ($ctx->ecomAccountId()) {
                            $q->orWhere('ecom_account_id', $ctx->ecomAccountId());
                        }
                    })
                    ->orderBy('id')
                    ->get()
                    ->unique('erp_id');
            }

            if ($pending->isEmpty()) {
                $failedCount = SyncMapping::where('entity_type', 'inventory')
                    ->where('ecom_status', SyncEntityState::STATUS_FAILED)
                    ->when($ctx->erpAccountId(), fn ($q) => $q->where('erp_account_id', $ctx->erpAccountId()))
                    ->when($ctx->ecomAccountId(), function ($q) use ($ctx) {
                        $q->where(function ($inner) use ($ctx) {
                            $inner->where('ecom_account_id', $ctx->ecomAccountId())
                                ->orWhereNull('ecom_account_id');
                        });
                    })
                    ->count();

                $message = $failedCount > 0
                    ? 'No pushable stock updates found. Failed rows must be retried — click Post again after deploying fixes, or run Fetch Stock first.'
                    : 'No stock updates to push. Run Fetch first.';

                return $this->syncActionResponse(
                    $request,
                    'info',
                    $message,
                    redirectRoute: 'dashboard.inventory'
                );
            }

            $pushed = 0;
            $failed = 0;

            foreach ($pending as $mapping) {
                $quant = $mapping->payload();

                if (empty($quant)) {
                    $mapping->update([
                        'ecom_status'  => SyncEntityState::STATUS_FAILED,
                        'sync_message' => 'No inventory payload stored — run Fetch Stock again.',
                    ]);
                    $failed++;
                    continue;
                }

                try {
                    if ($syncMode === 'ecom_to_erp') {
                        \App\Jobs\Ecom\PushInventoryToErpJob::dispatchSync($quant);
                    } else {
                        $keys = [
                            'erp_id'     => (string) $mapping->erp_id,
                            'erp_driver' => $erpDriver,
                        ];
                        $accountMapping = SyncMapping::claimErpFetchForCurrentPair('inventory', $keys) ?? $mapping;
                        PushInventoryToEcomJob::dispatchSync($quant, $accountMapping->id);
                    }
                    $pushed++;
                } catch (\Throwable $e) {
                    \Illuminate\Support\Facades\Log::error('postStock: failed: ' . $e->getMessage());
                    $mapping->update([
                        'ecom_status'  => SyncEntityState::STATUS_FAILED,
                        'sync_message' => \App\Services\Sync\SyncErrorFormatter::short($e) ?? $e->getMessage(),
                    ]);
                    $failed++;
                }
            }

            if ($pushed === 0 && $failed === 0) {
                return $this->syncActionResponse(
                    $request,
                    'info',
                    'No stock updates to push.',
                    redirectRoute: 'dashboard.inventory'
                );
            }

            $dest = $this->settings->inventorySyncMode() === 'ecom_to_erp'
                ? $this->settings->erpDisplayName()
                : $this->settings->ecomDisplayName();
            $msg = "{$pushed} stock update(s) pushed to {$dest}.";
            if ($failed) {
                $msg .= " {$failed} failed — check Message column.";
            }

            return $this->syncActionResponse(
                $request,
                $failed ? 'warning' : 'success',
                $msg,
                ['refresh_table' => true],
                redirectRoute: 'dashboard.inventory'
            );
        } catch (\Throwable $e) {
            return $this->syncActionResponse(
                $request,
                'error',
                'Post stock failed: ' . $this->syncErrorMessage($e),
                status: 500,
                redirectRoute: 'dashboard.inventory'
            );
        }
    }

    public function fetchStockSingle(Request $request, string $id)
    {
        $ctx = $this->listingContext($request);
        $this->bindAccountContextFromRequest($request);

        try {
            if ($this->settings->inventorySyncMode() === 'ecom_to_erp') {
                return $this->fetchStockSingleFromEcom($request, $id, $ctx);
            }

            return $this->fetchStockSingleFromErp($request, ErpId::normalize($id), $ctx);
        } catch (\Throwable $e) {
            return $this->syncActionResponse(
                $request,
                'error',
                'Fetch stock failed: ' . $this->syncErrorMessage($e),
                status: 500,
                redirectRoute: 'dashboard.inventory'
            );
        }
    }

    public function postStockSingle(Request $request, string $id)
    {
        $ctx = $this->listingContext($request);
        $this->bindAccountContextFromRequest($request);

        try {
            if ($this->settings->inventorySyncMode() === 'ecom_to_erp') {
                return $this->postStockSingleToErp($request, $id, $ctx);
            }

            return $this->postStockSingleToEcom($request, ErpId::normalize($id), $ctx);
        } catch (\Throwable $e) {
            $mapping = $this->findInventoryMapping($id, $request);

            return $this->syncActionResponse(
                $request,
                'error',
                'Push failed: ' . $this->syncErrorMessage($e),
                $mapping ? $this->inventoryRowPayload($ctx, $mapping) : [],
                redirectRoute: 'dashboard.inventory'
            );
        }
    }

    public function stockInfo(Request $request, string $id)
    {
        return $this->renderStockInfo($id, $request);
    }

    // ── Private helpers ───────────────────────────────────────────────────

    private function listingContext(Request $request): array
    {
        $filters = $this->syncListingFilters($request, 'inventory');
        $filters['perPage'] = (int) $request->input('per_page', 50);

        return $filters;
    }

    /** @return list<string> */
    private function inventoryLastSyncDirections(?string $syncMode = null, ?string $listingDirection = null): array
    {
        $syncMode = $syncMode ?? $this->settings->inventorySyncMode();

        if ($syncMode === 'bidirectional' && $listingDirection) {
            return in_array($listingDirection, ['ecom_to_erp', 'shopify_to_erp', 'shopify_to_odoo'], true)
                ? ['ecom_to_erp', 'shopify_to_erp', 'shopify_to_odoo']
                : ['erp_to_ecom', 'odoo_to_shopify', 'erp_to_shopify'];
        }

        return $syncMode === 'ecom_to_erp'
            ? ['ecom_to_erp', 'shopify_to_erp', 'shopify_to_odoo']
            : ['erp_to_ecom', 'odoo_to_shopify', 'erp_to_shopify'];
    }

    private function queryInventory(array $ctx)
    {
        $query = SyncMapping::where('sync_mappings.entity_type', 'inventory')
            ->with(['ecomAccount', 'erpAccount'])
            ->orderByDesc('sync_mappings.last_synced_at');

        $direction = $ctx['direction'] ?? $this->settings->listDirectionForEntity('inventory');
        $query->whereIn(
            'sync_mappings.last_sync_direction',
            $this->inventoryLastSyncDirections($ctx['syncMode'] ?? null, $direction)
        );

        \App\Services\Sync\EntityPairScope::applyListingFilter($query, 'inventory', $direction);

        if (($ctx['syncMode'] ?? $this->settings->inventorySyncMode()) === 'ecom_to_erp') {
            $currentItemIds = \App\Services\Sync\InventoryItemCatalog::collectItemIdsForConfiguredStores(
                $this->settings->ecomDriver(),
                $direction
            );

            if ($currentItemIds !== []) {
                $query->whereIn('sync_mappings.ecom_id', $currentItemIds);
            }
        }

        if (($ctx['status'] ?? 'all') !== 'all' && ($ctx['status'] ?? '') !== '') {
            $status = $ctx['status'];
            if (in_array($status, ['sent', 'success', 'synced'], true)) {
                $query->whereIn('ecom_status', SyncEntityState::SYNCED_ALIASES);
            } elseif ($status === 'pending') {
                $query->where(function ($q) {
                    $q->whereIn('ecom_status', [SyncEntityState::STATUS_PENDING, SyncEntityState::STATUS_FAILED])
                      ->orWhereNull('ecom_status');
                });
            } else {
                $query->where('ecom_status', $status);
            }
        }

        if (!empty($ctx['search'])) {
            $search = $ctx['search'];
            $query->where(function ($q) use ($search) {
                $q->where('erp_id', 'like', "%{$search}%")
                  ->orWhere('ecom_id', 'like', "%{$search}%");
            });
        }

        $perPage = max(10, min(100, $ctx['perPage'] ?? 50));

        return $query->paginate($perPage)->withQueryString()->through(
            fn ($mapping) => $this->enrichInventoryMapping($mapping)
        );
    }

    private function enrichInventoryMapping(SyncMapping $mapping): SyncMapping
    {
        $meta = $mapping->payload() ?? [];

        $productMapping = $this->findProductMappingForInventoryRow($mapping, $meta);
        $cache          = $this->findProductCacheForInventoryRow($mapping, $productMapping);

        if ($productMapping?->erp_id && filled($productMapping->erp_id)) {
            $mapping->erp_id = (string) $productMapping->erp_id;
        }

        if ($productMapping?->hasPayload()) {
            $pmMeta  = $productMapping->payload() ?? [];
            $product = is_array($pmMeta['product'] ?? null) ? $pmMeta['product'] : $pmMeta;
            $mapping->product_name = $product['title'] ?? $product['name'] ?? $mapping->product_name ?? null;
            $variants              = $product['variants'] ?? $pmMeta['variants'] ?? [];
            $mapping->sku          = $meta['sku']
                ?? ($variants[0]['sku'] ?? null)
                ?? $pmMeta['default_code']
                ?? $mapping->sku
                ?? null;
        }

        if ($cache) {
            $mapping->product_name = $mapping->product_name ?? $cache->name ?? '—';
            $mapping->sku          = $mapping->sku ?? $cache->default_code ?? '—';
        }

        if (!$productMapping) {
            if (! empty($meta['erp_product_name'])) {
                $mapping->product_name = (string) $meta['erp_product_name'];
            }
            if (! empty($meta['erp_product_sku'])) {
                $mapping->sku = (string) $meta['erp_product_sku'];
            }
        }

        if (! isset($mapping->product_name) || $mapping->product_name === null || $mapping->product_name === '') {
            $displayId = $meta['template_erp_id'] ?? $mapping->erp_id ?? $mapping->ecom_id;
            $mapping->product_name = 'Product #' . $displayId;
        }
        if (! isset($mapping->sku) || $mapping->sku === null || $mapping->sku === '') {
            $mapping->sku = '—';
        }

        $meta = $mapping->payload() ?? [];
        $inventorySyncService = app(InventorySyncService::class);
        $mapping->erp_qty = $this->settings->inventorySyncMode() === 'ecom_to_erp'
            ? $inventorySyncService->qtyFromStoredPayloadForMapping($mapping, $meta)
            : $inventorySyncService->withMappingAccountContext(
                $mapping,
                'erp_to_ecom',
                fn () => $inventorySyncService->qtyFromErpQuantPayload($meta)
            ) ?? SyncEntityState::displayInventoryQty($meta, $this->settings->inventorySyncMode());
        $mapping->shopify_location_id = $this->settings->inventorySyncMode() === 'ecom_to_erp'
            ? $inventorySyncService->shopifyLocationFromStoredPayloadForMapping($mapping, $meta)
            : ($meta['shopify_location_id'] ?? null);
        $mapping->erp_location_id = $inventorySyncService->erpLocationForMapping($mapping, $meta);

        $mapping->display_status = filled($mapping->sync_message)
            ? SyncEntityState::STATUS_FAILED
            : SyncEntityState::displayStatus($mapping);
        $mapping->display_message = $mapping->display_status === SyncEntityState::STATUS_SENT
            ? null
            : $mapping->sync_message;

        return $mapping;
    }

    private function findProductMappingForInventoryRow(SyncMapping $mapping, array $meta): ?SyncMapping
    {
        $inventorySync = app(InventorySyncService::class);
        $driver        = $mapping->ecom_driver ?? $this->settings->ecomDriver();

        $productEcomId = trim((string) ($meta['product_ecom_id'] ?? ''));

        if ($productEcomId === '' && filled($mapping->ecom_id)) {
            $linked = $inventorySync->withMappingAccountContext(
                $mapping,
                'ecom_to_erp',
                fn () => \App\Services\Sync\InventoryItemCatalog::productForInventoryItem(
                    (string) $mapping->ecom_id,
                    $driver
                )
            );
            $productEcomId = trim((string) ($linked['ecom_id'] ?? ''));
        }

        if ($productEcomId === '') {
            return null;
        }

        $query = SyncMapping::query()
            ->where('entity_type', 'product')
            ->where('ecom_id', $productEcomId)
            ->where('ecom_driver', $driver);

        if ($mapping->erp_account_id) {
            $query->where('erp_account_id', $mapping->erp_account_id);
        }
        if ($mapping->ecom_account_id) {
            $query->where('ecom_account_id', $mapping->ecom_account_id);
        }

        return $query->orderByDesc('last_synced_at')->first();
    }

    private function findProductCacheForInventoryRow(
        SyncMapping $mapping,
        ?SyncMapping $productMapping,
    ): ?ProductCache {
        if ($productMapping?->ecom_id) {
            $cache = ProductCache::query()
                ->where(function ($q) use ($productMapping) {
                    $q->where('ecom_product_id', $productMapping->ecom_id)
                        ->orWhere('shopify_product_id', $productMapping->ecom_id);
                })
                ->first();

            if ($cache) {
                return $cache;
            }
        }

        if (!$productMapping?->erp_id) {
            return null;
        }

        $erpCol = ProductCache::erpIdColumn();
        $erpRef = (string) $productMapping->erp_id;

        $query = ProductCache::query()->where(function ($q) use ($erpCol, $erpRef) {
            $q->where($erpCol, $erpRef)->orWhere('odoo_id', $erpRef);
        });

        if (ProductCache::hasErpAccountColumn() && $mapping->erp_account_id) {
            $query->where('erp_account_id', $mapping->erp_account_id);
        }

        return $query->first();
    }

    private function renderInventoryRowsHtml($variants, array $ctx): string
    {
        return view('dashboard.partials.inventory-table-rows', array_merge($ctx, [
            'variants' => $variants,
        ]))->render();
    }

    private function renderInventoryRowHtml(SyncMapping $mapping, array $ctx): string
    {
        $rowId = 'erp-' . ($mapping->erp_id ?? $mapping->ecom_id ?? 'unknown');

        if ($ctx['syncMode'] === 'ecom_to_erp') {
            $rowId = 'ecom-' . ($mapping->ecom_id ?? $mapping->erp_id ?? 'unknown');
        }

        return view('dashboard.partials.inventory-table-row', array_merge($ctx, [
            'mapping'  => $mapping,
            'rowIndex' => abs(crc32($rowId)),
        ]))->render();
    }

    private function inventoryRowPayload(array $ctx, SyncMapping $mapping): array
    {
        $mapping = $this->enrichInventoryMapping($mapping->fresh());

        $rowId = $ctx['syncMode'] === 'ecom_to_erp'
            ? 'ecom-' . ($mapping->ecom_id ?? 'unknown')
            : 'erp-' . ($mapping->erp_id ?? 'unknown');

        return [
            'row_id'   => $rowId,
            'row_html' => $this->renderInventoryRowHtml($mapping, $ctx),
        ];
    }

    private function ensurePendingInventoryPairMappings(): void
    {
        $ctx = app(\App\Services\ConnectorAccountContext::class);
        $syncMode = $this->settings->inventorySyncMode();

        if (!$ctx->ecomAccountId() || !$ctx->erpAccountId()) {
            return;
        }

        if (!$ctx->isConfiguredEntityPair('inventory', $syncMode, $ctx->ecomAccountId(), $ctx->erpAccountId())) {
            return;
        }

        $driver = app(\App\Services\SettingsService::class)->ecomDriver();

        $ecomIds = SyncMapping::where('entity_type', 'inventory')
            ->whereIn('last_sync_direction', $this->inventoryLastSyncDirections('ecom_to_erp'))
            ->where('ecom_account_id', $ctx->ecomAccountId())
            // Only rows not yet given to an ERP: another ERP's row has no stock data for this one.
            ->whereNull('erp_account_id')
            ->whereNotNull('ecom_id')
            ->pluck('ecom_id')
            ->unique();

        foreach ($ecomIds as $ecomId) {
            if (SyncMapping::findForAccountStrict('inventory', [
                'ecom_id'     => (string) $ecomId,
                'ecom_driver' => $driver,
            ])) {
                continue;
            }

            SyncMapping::ensureForCurrentPair('inventory', [
                'ecom_id'     => (string) $ecomId,
                'ecom_driver' => $driver,
            ]);
        }
    }

    private function findInventoryMapping(string $id, ?Request $request = null): ?SyncMapping
    {
        $preferId = $this->settings->inventorySyncMode() === 'ecom_to_erp' ? 'ecom_id' : 'erp_id';

        return $this->resolveEntityMapping(
            'inventory',
            $id,
            $this->inventoryLastSyncDirections(),
            $request,
            $preferId,
        );
    }

    private function fetchStockSingleFromErp(Request $request, int|string $erpId, array $ctx)
    {
        $inventorySync = app(InventorySyncService::class);
        $erp           = app(\App\Services\Erp\ErpInterface::class);
        $quants        = $inventorySync->collectQuantsForSyncedErpProducts((string) $erpId);
        $fetchWire     = method_exists($erp, 'takeWireLog') ? $erp->takeWireLog() : [];

        if ($quants === []) {
            $allQuants = $erp->getInventoryModifiedSince('2000-01-01 00:00:00');
            $fetchWire = method_exists($erp, 'takeWireLog') ? $erp->takeWireLog() : $fetchWire;
            $quant     = $inventorySync->resolveQuantForErpProduct($allQuants, $erpId);
        } else {
            $quant = $inventorySync->resolveQuantForErpProduct($quants, $erpId);

            if (!$quant) {
                $quant = $quants[0];
            }
        }

        if (!$quant) {
            return $this->syncActionResponse(
                $request,
                'error',
                "No stock data found for product #{$erpId} in " . $this->settings->erpDisplayName() . '. '
                    . 'Ensure the product is pushed to ' . $this->settings->ecomDisplayName() . ' first.',
                redirectRoute: 'dashboard.inventory'
            );
        }

        $variantErpId = (string) ($quant['product_id'][0] ?? $quant['product_id'] ?? $erpId);
        $keys         = ['erp_id' => $variantErpId, 'erp_driver' => $this->settings->erpDriver()];

        $existing = SyncMapping::findForErpFetch('inventory', $keys)
            ?? SyncMapping::findForAccountStrict('inventory', $keys);

        $changed = SyncEntityState::markFetched(
            'inventory',
            $keys,
            array_merge($quant, ['_fetch_wire' => $fetchWire]),
            $existing,
            'erp_to_ecom',
            erpFetchOnly: true,
            forceRefresh: true,
        );

        \App\Services\Sync\EntityPairScope::pruneInvalidErpRows('inventory', 'erp_to_ecom', $keys);

        $mapping = $this->findInventoryMapping($variantErpId);

        if (! $changed) {
            return $this->syncActionResponse(
                $request,
                'info',
                "Product #{$erpId} stock unchanged — skipped.",
                $mapping ? $this->inventoryRowPayload($ctx, $mapping) : [],
                redirectRoute: 'dashboard.inventory'
            );
        }

        return $this->syncActionResponse(
            $request,
            'success',
            "Stock fetched for product #{$erpId}. Click Post to push to " . $this->settings->ecomDisplayName() . '.',
            $mapping ? $this->inventoryRowPayload($ctx, $mapping) : ['refresh_table' => true],
            redirectRoute: 'dashboard.inventory'
        );
    }

    private function fetchStockSingleFromEcom(Request $request, string $id, array $ctx)
    {
        $productMapping = SyncMapping::where('entity_type', 'product')
            ->where(function ($q) use ($id) {
                $q->where('erp_id', $id)
                  ->orWhere('ecom_id', $id);
            })
            ->whereIn('last_sync_direction', ['ecom_to_erp', 'shopify_to_erp', 'shopify_to_odoo'])
            ->first();

        if (!$productMapping || !$productMapping->ecom_id) {
            return $this->syncActionResponse(
                $request,
                'error',
                "No {$this->settings->ecomDisplayName()} product mapped for #{$id}. Fetch the product first.",
                redirectRoute: 'dashboard.inventory'
            );
        }

        $ecom    = app(\App\Services\Ecom\EcomInterface::class);
        $product = $ecom->getProduct($productMapping->ecom_id);

        if (empty($product)) {
            return $this->syncActionResponse(
                $request,
                'error',
                "Product #{$productMapping->ecom_id} not found in " . $this->settings->ecomDisplayName() . '.',
                redirectRoute: 'dashboard.inventory'
            );
        }

        $inventoryItemIds = collect($product['variants'] ?? [])
            ->map(fn (array $v) => \App\Services\Sync\InventoryItemCatalog::variantInventoryItemId($v))
            ->filter()
            ->values()
            ->toArray();

        if (empty($inventoryItemIds)) {
            return $this->syncActionResponse(
                $request,
                'error',
                "No tracked inventory items for product #{$productMapping->ecom_id}.",
                redirectRoute: 'dashboard.inventory'
            );
        }

        $inventorySync = app(InventorySyncService::class);
        $locationId = $inventorySync->resolveShopifyLocationForInventory();

        if (!$locationId) {
            return $this->syncActionResponse(
                $request,
                'error',
                'No Shopify location configured. Add a Warehouse mapping or shopify_location_id in Settings.',
                redirectRoute: 'dashboard.inventory'
            );
        }

        $levels = $ecom->getInventoryLevels($inventoryItemIds, $locationId);
        $fetchWire = method_exists($ecom, 'takeWireLog') ? $ecom->takeWireLog() : [];

        if (empty($levels)) {
            return $this->syncActionResponse(
                $request,
                'info',
                "No inventory levels returned for product #{$productMapping->ecom_id}.",
                redirectRoute: 'dashboard.inventory'
            );
        }

        $variantSkus = collect($product['variants'] ?? [])
            ->mapWithKeys(function (array $v) {
                $itemId = \App\Services\Sync\InventoryItemCatalog::variantInventoryItemId($v);
                return $itemId ? [$itemId => $v['sku'] ?? null] : [];
            })
            ->all();

        $stored      = 0;
        $lastMapping = null;

        $inventorySync = app(InventorySyncService::class);

        foreach ($levels as $level) {
            $inventoryItemId = $inventorySync->resolveSyncEntityEcomId($level);
            if (!$inventoryItemId) {
                continue;
            }

            $existing = SyncMapping::where('entity_type', 'inventory')
                ->where('ecom_id', $inventoryItemId)
                ->where('ecom_driver', $this->settings->ecomDriver())
                ->first();

            $payload = $inventorySync->buildMappingSourcePayload($level, $locationId, [
                'product_ecom_id' => $productMapping->ecom_id,
                'sku'             => $level['sku'] ?? $variantSkus[$inventoryItemId] ?? null,
            ]);

            if ($fetchWire !== []) {
                $payload['_fetch_wire'] = $fetchWire;
            }

            if (SyncEntityState::markFetched(
                'inventory',
                ['ecom_id' => $inventoryItemId, 'ecom_driver' => $this->settings->ecomDriver()],
                $payload,
                $existing,
                'ecom_to_erp'
            )) {
                $stored++;
                $lastMapping = $this->findInventoryMapping($inventoryItemId);
            }
        }

        if ($stored === 0) {
            $existing = $this->findInventoryMapping($id);

            return $this->syncActionResponse(
                $request,
                'info',
                "Stock unchanged for product #{$productMapping->ecom_id} — skipped.",
                $existing ? $this->inventoryRowPayload($ctx, $existing) : [],
                redirectRoute: 'dashboard.inventory'
            );
        }

        return $this->syncActionResponse(
            $request,
            'success',
            "{$stored} inventory item(s) fetched. Click Post to push to " . $this->settings->erpDisplayName() . '.',
            $lastMapping ? $this->inventoryRowPayload($ctx, $lastMapping) : ['refresh_table' => true],
            redirectRoute: 'dashboard.inventory'
        );
    }

    private function postStockSingleToEcom(Request $request, int|string $erpId, array $ctx)
    {
        $erpDriver = $this->settings->erpDriver();
        $keys      = ['erp_id' => (string) $erpId, 'erp_driver' => $erpDriver];
        $source    = SyncMapping::findForErpFetch('inventory', $keys)
            ?? SyncMapping::findForAccountStrict('inventory', $keys);

        if (!$source) {
            return $this->syncActionResponse(
                $request,
                'error',
                "No stock for #{$erpId}. Run Fetch first.",
                redirectRoute: 'dashboard.inventory'
            );
        }

        $mapping = SyncMapping::claimErpFetchForCurrentPair('inventory', $keys) ?? $source;

        if (!SyncEntityState::needsPush($mapping)) {
            return $this->syncActionResponse(
                $request,
                'info',
                "Product #{$erpId} stock is already synced and unchanged.",
                $this->inventoryRowPayload($ctx, $mapping),
                redirectRoute: 'dashboard.inventory'
            );
        }

        $meta      = $mapping->payload() ?? [];
        $qty       = $meta['quantity'] ?? $meta['qty'] ?? null;
        $writeDate = $meta['write_date'] ?? null;

        $erp     = app(\App\Services\Erp\ErpInterface::class);
        $quants  = $erp->getInventoryModifiedSince('2000-01-01 00:00:00');
        $inventorySync = app(InventorySyncService::class);
        $current = $inventorySync->resolveQuantForErpProduct($quants, $erpId);

        if ($current) {
            $currentWrite = $current['write_date'] ?? null;
            $currentQty   = $current['quantity'] ?? $current['qty'] ?? null;

            if ($mapping->ecom_status === 'synced' && $qty !== null && $qty == $currentQty && $writeDate === $currentWrite) {
                return $this->syncActionResponse(
                    $request,
                    'info',
                    "Product #{$erpId} stock unchanged — skipped.",
                    $this->inventoryRowPayload($ctx, $mapping),
                    redirectRoute: 'dashboard.inventory'
                );
            }

            $mapping->update(['metadata' => null, 'ecom_status' => SyncEntityState::STATUS_PENDING]);
            \App\Services\Sync\SyncPayloadStore::put('inventory', 'erp', (string) $erpId, $current);
            $quant = $current;
        } else {
            $quant = $meta;
        }

        try {
            app(InventorySyncService::class)->syncInventoryToEcom($quant, $mapping);
        } catch (\Throwable $e) {
            $mapping = $this->findInventoryMapping((string) $erpId);

            return $this->syncActionResponse(
                $request,
                'error',
                'Push failed: ' . $this->syncErrorMessage($e),
                $mapping ? $this->inventoryRowPayload($ctx, $mapping) : [],
                redirectRoute: 'dashboard.inventory'
            );
        }

        $mapping = $this->findInventoryMapping((string) $erpId);

        return $this->syncActionResponse(
            $request,
            'success',
            "Stock pushed for product #{$erpId} to " . $this->settings->ecomDisplayName() . '.',
            $mapping ? $this->inventoryRowPayload($ctx, $mapping) : ['refresh_table' => true],
            redirectRoute: 'dashboard.inventory'
        );
    }

    private function postStockSingleToErp(Request $request, string $id, array $ctx)
    {
        $mapping = $this->findInventoryMapping($id, $request);

        if (!$mapping) {
            return $this->syncActionResponse(
                $request,
                'error',
                "No stock data for #{$id}. Run Fetch first.",
                redirectRoute: 'dashboard.inventory'
            );
        }

        if (!SyncEntityState::needsPush($mapping)) {
            return $this->syncActionResponse(
                $request,
                'info',
                "Stock for #{$id} is already synced and unchanged.",
                $this->inventoryRowPayload($ctx, $mapping),
                redirectRoute: 'dashboard.inventory'
            );
        }

        $quant = $mapping->payload();

        try {
            app(InventorySyncService::class)->syncInventoryToErp($quant, $mapping);
        } catch (\Throwable $e) {
            $mapping = $this->findInventoryMapping($id, $request);

            return $this->syncActionResponse(
                $request,
                'error',
                'Push failed: ' . $this->syncErrorMessage($e),
                $mapping ? $this->inventoryRowPayload($ctx, $mapping) : [],
                redirectRoute: 'dashboard.inventory'
            );
        }

        $mapping = $this->findInventoryMapping($id, $request);

        return $this->syncActionResponse(
            $request,
            'success',
            "Stock pushed for #{$id} to " . $this->settings->erpDisplayName() . '.',
            $mapping ? $this->inventoryRowPayload($ctx, $mapping) : ['refresh_table' => true],
            redirectRoute: 'dashboard.inventory'
        );
    }

    private function renderStockInfo(string $id, ?Request $request = null)
    {
        $syncMode = $this->settings->inventorySyncMode();
        $isEcomToErp = $syncMode === 'ecom_to_erp';

        $mapping = $this->findInventoryMapping($id, $request);

        $logIds = array_filter(array_unique([$id, $mapping?->ecom_id, $mapping?->erp_id]));

        $pushDirections = $isEcomToErp
            ? ['ecom_to_erp', 'shopify_to_erp', 'shopify_to_odoo']
            : ['erp_to_ecom', 'odoo_to_shopify', 'erp_to_shopify'];

        $syncLog = SyncLog::where('entity_type', 'inventory')
            ->whereIn('entity_id', $logIds)
            ->whereIn('direction', $pushDirections)
            ->whereIn('status', ['success', 'failed'])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->first();

        $cache = null;
        $erpIdColumn = ProductCache::erpIdColumn();

        if ($mapping?->erp_id) {
            $cache = ProductCache::where($erpIdColumn, $mapping->erp_id)
                ->orWhere('odoo_id', $mapping->erp_id)
                ->first();
        }

        if (!$cache && $mapping) {
            $meta          = $mapping->payload() ?? [];
            $productEcomId = $meta['product_ecom_id'] ?? null;

            if ($productEcomId) {
                $productMapping = SyncMapping::where('entity_type', 'product')
                    ->where('ecom_id', (string) $productEcomId)
                    ->first();

                if ($productMapping?->erp_id) {
                    $cache = ProductCache::where($erpIdColumn, $productMapping->erp_id)
                        ->orWhere('odoo_id', $productMapping->erp_id)
                        ->first();
                }

                if (!$cache && $productMapping?->hasPayload()) {
                    $pmMeta = $productMapping->payload() ?? [];
                    $cache = (object) [
                        'name'         => $pmMeta['title'] ?? $pmMeta['name'] ?? null,
                        'default_code' => $meta['sku'] ?? null,
                    ];
                }
            }
        }

        $inventorySync = app(InventorySyncService::class);
        $meta       = $mapping ? ($mapping->payload() ?? []) : [];
        $sourceData = $meta !== [] ? $inventorySync->normalizeStoredInventoryPayload($meta) : [];
        $displayQty = $isEcomToErp
            ? ($mapping
                ? $inventorySync->qtyFromStoredPayloadForMapping($mapping, $meta)
                : 0)
            : SyncEntityState::displayInventoryQty($meta, $syncMode);

        $targetPayload  = $this->resolveInventoryDisplayPayload(
            $syncLog?->request_payload,
            $syncLog?->response_payload,
            $isEcomToErp
        );
        $targetPayloadIsMapped = is_array($targetPayload)
            && !(array_is_list($targetPayload) && (
                isset($targetPayload[0]['model'])
                || isset($targetPayload[0]['query'])
                || isset($targetPayload[0]['action'])
            ));
        $targetResponse = $this->resolveInventoryDisplayResponse($syncLog?->response_payload, $isEcomToErp);

        $shopifyStore = $this->settings->shopifyShop();
        $apiVersion   = $this->settings->shopifyVersion() ?: '2024-01';
        $graphqlUrl   = $shopifyStore
            ? "https://{$shopifyStore}.myshopify.com/admin/api/{$apiVersion}/graphql.json"
            : null;
        $erpHost = rtrim(config('odoo.url', config('erp.url', '')), '/');

        $erpDisplayName  = $this->settings->erpDisplayName();
        $ecomDisplayName = $this->settings->ecomDisplayName();
        $erpId           = $mapping?->erp_id ?? $id;
        $displayId       = $isEcomToErp
            ? ($mapping?->ecom_id ?? $id)
            : ($mapping?->erp_id ?? $id);

        return view('dashboard.inventory-info', compact(
            'mapping', 'cache', 'id', 'syncLog', 'syncMode',
            'sourceData', 'displayQty', 'targetPayload', 'targetPayloadIsMapped', 'targetResponse',
            'erpDisplayName', 'ecomDisplayName', 'erpId', 'displayId', 'isEcomToErp',
            'shopifyStore', 'apiVersion', 'graphqlUrl', 'erpHost'
        ));
    }

    private function resolveInventoryLogPayload(?string $payload): mixed
    {
        if (!$payload) {
            return null;
        }

        $decoded = json_decode($payload, true);

        return json_last_error() === JSON_ERROR_NONE ? $decoded : $payload;
    }

    private function resolveInventoryMappedPayload(?string $requestPayload): mixed
    {
        $decoded = $this->resolveInventoryLogPayload($requestPayload);
        if (!is_array($decoded)) {
            return $decoded;
        }

        if (isset($decoded['mapped_payload']) && is_array($decoded['mapped_payload'])) {
            return $decoded['mapped_payload'];
        }

        if ($this->looksLikeInventoryWirePayload($decoded)) {
            return null;
        }

        return $decoded;
    }

    private function looksLikeInventoryWirePayload(array $payload): bool
    {
        if ($payload === [] || !array_is_list($payload)) {
            return false;
        }

        $first = $payload[0] ?? null;

        return is_array($first)
            && (isset($first['query']) || isset($first['model']) || isset($first['action']));
    }

    /** Real API wire sent on post (Odoo XML-RPC / Shopify GraphQL) — not field-config mapped values. */
    private function resolveInventoryDisplayPayload(
        ?string $requestPayload,
        ?string $responsePayload,
        bool $isEcomToErp
    ): mixed {
        $apiCalls = $this->syncLogApiCalls($requestPayload, $responsePayload);

        if (is_array($apiCalls) && $apiCalls !== []) {
            $wire = collect($apiCalls)
                ->map(fn ($call) => array_filter([
                    'endpoint'  => $call['endpoint'] ?? null,
                    'model'     => $call['model'] ?? null,
                    'method'    => $call['method'] ?? null,
                    'args'      => $call['args'] ?? null,
                    'kwargs'    => $call['kwargs'] ?? null,
                    'action'    => $call['action'] ?? null,
                    'query'     => $call['query'] ?? null,
                    'variables' => $call['variables'] ?? null,
                ], fn ($v) => $v !== null && $v !== []))
                ->filter(fn ($call) => $call !== [])
                ->values()
                ->all();

            if ($wire !== []) {
                return $wire;
            }
        }

        $decoded = $this->resolveInventoryLogPayload($requestPayload);
        if (is_array($decoded)) {
            if (!empty($decoded['wire_input']) && is_array($decoded['wire_input'])) {
                return $decoded['wire_input'];
            }

            if (!empty($decoded['api_calls']) && is_array($decoded['api_calls'])) {
                return $decoded['api_calls'];
            }
        }

        $mapped = $this->resolveInventoryMappedPayload($requestPayload);

        return is_array($mapped) && $mapped !== [] ? $mapped : null;
    }

    private function resolveInventoryDisplayResponse(?string $responsePayload, bool $isEcomToErp): mixed
    {
        $decoded = $this->resolveInventoryLogPayload($responsePayload);
        if (!is_array($decoded)) {
            return $decoded;
        }

        if (!empty($decoded['api_calls']) && is_array($decoded['api_calls'])) {
            return collect($decoded['api_calls'])
                ->map(fn ($call) => array_filter([
                    'action'   => $call['action'] ?? null,
                    'model'    => $call['model'] ?? null,
                    'method'   => $call['method'] ?? null,
                    'response' => $call['response'] ?? $call['result'] ?? null,
                ], fn ($v) => $v !== null))
                ->filter(fn ($row) => ($row['response'] ?? null) !== null || ($row['model'] ?? null) !== null)
                ->values()
                ->all() ?: $decoded['api_calls'];
        }

        if (!empty($decoded['mutations']) && is_array($decoded['mutations'])) {
            return $decoded['mutations'];
        }

        return collect($decoded)->except('api_calls', 'mutations')->filter()->all() ?: null;
    }

    private function syncLogApiCalls(?string $requestPayload, ?string $responsePayload): mixed
    {
        $req = $this->resolveInventoryLogPayload($requestPayload);
        $res = $this->resolveInventoryLogPayload($responsePayload);

        $calls = [];

        if (is_array($req)) {
            if (!empty($req['api_calls']) && is_array($req['api_calls'])) {
                $calls = array_merge($calls, $req['api_calls']);
            }
            if (!empty($req['rpc_calls']) && is_array($req['rpc_calls'])) {
                $calls = array_merge($calls, $req['rpc_calls']);
            }
        }

        if (is_array($res) && !empty($res['api_calls']) && $calls === []) {
            $calls = $res['api_calls'];
        }

        return $calls !== [] ? $calls : null;
    }

    /** @param array<int, array<string, mixed>> $apiCalls */
    private function realOutgoingFromApiCalls(array $apiCalls, bool $isEcomToErp): ?array
    {
        if ($isEcomToErp) {
            return $this->realOutgoingFromOdooRpcCalls($apiCalls);
        }

        return $this->realOutgoingFromShopifyCalls($apiCalls);
    }

    /** @param array<int, array<string, mixed>> $apiCalls */
    private function realOutgoingFromShopifyCalls(array $apiCalls): ?array
    {
        foreach (array_reverse($apiCalls) as $call) {
            $action = (string) ($call['action'] ?? '');
            if ($action === 'inventorySetQuantities' || str_contains($action, 'inventorySetQuantities')) {
                return array_filter([
                    'endpoint'  => $call['endpoint'] ?? 'graphql.json',
                    'mutation'  => 'inventorySetQuantities',
                    'variables' => $call['variables'] ?? null,
                ]);
            }
        }

        foreach (array_reverse($apiCalls) as $call) {
            if (!empty($call['variables']) && !empty($call['query'])) {
                return array_filter([
                    'endpoint'  => $call['endpoint'] ?? 'graphql.json',
                    'action'    => $call['action'] ?? null,
                    'variables' => $call['variables'],
                ]);
            }
        }

        return null;
    }

    /** @param array<int, array<string, mixed>> $apiCalls */
    private function realOutgoingFromOdooRpcCalls(array $apiCalls): ?array
    {
        foreach (array_reverse($apiCalls) as $call) {
            if (($call['model'] ?? '') !== 'stock.quant') {
                continue;
            }

            $method = $call['method'] ?? '';
            $args   = $call['args'] ?? [];

            if ($method === 'write' && isset($args[1]) && is_array($args[1])) {
                return [
                    '_rpc' => [
                        'endpoint' => $call['endpoint'] ?? null,
                        'model'    => 'stock.quant',
                        'method'   => 'write',
                        'ids'      => $args[0] ?? [],
                    ],
                    'values' => $args[1],
                ];
            }

            if ($method === 'create' && isset($args[0]) && is_array($args[0])) {
                return [
                    '_rpc' => [
                        'endpoint' => $call['endpoint'] ?? null,
                        'model'    => 'stock.quant',
                        'method'   => 'create',
                    ],
                    'values' => $args[0],
                ];
            }
        }

        return null;
    }

    public function destroy(Request $request, string $id)
    {
        return $this->destroySyncEntity(
            $request,
            app(\App\Services\Sync\UniversalSyncService::class),
            'inventory',
            $id,
            'dashboard.inventory',
            removedRowId: $this->inventoryRemovedRowId($id),
        );
    }

    public function destroyBulk(Request $request)
    {
        return $this->destroySyncEntitiesBulk(
            $request,
            app(\App\Services\Sync\UniversalSyncService::class),
            'inventory',
            'dashboard.inventory',
            fn (string $id) => $this->inventoryRemovedRowId($id),
        );
    }

    private function inventoryRemovedRowId(string $id): string
    {
        return (ctype_digit($id) ? 'erp-' : 'ecom-') . $id;
    }
}
