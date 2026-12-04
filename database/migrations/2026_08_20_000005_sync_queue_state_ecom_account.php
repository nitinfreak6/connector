<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('sync_queue_state')) {
            return;
        }

        if (!Schema::hasColumn('sync_queue_state', 'ecom_account_id')) {
            Schema::table('sync_queue_state', function (Blueprint $table) {
                $table->unsignedBigInteger('ecom_account_id')->nullable()->after('sync_type');
                $table->index(['sync_type', 'ecom_account_id'], 'sync_queue_state_ecom_account_idx');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('sync_queue_state') && Schema::hasColumn('sync_queue_state', 'ecom_account_id')) {
            Schema::table('sync_queue_state', function (Blueprint $table) {
                try {
                    $table->dropIndex('sync_queue_state_ecom_account_idx');
                } catch (\Throwable) {
                }
                $table->dropColumn('ecom_account_id');
            });
        }
    }
};
