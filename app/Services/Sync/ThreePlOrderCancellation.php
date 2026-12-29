<?php

namespace App\Services\Sync;

use App\Models\SyncLog;
use App\Models\SyncMapping;
use App\Services\ConnectorAccountContext;
use App\Services\Ecom\EcomInterface;
use App\Services\Erp\ErpInterface;
use App\Services\SettingsService;
use Illuminate\Support\Facades\Log;

/**
 * Orders cancelled in the ERP after they were sent to a 3PL are cancelled at the
 * 3PL too. Only orders this connector sent (they have a sync mapping) are
 * looked at, and a cancelled order is marked so it is not tried again.
 *
 * A 3PL refuses to cancel a parcel that is already picked up or shipped. That
 * is reported as a warning every run until someone handles it in the 3PL
 * dashboard, because the shipment can no longer be stopped from here.
 */
class ThreePlOrderCancellation
{
    private const MAX_PER_RUN = 200;

    public function __construct(
        private readonly SettingsService $settings,
        private readonly ConnectorAccountContext $context,
    ) {}

    private const AFTER_DELIVERY = 'Cancelled after delivery, so the 3PL has nothing to stop. Handle the return and refund.';

    /** @return array{level: string, message: string} */
    public function run(): array
    {
        // Never look across accounts: each 3PL account has its own connection.
        if ($this->context->ecomAccountId() === null) {
            return ['level' => 'info', 'message' => 'Cancellations: no 3PL account selected.'];
        }

        if (!$this->settings->isFulfillmentProvider()) {
            return ['level' => 'info', 'message' => 'Cancellations: only for 3PL accounts.'];
        }

        $erp = app(ErpInterface::class);

        if (!method_exists($erp, 'cancelledOrderIds')) {
            return ['level' => 'info', 'message' => 'Cancellations: not supported for this ERP.'];
        }

        $mappings = SyncMapping::whereIn('entity_type', ['order', 'sales_order'])
            ->when($this->context->ecomAccountId(), fn ($q, $id) => $q->where('ecom_account_id', $id))
            ->when($this->context->erpAccountId(), fn ($q, $id) => $q->where('erp_account_id', $id))
            ->whereNotNull('ecom_id')
            ->where(fn ($q) => $q->whereNull('ecom_status')->orWhere('ecom_status', '!=', 'cancelled'))
            ->latest('id')
            ->limit(self::MAX_PER_RUN)
            ->get()
            ->keyBy(fn (SyncMapping $m) => (string) $m->erp_id);

        if ($mappings->isEmpty()) {
            return ['level' => 'success', 'message' => 'Cancellations: no sent orders to check.'];
        }

        $cancelledInErp = array_map('strval', $erp->cancelledOrderIds($mappings->keys()->all()));

        if ($cancelledInErp === []) {
            return ['level' => 'success', 'message' => 'Cancellations: no sent order was cancelled in the ERP.'];
        }

        $ecom      = app(EcomInterface::class);
        $done      = [];
        $failed    = [];
        $delivered = [];

        foreach ($cancelledInErp as $erpId) {
            $mapping = $mappings->get($erpId);
            if ($mapping === null) {
                continue;
            }

            $label = $mapping->erp_reference ?: "#{$erpId}";

            // A delivered or returned parcel cannot be stopped.
            if (in_array($mapping->ecom_status, ['delivered', 'returned'], true)) {
                if ($this->noteAfterDelivery($erp, $mapping, $mapping->ecom_status)) {
                    $delivered[] = $label;
                }
                continue;
            }

            try {
                $ecom->cancelOrder((string) $mapping->ecom_id, 'Cancelled in ERP');
                $mapping->update(['ecom_status' => 'cancelled', 'sync_message' => 'Cancelled at the 3PL.']);
                $this->log($erpId, SyncLog::STATUS_SUCCESS, null);
                $done[] = $label;
            } catch (\Throwable $e) {
                // It may have been delivered or cancelled there before this status was read.
                $outcome = $this->outcome($ecom, $mapping);

                if (in_array($outcome, ['delivered', 'returned'], true)) {
                    if ($this->noteAfterDelivery($erp, $mapping, $outcome)) {
                        $delivered[] = $label;
                    }
                    continue;
                }

                if ($outcome === 'cancelled') {
                    $mapping->update(['ecom_status' => 'cancelled', 'sync_message' => 'Cancelled at the 3PL.']);
                    $done[] = $label;
                    continue;
                }

                // Tried again every run, but logged once per reason.
                $message = mb_substr($e->getMessage(), 0, 250);
                if ($mapping->ecom_status !== 'cancel_failed' || $mapping->sync_message !== $message) {
                    $this->log($erpId, SyncLog::STATUS_FAILED, $e->getMessage());
                }
                $mapping->update(['ecom_status' => 'cancel_failed', 'sync_message' => $message]);
                $failed[] = "{$label}: " . $e->getMessage();
                Log::warning("ThreePlOrderCancellation: ERP order {$erpId} could not be cancelled at the 3PL: " . $e->getMessage());
            }
        }

        $parts = [];
        if ($done !== []) {
            $parts[] = count($done) . ' cancelled at the 3PL (' . implode(', ', $done) . ')';
        }
        if ($failed !== []) {
            $parts[] = count($failed) . ' could not be cancelled, handle in the 3PL dashboard: ' . implode(' | ', $failed);
        }
        if ($delivered !== []) {
            $parts[] = count($delivered) . ' cancelled after delivery, handle the return (' . implode(', ', $delivered) . ')';
        }

        if ($parts === []) {
            return ['level' => 'success', 'message' => 'Cancellations: nothing left to cancel at the 3PL.'];
        }

        return ['level' => $failed === [] && $delivered === [] ? 'success' : 'warning', 'message' => 'Cancellations: ' . implode('. ', $parts) . '.'];
    }

    /** Noted once, on the order and in the ERP. False when it already was. */
    private function noteAfterDelivery(ErpInterface $erp, SyncMapping $mapping, string $status): bool
    {
        if ($mapping->sync_message === self::AFTER_DELIVERY) {
            return false;
        }

        $mapping->update(['ecom_status' => $status, 'sync_message' => self::AFTER_DELIVERY]);
        $this->log((string) $mapping->erp_id, SyncLog::STATUS_SKIPPED, self::AFTER_DELIVERY);

        if (method_exists($erp, 'postOrderNote')) {
            try {
                $erp->postOrderNote($mapping->erp_id, self::AFTER_DELIVERY);
            } catch (\Throwable $e) {
                Log::warning("ThreePlOrderCancellation: note on ERP order {$mapping->erp_id} failed: " . $e->getMessage());
            }
        }

        return true;
    }

    private function outcome(EcomInterface $ecom, SyncMapping $mapping): ?string
    {
        if (!method_exists($ecom, 'orderOutcome')) {
            return null;
        }

        try {
            return $ecom->orderOutcome((string) $mapping->ecom_id);
        } catch (\Throwable) {
            return null;
        }
    }

    private function log(string $erpId, string $status, ?string $error): void
    {
        SyncLog::create([
            'direction'     => SyncLog::DIRECTION_ERP_TO_ECOM,
            'entity_type'   => 'order_cancel',
            'entity_id'     => $erpId,
            'action'        => 'cancel',
            'status'        => $status,
            'error_message' => $error,
            'synced_at'     => now(),
        ]);
    }
}
