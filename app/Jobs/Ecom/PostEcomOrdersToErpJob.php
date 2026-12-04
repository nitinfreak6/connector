<?php

namespace App\Jobs\Ecom;

use App\Models\SyncLog;
use App\Models\SyncMapping;
use App\Services\ConnectorAccountContext;
use App\Services\SettingsService;
use App\Services\Sync\OrderSyncService;
use App\Services\Sync\SyncEntityState;
use App\Services\Sync\UniversalSyncService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * MANUAL: Post fetched (pending) orders from cache to ERP.
 *
 * Processes every order that still needs an ERP id — one failure does not skip others.
 * Pair with FetchEcomOrdersOnlyJob for the manual two-step flow.
 * Cron uses FetchEcomOrdersJob which does both in one step.
 */
class PostEcomOrdersToErpJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(private readonly ?string $ecomId = null)
    {
        $this->onQueue('sync');
    }

    public function handle(
        OrderSyncService $orderSync,
        SettingsService $settings,
        UniversalSyncService $universalSync,
        ConnectorAccountContext $ctx
    ): void {
        $driver = $settings->ecomDriver();

        if ($this->ecomId) {
            $mapping = SyncMapping::whereIn('entity_type', ['order', 'sales_order'])
                ->where('ecom_id', $this->ecomId)
                ->orderByRaw('CASE WHEN erp_account_id IS NULL THEN 0 ELSE 1 END')
                ->first();

            if ($mapping) {
                try {
                    $mapping->bindToContext('ecom_to_erp');
                    $this->pushMapping($orderSync, $settings, $universalSync, $mapping, $driver);
                } finally {
                    $ctx->clear();
                }
            }

            return;
        }

        $queue = $this->canonicalListingRows(
            SyncMapping::whereIn('entity_type', ['order', 'sales_order'])
                ->whereNotNull('ecom_id')
                ->where(function ($q) {
                    $q->whereIn('last_sync_direction', ['ecom_to_erp', 'shopify_to_erp', 'shopify_to_odoo'])
                        ->orWhereNull('last_sync_direction')
                        ->orWhere('last_sync_direction', '');
                })
                ->where(function ($q) {
                    $q->whereNull('erp_id')->orWhere('erp_id', '')->orWhere('erp_id', '0');
                })
                ->where(function ($q) {
                    $q->whereIn('ecom_status', SyncEntityState::PUSHABLE_STATUSES)
                        ->orWhereNull('ecom_status')
                        ->orWhere('ecom_status', '');
                })
                ->orderBy('id')
                ->get()
        );

        $posted = 0;
        $failed = 0;

        foreach ($queue as $mapping) {
            try {
                $mapping->bindToContext('ecom_to_erp');

                if (!$ctx->erpAccountId()) {
                    $this->markAllRowsFailed(
                        $mapping,
                        $driver,
                        'No ERP target configured for this store. Add an account pair or sales_order field config.'
                    );
                    $failed++;
                    continue;
                }

                $result = $this->pushMapping($orderSync, $settings, $universalSync, $mapping, $driver);
                $posted += $result['posted'];
                $failed += $result['failed'];
            } finally {
                $ctx->clear();
            }
        }

        Log::info("PostEcomOrdersToErpJob [{$driver}]: done. Posted: {$posted}, Failed: {$failed}");
    }

    /** @return array{posted: int, failed: int} */
    private function pushMapping(
        OrderSyncService $orderSync,
        SettingsService $settings,
        UniversalSyncService $universalSync,
        SyncMapping $mapping,
        string $driver
    ): array {
        $rawOrder = $mapping->payload();

        if (empty($rawOrder) || !is_array($rawOrder)) {
            $this->markAllRowsFailed($mapping, $driver, 'No fetched order data. Run Fetch from e-commerce first.');
            Log::warning("PostEcomOrdersToErpJob: no cached data for ecom#{$mapping->ecom_id}");

            return ['posted' => 0, 'failed' => 1];
        }

        $mappedPayload = null;

        try {
            $erpId = $orderSync->syncEcomOrderToErp($rawOrder);

            SyncEntityState::markOrderSynced(
                (string) $mapping->ecom_id,
                (string) $erpId,
                null,
                $driver
            );

            Log::info("PostEcomOrdersToErpJob [{$driver}]: synced ecom#{$mapping->ecom_id} → ERP #{$erpId}");

            return ['posted' => 1, 'failed' => 0];
        } catch (\Throwable $e) {
            $short = \App\Services\Sync\SyncErrorFormatter::short($e) ?? 'Sync failed.';
            $this->markAllRowsFailed($mapping, $driver, $short);

            if ($mappedPayload === null) {
                try {
                    $mappedPayload = $universalSync->buildErpPayloadOnly('sales_order', $rawOrder, 'header');
                } catch (\Throwable) {
                    $mappedPayload = null;
                }
            }

            SyncLog::create([
                'direction'       => SyncLog::DIRECTION_ECOM_TO_ERP,
                'entity_type'     => 'sales_order',
                'entity_id'       => $mapping->ecom_id,
                'action'          => ($mapping->erp_id ? 'update' : 'create'),
                'status'          => SyncLog::STATUS_FAILED,
                'error_message'   => $e->getMessage(),
                'request_payload' => json_encode(
                    [
                        'driver'         => $settings->erpDriver(),
                        'mapped_payload' => $mappedPayload ?? null,
                    ],
                    JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
                ),
                'response_payload' => json_encode(['error' => $e->getMessage()], JSON_UNESCAPED_UNICODE),
            ]);

            Log::error("PostEcomOrdersToErpJob: failed ecom#{$mapping->ecom_id}: " . $e->getMessage());

            return ['posted' => 0, 'failed' => 1];
        }
    }

    private function markAllRowsFailed(SyncMapping $mapping, string $driver, string $message): void
    {
        SyncEntityState::markOrderFailed(
            (string) $mapping->ecom_id,
            $message,
            $mapping->ecom_driver ?: $driver
        );
    }

    /**
     * One push attempt per store×order — prefer the store-level row shown in the listing.
     *
     * @param  Collection<int, SyncMapping>  $candidates
     * @return Collection<int, SyncMapping>
     */
    private function canonicalListingRows(Collection $candidates): Collection
    {
        return $candidates
            ->groupBy(fn (SyncMapping $mapping) => ($mapping->ecom_account_id ?? 0) . ':' . $mapping->ecom_id)
            ->map(function (Collection $rows) {
                $alreadySynced = $rows->first(function (SyncMapping $row) {
                    return filled($row->erp_id)
                        && (string) $row->erp_id !== '0'
                        && (
                            in_array($row->ecom_status, SyncEntityState::SYNCED_ALIASES, true)
                            || $row->ecom_status === SyncEntityState::STATUS_SENT
                        );
                });

                if ($alreadySynced) {
                    return null;
                }

                $pairRow = $rows->first(fn (SyncMapping $row) => $row->erp_account_id !== null);
                $fetchRow = $rows->first(fn (SyncMapping $row) => $row->erp_account_id === null);

                return $pairRow ?? $fetchRow ?? $rows->first();
            })
            ->filter()
            ->values();
    }
}
