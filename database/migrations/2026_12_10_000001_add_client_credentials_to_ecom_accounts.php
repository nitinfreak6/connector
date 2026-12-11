<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const COLUMNS = ['client_id', 'client_secret', 'token_expires_at'];

    public function up(): void
    {
        if (!Schema::hasTable('ecom_accounts')) {
            return;
        }

        Schema::table('ecom_accounts', function (Blueprint $table) {
            if (!Schema::hasColumn('ecom_accounts', 'client_id')) {
                $table->string('client_id')->nullable();
            }
            if (!Schema::hasColumn('ecom_accounts', 'client_secret')) {
                $table->text('client_secret')->nullable();
            }
            if (!Schema::hasColumn('ecom_accounts', 'token_expires_at')) {
                $table->timestamp('token_expires_at')->nullable();
            }
        });
    }

    public function down(): void
    {
        foreach (self::COLUMNS as $column) {
            if (Schema::hasColumn('ecom_accounts', $column)) {
                Schema::table('ecom_accounts', function (Blueprint $table) use ($column) {
                    $table->dropColumn($column);
                });
            }
        }
    }
};
