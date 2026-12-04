<?php

namespace App\Jobs\Ecom;

use App\Models\SyncLog;
use App\Models\SyncMapping;
use App\Models\SyncQueueState;
use App\Services\ConnectorAccountContext;
use App\Services\Ecom\EcomInterface;
use App\Services\SettingsService;
use App\Services\Sync\EcomToErpProductState;
use App\Services\Sync\EntityPairScope;
use Carbon\Carbon;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Pull NEW and UPDATED products from ecom → ERP.
 *
 * Cursor: last_ecom_write_date in sync_queue_state (type = 'products', per store).
 */
class FetchEcomProductsJob implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $uniqueFor = 120;
    public int $timeout   = 600;

    public function __construct(
        private readonly bool    $fullSync     = false,
        private readonly ?int    $limit        = null,
        private readonly ?string $updatedSince = null,
    ) {
        $this->onQueue('sync');
    }

    public function uniqueId(): string
    {
        $accountId = app(ConnectorAccountContext::class)->ecomAccountId() ?? 'legacy';

        return 'fetch-ecom-products:' . $accountId;
    }

    public function handle(EcomInterface $ecom, SettingsService $settings): void
    {
        if (!$settings->isProductSyncEnabled()) {
            Log::info('FetchEcomProductsJob: skipped — product sync disabled.');
            return;
        }

        $mode = $settings->productSyncMode();

        if ($mode === 'erp_to_ecom') {
            Log::info("FetchEcomProductsJob: skipped — mode is {$mode}.");
            return;
        }

        $state  = SyncQueueState::forType('products');
        $driver = $ecom->driverName();

        if ($state->is_running && $state->run_started_at?->gt(now()->subMinutes(10))) {
            Log::warning('FetchEcomProductsJob: previous run still active, skipping.');
            return;
        }

        $state->markRunning();

        try {
            $since = $this->resolveSinceFilter($state);

            Log::info("FetchEcomProductsJob [{$driver}]: fetching products" . ($since ? " updated since {$since}" : ' (full)'));

            $products = $this->fetchProducts($ecom, $since);
            $total    = count($products);

            Log::info("FetchEcomProductsJob [{$driver}]: found {$total} products.");

            $changed         = 0;
            $skipped         = 0;
            $latestUpdatedAt = null;

            foreach ($products as $ecomProduct) {
                $ecomId    = (string) ($ecomProduct['id'] ?? '');
                $updatedAt = EcomToErpProductState::productUpdatedAt($ecomProduct);
                if (!$ecomId) {
                    continue;
                }

                $existing = SyncMapping::findStoreProductRow('product', [
                    'ecom_id'     => $ecomId,
                    'ecom_driver' => $driver,
                ]);

                if ($existing && !EcomToErpProductState::productChangedSinceLastSync($existing, $ecomProduct)) {
                    EntityPairScope::pruneInvalidRows('product', 'ecom_to_erp', [
                        'ecom_id'     => $ecomId,
                        'ecom_driver' => $driver,
                    ]);
                    $skipped++;
                    if ($updatedAt && ($latestUpdatedAt === null || $updatedAt > $latestUpdatedAt)) {
                        $latestUpdatedAt = $updatedAt;
                    }
                    continue;
                }

                $cacheData = [
                    'fetched_at'  => now()->toISOString(),
                    'ecom_id'     => $ecomId,
                    'ecom_driver' => $driver,
                    'product'     => $ecomProduct,
                ];
                $filePath = 'ecom_products/' . $ecomId . '.json';
                Storage::disk('local')->put($filePath, json_encode($cacheData, JSON_PRETTY_PRINT));

                $wasChanged = EcomToErpProductState::markFetched(
                    $ecomId,
                    $ecomProduct,
                    $existing,
                    $filePath,
                    $cacheData,
                    $driver
                );

                if ($wasChanged) {
                    SyncLog::create([
                        'direction'       => SyncLog::DIRECTION_ECOM_TO_ERP,
                        'entity_type'     => 'product',
                        'entity_id'       => $ecomId,
                        'action'          => 'fetch',
                        'status'          => SyncLog::STATUS_SUCCESS,
                        'request_payload' => json_encode($ecomProduct),
                        'synced_at'       => now(),
                    ]);
                    $changed++;
                } else {
                    $skipped++;
                }

                if ($updatedAt && ($latestUpdatedAt === null || $updatedAt > $latestUpdatedAt)) {
                    $latestUpdatedAt = $updatedAt;
                }
            }

            $notes = match (true) {
                $total === 0       => 'api_empty:0',
                $changed === 0     => "checked:{$total}:skipped:{$skipped}",
                default            => "fetched:{$changed}" . ($skipped > 0 ? ":skipped:{$skipped}" : ''),
            };

            $stateFields = [
                'is_running'     => false,
                'last_poll_at'   => now(),
                'run_started_at' => null,
                'notes'          => $notes,
            ];
            if ($latestUpdatedAt !== null) {
                $stateFields['last_ecom_write_date'] = self::normalizeShopifySince($latestUpdatedAt);
            }
            $state->update($stateFields);

            Log::info("FetchEcomProductsJob [{$driver}]: total={$total}, changed={$changed}, skipped={$skipped}");

        } catch (\Throwable $e) {
            $state->update(['is_running' => false, 'notes' => $e->getMessage()]);
            Log::error("FetchEcomProductsJob [{$driver}]: job failed — " . $e->getMessage());
            throw $e;
        }
    }

    private function resolveSinceFilter(SyncQueueState $state): ?string
    {
        if ($this->fullSync) {
            return null;
        }

        if ($this->updatedSince) {
            return self::normalizeShopifySince($this->updatedSince);
        }

        if (!SyncMapping::hasMappingsForCurrentAccount('product')) {
            return null;
        }

        if ($state->last_ecom_write_date) {
            return self::normalizeShopifySince($state->last_ecom_write_date);
        }

        return null;
    }

    /** @return list<array<string, mixed>> */
    private function fetchProducts(EcomInterface $ecom, ?string $since): array
    {
        $filters = [];
        if ($since) {
            $filters['updated_at_min'] = $since;
        }
        if ($this->limit) {
            $filters['limit'] = $this->limit;
        }

        $products = $ecom->getProducts($filters);

        if ($products === [] && $since !== null && !$this->fullSync) {
            Log::info('FetchEcomProductsJob: 0 products with date filter — retrying full fetch.');
            $retryFilters = $this->limit ? ['limit' => $this->limit] : [];
            $products     = $ecom->getProducts($retryFilters);
        }

        return $products;
    }

    public static function normalizeShopifySince(string $value): string
    {
        try {
            return Carbon::parse($value)->utc()->format('Y-m-d\TH:i:s\Z');
        } catch (\Throwable) {
            return $value;
        }
    }
}
