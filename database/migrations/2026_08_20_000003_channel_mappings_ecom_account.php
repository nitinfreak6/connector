<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('product_field_configs') && Schema::hasColumn('product_field_configs', 'ecom_account_id')) {
            Schema::table('product_field_configs', function (Blueprint $table) {
                try {
                    $table->dropIndex('pfc_ecom_account_idx');
                } catch (\Throwable) {
                }
                $table->dropColumn('ecom_account_id');
            });
        }

        if (Schema::hasTable('channel_mappings') && !Schema::hasColumn('channel_mappings', 'ecom_account_id')) {
            Schema::table('channel_mappings', function (Blueprint $table) {
                $table->unsignedBigInteger('ecom_account_id')->nullable()->after('channel');
                $table->index(['type', 'channel', 'ecom_account_id'], 'channel_mappings_ecom_account_idx');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('channel_mappings') && Schema::hasColumn('channel_mappings', 'ecom_account_id')) {
            Schema::table('channel_mappings', function (Blueprint $table) {
                try {
                    $table->dropIndex('channel_mappings_ecom_account_idx');
                } catch (\Throwable) {
                }
                $table->dropColumn('ecom_account_id');
            });
        }
    }
};
