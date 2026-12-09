<?php

use App\Models\EcomAccount;
use App\Models\ErpAccount;
use App\Models\AccountPair;
use App\Services\ConnectorRegistry;
use App\Services\Ecom\DefaultFieldMappings;
use Illuminate\Database\Migrations\Migration;

/**
 * 3PL accounts created before the warehouse mapping was automatic get it now:
 * the 3PL's single location mapped to the ERP's main stock location. Accounts
 * that already have a warehouse mapping are left alone.
 */
return new class extends Migration
{
    public function up(): void
    {
        $registry  = app(ConnectorRegistry::class);
        $installer = app(DefaultFieldMappings::class);

        foreach (EcomAccount::all() as $account) {
            $paired = AccountPair::active()->where('ecom_account_id', $account->id)->value('erp_account_id');
            $erp    = $paired ? ErpAccount::find($paired) : null;

            if ($erp === null || $registry->defaultMappingsKey((string) $account->driver) === null) {
                continue;
            }

            try {
                $installer->installWarehouseMapping($account, $erp);
            } catch (\Throwable $e) {
                // ERP not reachable now: the mapping can still be added under Mappings -> Warehouse.
                report($e);
            }
        }
    }

    public function down(): void
    {
        // The mapping may have been edited by hand; nothing to undo.
    }
};
