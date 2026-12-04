<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** 3PL accounts: ERP orders dated before this day are never sent to the warehouse. */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('ecom_accounts', 'sync_from')) {
            Schema::table('ecom_accounts', function (Blueprint $table) {
                $table->date('sync_from')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('ecom_accounts', 'sync_from')) {
            Schema::table('ecom_accounts', function (Blueprint $table) {
                $table->dropColumn('sync_from');
            });
        }
    }
};
