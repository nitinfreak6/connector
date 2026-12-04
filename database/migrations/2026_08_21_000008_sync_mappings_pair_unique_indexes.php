<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Allow the same ecom product (or ERP item) to map separately per store×ERP pair.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('sync_mappings')) {
            return;
        }

        $this->backfillAccountIds();

        foreach ([
            'sync_mappings_entity_ecom_ecomid_unique',
            'sync_mappings_entity_ecom_erp_unique',
            'sync_mappings_erp_entity_odoo_unique',
            'sync_mappings_erp_entity_shopify_unique',
            'sync_mappings_entity_type_odoo_id_unique',
            'sync_mappings_entity_type_shopify_id_unique',
        ] as $index) {
            try {
                DB::statement("ALTER TABLE `sync_mappings` DROP INDEX `{$index}`");
            } catch (\Throwable) {
            }
        }

        if (!$this->indexExists('sync_mappings_ecom_pair_unique')) {
            DB::statement(
                'ALTER TABLE `sync_mappings` ADD UNIQUE `sync_mappings_ecom_pair_unique` '
                . '(`entity_type`, `ecom_driver`, `ecom_id`, `ecom_account_id`, `erp_account_id`)'
            );
        }

        if (!$this->indexExists('sync_mappings_erp_pair_unique')) {
            DB::statement(
                'ALTER TABLE `sync_mappings` ADD UNIQUE `sync_mappings_erp_pair_unique` '
                . '(`entity_type`, `ecom_driver`, `erp_id`, `ecom_account_id`, `erp_account_id`)'
            );
        }
    }

    public function down(): void
    {
        if (!Schema::hasTable('sync_mappings')) {
            return;
        }

        foreach (['sync_mappings_ecom_pair_unique', 'sync_mappings_erp_pair_unique'] as $index) {
            try {
                DB::statement("ALTER TABLE `sync_mappings` DROP INDEX `{$index}`");
            } catch (\Throwable) {
            }
        }

        try {
            DB::statement(
                'ALTER TABLE `sync_mappings` ADD UNIQUE `sync_mappings_entity_ecom_ecomid_unique` '
                . '(`entity_type`, `ecom_driver`, `ecom_id`)'
            );
        } catch (\Throwable) {
        }

        try {
            DB::statement(
                'ALTER TABLE `sync_mappings` ADD UNIQUE `sync_mappings_entity_ecom_erp_unique` '
                . '(`entity_type`, `ecom_driver`, `erp_id`)'
            );
        } catch (\Throwable) {
        }
    }

    private function backfillAccountIds(): void
    {
        if (!Schema::hasColumn('sync_mappings', 'ecom_account_id')
            || !Schema::hasColumn('sync_mappings', 'erp_account_id')) {
            return;
        }

        $defaultEcom = DB::table('ecom_accounts')
            ->where('is_active', true)
            ->orderByDesc('is_default')
            ->orderBy('id')
            ->value('id');

        $defaultErp = DB::table('erp_accounts')
            ->where('is_active', true)
            ->orderByDesc('is_default')
            ->orderBy('id')
            ->value('id');

        if ($defaultEcom) {
            DB::table('sync_mappings')
                ->whereNull('ecom_account_id')
                ->update(['ecom_account_id' => $defaultEcom]);
        }

        if ($defaultErp) {
            DB::table('sync_mappings')
                ->whereNull('erp_account_id')
                ->update(['erp_account_id' => $defaultErp]);
        }
    }

    private function indexExists(string $index): bool
    {
        $row = DB::selectOne(
            'SELECT 1 FROM information_schema.statistics
             WHERE table_schema = DATABASE()
               AND table_name = ?
               AND index_name = ?
             LIMIT 1',
            ['sync_mappings', $index]
        );

        return $row !== null;
    }
};
