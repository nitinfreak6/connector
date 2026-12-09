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

        foreach ($cancelledInErp as $erpId) {
            $mapping = $mappings->get($erpId);
            if ($mapping === null) {
                continue;
            }

            $label = $mapping->erp_reference ?: "#{$erpId}";

            try {
                $ecom->cancelOrder((string) $mapping->ecom_id, 'Cancelled in ERP');
                $mapping->update(['ecom_status' => 'cancelled', 'sync_message' => 'Cancelled at the 3PL.']);
                $this->log($erpId, SyncLog::STATUS_SUCCESS, null);
                $done[] = $label;
            } catch (\Throwable $e) {
                $mapping->update(['ecom_status' => 'cancel_failed', 'sync_message' => mb_substr($e->getMessage(), 0, 250)]);
                $this->log($erpId, SyncLog::STATUS_FAILED, $e->getMessage());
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

        return ['level' => $failed === [] ? 'success' : 'warning', 'message' => 'Cancellations: ' . implode('. ', $parts) . '.'];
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
