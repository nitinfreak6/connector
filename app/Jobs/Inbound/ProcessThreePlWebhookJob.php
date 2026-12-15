<?php

namespace App\Jobs\Inbound;

use App\Models\EcomAccount;
use App\Models\SyncMapping;
use App\Models\WebhookLog;
use App\Services\ConnectorAccountContext;
use App\Services\Ecom\ThreePl\ThreePlProviders;
use App\Services\Sync\ScheduledSyncRunner;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * A 3PL said one of its orders changed. Runs the normal dispatch sync (shipments
 * and tracking to the ERP, then delivered/returned/cancelled notes) for that
 * order only, with the same code the scheduled sync uses. When the call does not
 * say which order, every open order of the account is checked.
 */
class ProcessThreePlWebhookJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;
    public array $backoff = [60, 300, 900];

    /**
     * @param  ?string  $orderReference  the ERP order number we sent, when the call says it
     * @param  ?string  $ecomOrderId     the 3PL's own order id, when the call says it
     */
    public function __construct(
        private readonly int $webhookLogId,
        private readonly int $ecomAccountId,
        private readonly ?string $orderReference = null,
        private readonly ?string $ecomOrderId = null,
    ) {
        $this->onQueue('webhooks');
    }

    public function handle(ThreePlProviders $providers, ScheduledSyncRunner $runner, ConnectorAccountContext $context): void
    {
        $log = WebhookLog::findOrFail($this->webhookLogId);

        if ($log->processed) {
            return;
        }

        try {
            $account = EcomAccount::findOrFail($this->ecomAccountId);
            $errors  = [];

            foreach ($this->targets($providers, $account) as [$erpAccountId, $ecomOrderId]) {
                $context->setPairIds($account->id, $erpAccountId);

                try {
                    $result = $runner->runDispatch($ecomOrderId);
                    if ($result['level'] === 'error') {
                        $errors[] = $result['message'];
                    }
                } finally {
                    $context->clear();
                }
            }

            $log->update(['processed' => true, 'processing_error' => $errors === [] ? null : implode(' | ', $errors)]);
        } catch (\Throwable $e) {
            $log->markFailed($e->getMessage());
            throw $e;
        }
    }

    /**
     * What to run: [ERP account id, 3PL order id or null for all open orders].
     *
     * @return list<array{0: int, 1: ?string}>
     */
    private function targets(ThreePlProviders $providers, EcomAccount $account): array
    {
        $orders = SyncMapping::whereIn('entity_type', ['order', 'sales_order'])
            ->where('ecom_account_id', $account->id)
            ->whereNotNull('ecom_id')
            ->whereNotNull('erp_account_id');

        $ecomOrderId = $this->ecomOrderId;

        // The 3PL knows the order by the reference we sent (the ERP order number).
        if ($ecomOrderId === null && $this->orderReference !== null) {
            $found       = $providers->for($account)->findOrderByReference($this->orderReference);
            $ecomOrderId = $found === null ? null : (string) $found['id'];
        }

        if ($ecomOrderId !== null) {
            $mapping = (clone $orders)->where('ecom_id', $ecomOrderId)->first();

            if ($mapping === null) {
                // Not an error (e.g. an order from another system on the same 3PL account).
                Log::info("3PL webhook: order {$ecomOrderId} is not one this connector sent; ignored.");

                return [];
            }

            return [[(int) $mapping->erp_account_id, $ecomOrderId]];
        }

        if ($this->orderReference !== null) {
            Log::info("3PL webhook: order {$this->orderReference} is not one this connector sent; ignored.");

            return [];
        }

        // The call named no order: check every open order of the account, once per ERP account.
        return (clone $orders)->distinct()->pluck('erp_account_id')
            ->map(fn ($erpId) => [(int) $erpId, null])->all();
    }

    public function failed(\Throwable $e): void
    {
        Log::error('ProcessThreePlWebhookJob failed', [
            'webhook_log_id' => $this->webhookLogId,
            'error'          => $e->getMessage(),
        ]);
    }
}
