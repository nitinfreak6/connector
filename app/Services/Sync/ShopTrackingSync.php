<?php

namespace App\Services\Sync;

use App\Models\EcomAccount;
use App\Models\SyncMapping;
use App\Services\ConnectorAccountContext;
use App\Services\ConnectorRegistry;
use App\Services\Ecom\EcomInterface;
use App\Services\SettingsService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * Tells a shop that an order taken from it has shipped: when a 3PL ships an order
 * that came from a shop, the 3PL's tracking goes on to the shop's order.
 *
 * Runs for the selected store and ERP account. An order is sent once, when the
 * whole of it has shipped and the shipment is in the ERP.
 */
class ShopTrackingSync
{
    /** Sync mapping type that remembers an order's tracking was dealt with. */
    private const ENTITY = 'tracking';

    private const MAX_PER_RUN = 100;

    public function __construct(
        private readonly SettingsService $settings,
        private readonly ConnectorAccountContext $context,
        private readonly ConnectorRegistry $registry,
    ) {}

    /** @return array{level: string, message: string}|null null when there is nothing to pass on */
    public function run(): ?array
    {
        $ecomId = $this->context->ecomAccountId();
        $erpId  = $this->context->erpAccountId();

        if (!$ecomId || !$erpId || $this->settings->isFulfillmentProvider()) {
            return null;
        }

        $ecom = app(EcomInterface::class);
        if (!method_exists($ecom, 'shipOrder')) {
            return null;
        }

        $shipped = $this->shippedByThreePl($erpId);
        if ($shipped->isEmpty()) {
            return null;
        }

        $scope = fn ($query) => $query->where('ecom_account_id', $ecomId)->where('erp_account_id', $erpId);

        $orders = SyncMapping::whereIn('entity_type', ['order', 'sales_order'])
            ->tap($scope)
            ->where('last_sync_direction', 'ecom_to_erp')
            ->whereNotNull('ecom_id')
            ->whereIn('erp_id', $shipped->keys()->map(fn ($id) => (string) $id)->all())
            ->whereNotIn('ecom_id', SyncMapping::where('entity_type', self::ENTITY)->tap($scope)->pluck('ecom_id')->all())
            ->limit(self::MAX_PER_RUN)
            ->get();

        if ($orders->isEmpty()) {
            return null;
        }

        $shop   = $this->settings->ecomDisplayName();
        $notify = (bool) config("connectors.ecom.{$this->settings->ecomDriver()}.notify_customer_on_shipment", false);
        $sent   = $already = $failed = 0;
        $error  = '';

        foreach ($orders as $order) {
            $tracking = $this->trackingOf($shipped->get($order->erp_id));

            try {
                $ids = $ecom->shipOrder($order->ecom_id, $tracking, $notify);

                if ($ids === []) {
                    $already++;
                    $note = "Nothing left to fulfil in {$shop}, so the 3PL tracking was not sent. "
                        . 'Check the order was not shipped twice.';
                } else {
                    $sent++;
                    $note = $tracking['numbers'] === []
                        ? "Marked shipped in {$shop} (the 3PL gave no tracking number)."
                        : "3PL tracking sent to {$shop}: " . implode(', ', $tracking['numbers']);
                }

                $this->remember($order, $ids === [] ? 'not_needed' : 'sent', $note);
                $order->update(['sync_message' => mb_substr($note, 0, 250)]);

                if ($ids !== []) {
                    $this->recordShopShipments($ecom, $order, $ids);
                    $this->keepAsSent($ecom, $order);
                }
            } catch (\Throwable $e) {
                $failed++;
                $error = $e->getMessage();
                $order->update(['sync_message' => mb_substr("Tracking not sent to {$shop}: {$error}", 0, 250)]);
                Log::error("ShopTrackingSync: order {$order->ecom_id} failed: {$error}");
            }
        }

        $parts = array_filter([
            $sent ? "{$sent} order(s) marked shipped in {$shop}" : null,
            $already ? "{$already} already fulfilled in {$shop} (see Message column)" : null,
            $failed ? "{$failed} failed: {$error}" : null,
        ]);

        return [
            'level'   => $failed ? 'error' : ($already ? 'warning' : 'success'),
            'message' => 'Tracking: ' . implode(', ', $parts) . '.',
        ];
    }

