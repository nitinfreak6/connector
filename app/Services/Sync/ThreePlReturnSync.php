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
 * Reads the 3PL's returns list and notes each return on the order it belongs to,
 * here and on the ERP order. A return is noted once per stage (started, arrived,
 * finished, cancelled). Refunds and resends are left to staff; stock put back by
 * the 3PL reaches the ERP through the normal stock sync.
 */
class ThreePlReturnSync
{
    /** Sync mapping type that remembers the stage of a return already noted. */
    private const ENTITY = 'return';

    public function __construct(
        private readonly SettingsService $settings,
        private readonly ConnectorAccountContext $context,
    ) {}

    /** @return array{level: string, message: string}|null null when there is nothing to report */
    public function run(): ?array
    {
        $ecomId = $this->context->ecomAccountId();
        $erpId  = $this->context->erpAccountId();

        // Never look across accounts: each 3PL account has its own connection.
        if ($ecomId === null || !$this->settings->isFulfillmentProvider()) {
            return null;
        }

        $ecom = app(EcomInterface::class);
        if (!method_exists($ecom, 'returns')) {
            return null;
        }

        try {
            $returns = $ecom->returns();
        } catch (\Throwable $e) {
            Log::warning('ThreePlReturnSync: returns could not be read: ' . $e->getMessage());

            return ['level' => 'warning', 'message' => 'Returns: could not be read (' . mb_substr($e->getMessage(), 0, 200) . ').'];
        }

        if ($returns === []) {
            return null;
        }

        $noted = SyncMapping::where('entity_type', self::ENTITY)
            ->where('ecom_account_id', $ecomId)
            ->when($erpId, fn ($q, $id) => $q->where('erp_account_id', $id))
            ->whereIn('ecom_id', array_column($returns, 'id'))
            ->pluck('ecom_status', 'ecom_id');

        $counts = [];

        foreach ($returns as $return) {
            $before = $noted->get($return['id']);
            if ($before === $return['stage']) {
                continue;
            }

            try {
                // Not found: a return of an order this connector did not send.
                $order = $this->orderOf($ecom, $return['shipment_id'], $ecomId, $erpId);
            } catch (\Throwable $e) {
                Log::warning("ThreePlReturnSync: return {$return['id']} could not be matched: " . $e->getMessage());
                continue;
            }

            if ($order === null) {
                continue;
            }

            // A return cancelled before it was ever noted needs no note.
            if ($return['stage'] !== 'cancelled' || $before !== null) {
                $this->note($order, $return);
                $counts[$return['stage']][] = ($return['reference'] ?? '') ?: ($order->erp_reference ?: "#{$order->erp_id}");
            }

            $this->remember($order, $return);
        }

        if ($counts === []) {
            return null;
        }

        $words = [
            'expected'  => 'started, not arrived yet',
            'arrived'   => 'arrived at the 3PL',
            'completed' => 'finished',
            'cancelled' => 'cancelled',
        ];
        $parts = [];
        foreach ($counts as $stage => $orders) {
            $parts[] = count($orders) . " {$words[$stage]} (" . implode(', ', $orders) . ')';
        }

        return [
            'level'   => isset($counts['arrived']) || isset($counts['completed']) ? 'warning' : 'success',
            'message' => 'Returns: ' . implode(', ', $parts) . '.',
        ];
    }

    /** The sent order a returned shipment belongs to. */
    private function orderOf(object $ecom, string $shipmentId, int $ecomId, ?int $erpId): ?SyncMapping
    {
        if ($shipmentId === '') {
            return null;
        }

        $orders = fn () => SyncMapping::whereIn('entity_type', ['order', 'sales_order'])
            ->where('ecom_account_id', $ecomId)
            ->when($erpId, fn ($q, $id) => $q->where('erp_account_id', $id))
            ->whereNotNull('ecom_id');

        // The shipment is usually known from posting it to the ERP; else ask the 3PL.
        $erpOrderId = SyncMapping::where('entity_type', 'dispatch')
            ->where('ecom_account_id', $ecomId)
            ->where('ecom_id', $shipmentId)
            ->when($erpId, fn ($q, $id) => $q->where('erp_account_id', $id))
            ->value('erp_reference');

        if ($erpOrderId && ($order = $orders()->where('erp_id', (string) $erpOrderId)->first())) {
            return $order;
        }

        $orderId = $ecom->shipmentOrderId($shipmentId);

        return $orderId === null ? null : $orders()->where('ecom_id', $orderId)->first();
    }

    private function note(SyncMapping $order, array $return): void
    {
        $note    = $this->text($return);
        $stage   = $return['stage'];
        $arrived = in_array($stage, ['arrived', 'completed'], true);
        $changes = $arrived ? ['ecom_status' => 'returned'] : [];

        // The cancellation check reads its own note to post it only once.
        if ($order->sync_message !== ThreePlOrderCancellation::AFTER_DELIVERY) {
            $changes['sync_message'] = mb_substr($note, 0, 250);
        }
        if ($changes !== []) {
            $order->update($changes);
        }

        SyncLog::create([
            'direction'     => SyncLog::DIRECTION_ECOM_TO_ERP,
            'entity_type'   => 'order_status',
            'entity_id'     => (string) $order->erp_id,
            'action'        => ['expected' => 'return_started', 'arrived' => 'returned', 'completed' => 'return_finished', 'cancelled' => 'return_cancelled'][$stage],
            'status'        => $arrived ? SyncLog::STATUS_FAILED : SyncLog::STATUS_SKIPPED,
            'error_message' => $note,
            'synced_at'     => now(),
        ]);

        $erp = app(ErpInterface::class);
        if (method_exists($erp, 'postOrderNote')) {
            try {
                $erp->postOrderNote($order->erp_id, $note);
            } catch (\Throwable $e) {
                Log::warning("ThreePlReturnSync: note on ERP order {$order->erp_id} failed: " . $e->getMessage());
            }
        }
    }

    private function text(array $return): string
    {
        $items = implode(', ', array_map(
            fn (array $i) => ($i['name'] ?: $i['sku']) . " x{$i['quantity']}"
                . ($i['actions'] === [] ? '' : ' (' . implode(', ', $i['actions']) . ')'),
            $return['items']
        ));
        $items = $items === '' ? '' : ": {$items}";
        $kind  = $return['to_sender'] ? 'Return of an undelivered parcel' : 'Return';
        $id    = "(return #{$return['id']})";

        return match ($return['stage']) {
            'expected'  => "{$kind} started {$id}{$items}. Not arrived yet.",
            'arrived'   => ($return['to_sender'] ? 'Undelivered parcel back at the 3PL' : 'Returned to the 3PL')
                . " {$id}{$items}. Check the order: refund or resend.",
            'completed' => "Return finished at the 3PL {$id}{$items}. Check the order: refund or resend.",
            default     => "Return cancelled at the 3PL {$id}.",
        };
    }

    private function remember(SyncMapping $order, array $return): void
    {
        SyncMapping::updateOrCreate(
            [
                'entity_type'     => self::ENTITY,
                'ecom_driver'     => $this->settings->ecomDriver(),
                'ecom_id'         => $return['id'],
                'ecom_account_id' => $order->ecom_account_id,
                'erp_account_id'  => $order->erp_account_id,
            ],
            [
                'erp_reference'       => (string) $order->erp_id,
                'erp_driver'          => $order->erp_driver,
                'ecom_status'         => $return['stage'],
                'last_sync_direction' => 'ecom_to_erp',
                'last_synced_at'      => now(),
            ]
        );
    }
}
