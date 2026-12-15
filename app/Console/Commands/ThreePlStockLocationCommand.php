<?php

namespace App\Console\Commands;

use App\Models\ChannelMapping;
use App\Models\EcomAccount;
use App\Models\ErpAccount;
use App\Services\Ecom\DefaultFieldMappings;
use Illuminate\Console\Command;

/**
 * Moves the warehouse mapping of existing 3PL accounts to the 3PL's own ERP stock
 * location (THREEPL_ERP_STOCK_LOCATION, "3PL" by default), so the 3PL's stock no
 * longer overwrites the ERP's main stock location. New accounts get it on save.
 */
class ThreePlStockLocationCommand extends Command
{
    protected $signature = 'threepl:stock-location {account? : 3PL account id; default all active 3PL accounts}';

    protected $description = "Map 3PL stock to its own ERP stock location instead of the main one";

    public function handle(DefaultFieldMappings $mappings): int
    {
        $accounts = EcomAccount::forDriver('3pl')->active()
            ->when($this->argument('account'), fn ($q, $id) => $q->where('id', $id))
            ->get();

        if ($accounts->isEmpty()) {
            $this->warn('No active 3PL account found.');

            return self::FAILURE;
        }

        if (trim((string) config('connectors.ecom.3pl.erp_stock_location', '')) === '') {
            $this->warn('THREEPL_ERP_STOCK_LOCATION is empty: 3PL stock stays in the main stock location.');

            return self::SUCCESS;
        }

        foreach ($accounts as $account) {
            $erpIds = ChannelMapping::where(['type' => ChannelMapping::TYPE_WAREHOUSE, 'ecom_account_id' => $account->id])
                ->pluck('erp_account_id')->unique();

            foreach ($erpIds as $erpId) {
                $erp = ErpAccount::find($erpId);
                if ($erp === null) {
                    continue;
                }

                try {
                    $label = $mappings->moveWarehouseMapping($account, $erp);
                } catch (\Throwable $e) {
                    $this->error("{$account->name} -> {$erp->name}: " . $e->getMessage());
                    continue;
                }

                $this->line($label === null
                    ? "{$account->name} -> {$erp->name}: nothing to change."
                    : "{$account->name} -> {$erp->name}: stock now goes to {$label}.");
            }
        }

        return self::SUCCESS;
    }
}
