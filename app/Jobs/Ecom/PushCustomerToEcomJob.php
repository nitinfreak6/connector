<?php

namespace App\Jobs\Ecom;

use App\Models\EcomAccount;
use App\Models\ErpAccount;
use App\Services\ConnectorAccountContext;
use App\Services\Sync\CustomerSyncService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Push a single customer from ERP to Ecom platform
 * 
 * Driver-agnostic: Works with ANY Ecom platform (Shopify/WooCommerce/Magento)
 */
class PushCustomerToEcomJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 120;
    public int $tries = 3;
    public int $backoff = 60;

    public function __construct(
        private readonly array $customerData,
        private readonly ?int $ecomAccountId = null,
        private readonly ?int $erpAccountId = null,
    ) {
        $this->onQueue('sync');
    }

    public function handle(CustomerSyncService $customerSync, ConnectorAccountContext $accountContext): void
    {
        if ($this->ecomAccountId) {
            $ecom = EcomAccount::find($this->ecomAccountId);
            if ($ecom) {
                $accountContext->setEcomAccount($ecom);
            }
        }

        if ($this->erpAccountId) {
            $erp = ErpAccount::find($this->erpAccountId);
            if ($erp) {
                $accountContext->setErpAccount($erp);
            }
        }

        try {
            $customerId = $this->customerData['id'] ?? null;
            
            if (!$customerId) {
                Log::error('PushCustomerToEcomJob: Customer data missing ID', $this->customerData);
                return;
            }

            // Sync customer to ecom platform (required fields validated via field config in UniversalSyncService)
            $customerSync->syncCustomerToEcom($this->customerData);
            
            Log::debug("PushCustomerToEcomJob: Customer #{$customerId} synced successfully");
            
        } catch (\Throwable $e) {
            Log::error("PushCustomerToEcomJob: Failed to sync customer: " . $e->getMessage(), [
                'customer_id' => $this->customerData['id'] ?? null,
                'exception' => $e->getMessage(),
            ]);
            
            throw $e;
        } finally {
            if ($this->ecomAccountId || $this->erpAccountId) {
                $accountContext->clear();
            }
        }
    }

    public function failed(\Throwable $exception)
    {
        Log::error('PushCustomerToEcomJob failed after retries', [
            'customer_id' => $this->customerData['id'] ?? null,
            'error' => $exception->getMessage(),
        ]);
    }
}