    /**
     * 3PL shipments of fully shipped orders that are already in the ERP.
     *
     * @return Collection<string, Collection<int, SyncMapping>> ERP order id => parcels
     */
    private function shippedByThreePl(int $erpAccountId): Collection
    {
        $threePl = EcomAccount::get()
            ->filter(fn (EcomAccount $a) => $this->registry->isFulfillmentProvider((string) $a->driver))
            ->pluck('id');

        return SyncMapping::where('entity_type', 'dispatch')
            ->whereIn('ecom_account_id', $threePl)
            ->where('erp_account_id', $erpAccountId)
            ->whereNotNull('erp_reference')
            ->get()
            ->groupBy('erp_reference')
            ->filter(fn (Collection $parcels) => $parcels->contains(fn ($p) => (bool) $p->order_complete)
                && $parcels->every(fn ($p) => $p->ecom_status === SyncEntityState::DISPATCH_SENT));
    }

    /**
     * @param  Collection<int, SyncMapping>  $parcels
     * @return array{numbers: list<string>, urls: list<string>, company: ?string}
     */
    private function trackingOf(Collection $parcels): array
    {
        $values = fn (string $key) => $parcels
            ->flatMap(fn (SyncMapping $p) => explode(', ', (string) ($p->payload()[$key] ?? '')))
            ->map(fn ($value) => trim($value))
            ->filter()->unique()->values()->all();

        return [
            'numbers' => $values('tracking_number'),
            'urls'    => $values('tracking_url'),
            'company' => $values('carrier')[0] ?? null,
        ];
    }

    /**
     * Shipping changes the order in the shop. Keep its new timestamp, so the next
     * order fetch does not report the order as edited.
     */
    private function keepAsSent(EcomInterface $ecom, SyncMapping $order): void
    {
        $fresh     = $ecom->getOrder($order->ecom_id);
        $updatedAt = SyncEntityState::normalizeTimestamp($fresh['updated_at'] ?? $fresh['updatedAt'] ?? null);

        if ($updatedAt !== null) {
            $order->update(['ecom_updated_at' => $updatedAt]);
        }
    }

    private function remember(SyncMapping $order, string $status, string $note): void
    {
        SyncMapping::updateOrCreate(
            [
                'entity_type'     => self::ENTITY,
                'ecom_driver'     => $this->settings->ecomDriver(),
                'ecom_id'         => $order->ecom_id,
                'ecom_account_id' => $order->ecom_account_id,
                'erp_account_id'  => $order->erp_account_id,
            ],
            [
                'erp_id'              => $order->erp_id,
                'erp_driver'          => $order->erp_driver,
                'ecom_status'         => $status,
                'last_sync_direction' => 'erp_to_ecom',
                'last_synced_at'      => now(),
                'sync_message'        => mb_substr($note, 0, 250),
            ]
        );
    }

    /**
     * Record the shipment just made in the shop as already in the ERP, so the
     * shop's dispatch fetch does not try to ship the ERP order a second time.
     *
     * @param  list<string>  $ids
     */
    private function recordShopShipments(EcomInterface $ecom, SyncMapping $order, array $ids): void
    {
        foreach ($ecom->getFulfillmentsForOrder($order->ecom_id) as $fulfillment) {
            $id = (string) ($fulfillment['id'] ?? '');
            if (!in_array($id, $ids, true)) {
                continue;
            }

            SyncPayloadStore::put('dispatch', 'ecom', SyncPayloadStore::idFromKeys('ecom', [
                'ecom_id'         => $id,
                'ecom_account_id' => $order->ecom_account_id,
                'erp_account_id'  => $order->erp_account_id,
            ]) ?? $id, $fulfillment);

            SyncMapping::updateOrCreate(
                ['entity_type' => 'dispatch', 'ecom_id' => $id, 'ecom_driver' => $this->settings->ecomDriver()],
                [
                    'erp_driver'          => $order->erp_driver,
                    'ecom_account_id'     => $order->ecom_account_id,
                    'erp_account_id'      => $order->erp_account_id,
                    'erp_reference'       => (string) $order->erp_id,
                    'ecom_status'         => SyncEntityState::DISPATCH_SENT,
                    'order_complete'      => true,
                    'last_sync_direction' => 'ecom_to_erp',
                    'last_synced_at'      => now(),
                ]
            );
        }
    }
}
