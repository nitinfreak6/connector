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
 * Reads back how orders sent to a 3PL ended: delivered, returned to the sender
 * (RTO) or cancelled at the 3PL. Each final result is stored once on the order's
 * sync mapping and left as a note on the ERP order, so staff see it where they
 * work. Returned and cancelled orders are reported as warnings, because someone
 * has to act on them (refund, resend, or cancel the order in the ERP).
 */
class ThreePlStatusSync
{
    private const MAX_PER_RUN = 100;

    /** Mapping statuses that mean the order is finished and is not checked again. */
    private const FINAL = ['delivered', 'returned', 'cancelled', 'cancelled_at_3pl'];

    private const NOTES = [
        'delivered' => 'Delivered to the customer (reported by the 3PL).',
        'returned'  => 'Returned to the sender (RTO) by the 3PL. Check the order: refund or resend.',
        'cancelled' => 'Cancelled at the 3PL, so it will not ship. Cancel it here too or send it again.',
    ];

    /** Starts the note of a held order, so it is recognised (and cleared) later. */
    private const HOLD = 'On hold at the 3PL: ';

    public function __construct(
        private readonly SettingsService $settings,
        private readonly ConnectorAccountContext $context,
    ) {}

    /**
     * @param  ?string  $onlyEcomOrderId  check just this 3PL order (a webhook said it changed)
     * @return array{level: string, message: string}
     */
    public function run(?string $onlyEcomOrderId = null): array
    {
        // Never look across accounts: each 3PL account has its own connection.
        if ($this->context->ecomAccountId() === null) {
            return ['level' => 'info', 'message' => 'Order status: no 3PL account selected.'];
        }

        if (!$this->settings->isFulfillmentProvider()) {
            return ['level' => 'info', 'message' => 'Order status: only for 3PL accounts.'];
        }

        $ecom = app(EcomInterface::class);
        if (!method_exists($ecom, 'orderOutcome')) {
            return ['level' => 'info', 'message' => 'Order status: not supported for this 3PL.'];
        }

        $mappings = SyncMapping::whereIn('entity_type', ['order', 'sales_order'])
            ->when($this->context->ecomAccountId(), fn ($q, $id) => $q->where('ecom_account_id', $id))
            ->when($this->context->erpAccountId(), fn ($q, $id) => $q->where('erp_account_id', $id))
            ->whereNotNull('ecom_id')
            ->when($onlyEcomOrderId, fn ($q, $id) => $q->where('ecom_id', $id))
            ->where(fn ($q) => $q->whereNull('ecom_status')->orWhereNotIn('ecom_status', [...self::FINAL, 'cancel_failed']))
            ->latest('id')
            ->limit(self::MAX_PER_RUN)
            ->get();

        $erp     = app(ErpInterface::class);
        $counts  = ['delivered' => 0, 'returned' => 0, 'cancelled' => 0];
        $attention = [];

        foreach ($mappings as $mapping) {
            try {
                $outcome = $ecom->orderOutcome((string) $mapping->ecom_id);
                $problem = $outcome === null && method_exists($ecom, 'orderProblem')
                    ? $ecom->orderProblem((string) $mapping->ecom_id)
                    : null;
            } catch (\Throwable $e) {
                // An order the 3PL does not know (e.g. from an earlier test) is not worth a warning every run.
                $level = preg_match('/(?<!\d)404(?!\d)|not found/i', $e->getMessage()) ? 'debug' : 'warning';
                Log::$level("ThreePlStatusSync: order {$mapping->ecom_id} could not be read: " . $e->getMessage());
                continue;
            }

            if ($outcome === null) {
                if ($problem !== null) {
                    $attention[] = "ERP order #{$mapping->erp_id} on hold ({$problem})";
                    $this->noteHold($erp, $mapping, $problem);
                } elseif (str_starts_with((string) $mapping->sync_message, self::HOLD)) {
                    $mapping->update(['sync_message' => null]);
                }
                continue;
            }

            // An order cancelled by us (ERP cancel flow) is already handled there.
            $mapping->update([
                'ecom_status'  => $outcome === 'cancelled' ? 'cancelled_at_3pl' : $outcome,
                'sync_message' => self::NOTES[$outcome],
            ]);
            $counts[$outcome]++;

            if (method_exists($erp, 'postOrderNote')) {
                try {
                    $erp->postOrderNote($mapping->erp_id, self::NOTES[$outcome]);
                } catch (\Throwable $e) {
                    Log::warning("ThreePlStatusSync: note on ERP order {$mapping->erp_id} failed: " . $e->getMessage());
                }
            }

            if ($outcome !== 'delivered') {
                $attention[] = "ERP order #{$mapping->erp_id} {$outcome}";
                SyncLog::create([
                    'direction'     => SyncLog::DIRECTION_ECOM_TO_ERP,
                    'entity_type'   => 'order_status',
                    'entity_id'     => (string) $mapping->erp_id,
                    'action'        => $outcome,
                    'status'        => SyncLog::STATUS_FAILED,
                    'error_message' => self::NOTES[$outcome],
                    'synced_at'     => now(),
                ]);
            }
        }

        if (array_sum($counts) === 0) {
            return $attention === []
                ? ['level' => 'success', 'message' => 'Order status: no order finished since the last check.']
                : ['level' => 'warning', 'message' => 'Order status: needs attention: ' . implode(', ', $attention) . '.'];
        }

        $parts = [];
        foreach ($counts as $name => $n) {
            if ($n > 0) {
                $parts[] = "{$n} {$name}";
            }
        }

        return [
            'level'   => $attention === [] ? 'success' : 'warning',
            'message' => 'Order status: ' . implode(', ', $parts)
                . ($attention === [] ? '.' : '. Needs attention: ' . implode(', ', $attention) . '.'),
        ];
    }

    /** A held order is noted once per reason, on the order and in the ERP. */
    private function noteHold(ErpInterface $erp, SyncMapping $mapping, string $problem): void
    {
        $note = self::HOLD . $problem . '. It will not ship until this is fixed in the 3PL dashboard.';

        if ($mapping->sync_message === $note) {
            return;
        }

        $mapping->update(['sync_message' => $note]);

        SyncLog::create([
            'direction'     => SyncLog::DIRECTION_ECOM_TO_ERP,
            'entity_type'   => 'order_status',
            'entity_id'     => (string) $mapping->erp_id,
            'action'        => 'on_hold',
            'status'        => SyncLog::STATUS_FAILED,
            'error_message' => $note,
            'synced_at'     => now(),
        ]);

        if (method_exists($erp, 'postOrderNote')) {
            try {
                $erp->postOrderNote($mapping->erp_id, $note);
            } catch (\Throwable $e) {
                Log::warning("ThreePlStatusSync: note on ERP order {$mapping->erp_id} failed: " . $e->getMessage());
            }
        }
    }
}
