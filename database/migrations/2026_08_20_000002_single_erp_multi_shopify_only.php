<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Single ERP, multiple Shopify — drop unused erp_accounts from early multi-account draft.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('ecom_accounts') && Schema::hasColumn('ecom_accounts', 'erp_account_id')) {
            Schema::table('ecom_accounts', function (Blueprint $table) {
                try {
                    $table->dropForeign(['erp_account_id']);
                } catch (\Throwable) {
                    // FK name may differ per engine
                }
                $table->dropColumn('erp_account_id');
            });
        }

        if (Schema::hasTable('product_field_configs') && Schema::hasColumn('product_field_configs', 'erp_account_id')) {
            Schema::table('product_field_configs', function (Blueprint $table) {
                $table->dropColumn('erp_account_id');
            });
        }

        if (Schema::hasTable('sync_mappings') && Schema::hasColumn('sync_mappings', 'erp_account_id')) {
            Schema::table('sync_mappings', function (Blueprint $table) {
                $table->dropColumn('erp_account_id');
            });
        }

        Schema::dropIfExists('erp_accounts');
    }

    public function down(): void
    {
        // Intentionally empty.
    }
};
