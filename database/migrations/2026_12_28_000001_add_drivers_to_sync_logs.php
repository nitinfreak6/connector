<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Sync log rows record their shop type and ERP, so each keeps its own name on screen. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sync_logs', function (Blueprint $table) {
            $table->string('ecom_driver', 30)->nullable()->after('direction');
            $table->string('erp_driver', 30)->nullable()->after('ecom_driver');
        });

        // Older rows: filled only where the sync mappings leave one possible answer.
        DB::table('sync_logs')->select('id', 'direction', 'entity_id')->orderBy('id')->chunkById(500, function ($logs) {
            foreach ($logs as $log) {
                if ((string) $log->entity_id === '') {
                    continue;
                }

                $rows = DB::table('sync_mappings')
                    ->where($log->direction === 'erp_to_ecom' ? 'erp_id' : 'ecom_id', (string) $log->entity_id)
                    ->where('last_sync_direction', $log->direction)
                    ->get(['ecom_driver', 'erp_driver']);

                $known = [];
                foreach (['ecom_driver', 'erp_driver'] as $column) {
                    $values = $rows->pluck($column)->filter()->unique();
                    if ($values->count() === 1) {
                        $known[$column] = $values->first();
                    }
                }

                if ($known !== []) {
                    DB::table('sync_logs')->where('id', $log->id)->update($known);
                }
            }
        });
    }

    public function down(): void
    {
        Schema::table('sync_logs', function (Blueprint $table) {
            $table->dropColumn(['ecom_driver', 'erp_driver']);
        });
    }
};
