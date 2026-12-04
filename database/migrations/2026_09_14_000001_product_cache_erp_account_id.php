<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Scope product_cache rows per ERP account so multi-Odoo installs do not
 * overwrite each other when template IDs overlap (e.g. both have product #5).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('product_cache')) {
            return;
        }

        Schema::table('product_cache', function (Blueprint $table) {
            if (!Schema::hasColumn('product_cache', 'erp_account_id')) {
                $table->unsignedBigInteger('erp_account_id')->nullable()->after('erp_id');
                $table->index(['erp_account_id', 'erp_id'], 'product_cache_erp_account_erp_id_idx');
            }
        });

        if (!Schema::hasTable('sync_mappings') || !Schema::hasColumn('product_cache', 'erp_account_id')) {
            return;
        }

        // Backfill from the latest ERP fetch mapping per (erp_id, erp_account_id).
        DB::statement("
            UPDATE product_cache pc
            INNER JOIN (
                SELECT sm.erp_id, sm.erp_account_id
                FROM sync_mappings sm
                INNER JOIN (
                    SELECT erp_id, erp_account_id, MAX(COALESCE(last_synced_at, created_at)) AS max_ts
                    FROM sync_mappings
                    WHERE entity_type = 'product'
                      AND erp_account_id IS NOT NULL
                      AND erp_id IS NOT NULL
                      AND erp_id != ''
                    GROUP BY erp_id, erp_account_id
                ) latest ON latest.erp_id = sm.erp_id
                    AND latest.erp_account_id = sm.erp_account_id
                    AND latest.max_ts = COALESCE(sm.last_synced_at, sm.created_at)
                WHERE sm.entity_type = 'product'
            ) src ON (pc.erp_id = src.erp_id OR pc.odoo_id = src.erp_id)
            SET pc.erp_account_id = src.erp_account_id
            WHERE pc.erp_account_id IS NULL
        ");

        // Single-account installs: assign the default active ERP account when unambiguous.
        if (Schema::hasTable('erp_accounts')) {
            $defaultId = DB::table('erp_accounts')
                ->where('is_active', true)
                ->orderByDesc('is_default')
                ->orderBy('id')
                ->value('id');

            if ($defaultId && DB::table('erp_accounts')->where('is_active', true)->count() === 1) {
                DB::table('product_cache')
                    ->whereNull('erp_account_id')
                    ->update(['erp_account_id' => $defaultId]);
            }
        }
    }

    public function down(): void
    {
        if (!Schema::hasTable('product_cache') || !Schema::hasColumn('product_cache', 'erp_account_id')) {
            return;
        }

        Schema::table('product_cache', function (Blueprint $table) {
            $table->dropIndex('product_cache_erp_account_erp_id_idx');
            $table->dropColumn('erp_account_id');
        });
    }
};
