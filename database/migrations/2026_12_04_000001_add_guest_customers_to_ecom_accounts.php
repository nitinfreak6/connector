<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('ecom_accounts') && !Schema::hasColumn('ecom_accounts', 'guest_customers')) {
            Schema::table('ecom_accounts', function (Blueprint $table) {
                // {"<erp account id>": "<erp customer id>"}: one guest customer per store x ERP account.
                $table->text('guest_customers')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('ecom_accounts') && Schema::hasColumn('ecom_accounts', 'guest_customers')) {
            Schema::table('ecom_accounts', function (Blueprint $table) {
                $table->dropColumn('guest_customers');
            });
        }
    }
};
