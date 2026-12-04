<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('ecom_accounts')) {
            Schema::table('ecom_accounts', function (Blueprint $table) {
                if (!Schema::hasColumn('ecom_accounts', 'default_mapping_warehouse')) {
                    $table->string('default_mapping_warehouse', 255)->nullable()->after('is_default');
                }
                if (!Schema::hasColumn('ecom_accounts', 'default_mapping_category')) {
                    $table->string('default_mapping_category', 255)->nullable()->after('default_mapping_warehouse');
                }
            });
        }

        if (Schema::hasTable('erp_accounts')) {
            Schema::table('erp_accounts', function (Blueprint $table) {
                if (!Schema::hasColumn('erp_accounts', 'default_mapping_category')) {
                    $table->string('default_mapping_category', 255)->nullable()->after('warehouse');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('ecom_accounts')) {
            Schema::table('ecom_accounts', function (Blueprint $table) {
                if (Schema::hasColumn('ecom_accounts', 'default_mapping_category')) {
                    $table->dropColumn('default_mapping_category');
                }
                if (Schema::hasColumn('ecom_accounts', 'default_mapping_warehouse')) {
                    $table->dropColumn('default_mapping_warehouse');
                }
            });
        }

        if (Schema::hasTable('erp_accounts')) {
            Schema::table('erp_accounts', function (Blueprint $table) {
                if (Schema::hasColumn('erp_accounts', 'default_mapping_category')) {
                    $table->dropColumn('default_mapping_category');
                }
            });
        }
    }
};
