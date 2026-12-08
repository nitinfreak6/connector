<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** 3PL accounts: which 3PL provider (see config/connectors.php). Empty = the default provider. */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('ecom_accounts', 'provider')) {
            Schema::table('ecom_accounts', function (Blueprint $table) {
                $table->string('provider', 60)->nullable()->after('driver');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('ecom_accounts', 'provider')) {
            Schema::table('ecom_accounts', function (Blueprint $table) {
                $table->dropColumn('provider');
            });
        }
    }
};
