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

        Schema::table('sync_queue_state', function (Blueprint $table) {
            // Legacy: one row per sync_type. Multi-account needs one row per (sync_type, store).
            try {
                $table->dropUnique('sync_queue_state_sync_type_unique');
            } catch (\Throwable) {
                try {
                    $table->dropUnique(['sync_type']);
                } catch (\Throwable) {
                }
            }

            try {
                $table->dropIndex('sync_queue_state_ecom_account_idx');
            } catch (\Throwable) {
            }
        });

        Schema::table('sync_queue_state', function (Blueprint $table) {
            if (!Schema::hasColumn('sync_queue_state', 'ecom_account_id')) {
                $table->unsignedBigInteger('ecom_account_id')->nullable()->after('sync_type');
            }

            $table->unique(
                ['sync_type', 'ecom_account_id'],
                'sync_queue_state_type_account_unique'
            );
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('sync_queue_state')) {
            return;
        }

        Schema::table('sync_queue_state', function (Blueprint $table) {
            try {
                $table->dropUnique('sync_queue_state_type_account_unique');
            } catch (\Throwable) {
            }

            $table->index(['sync_type', 'ecom_account_id'], 'sync_queue_state_ecom_account_idx');
            $table->unique('sync_type', 'sync_queue_state_sync_type_unique');
        });
    }
};
