<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Dispatch rows of a 3PL order: true once the shipment that closed the order has
 * been seen, so the order is no longer polled for more parcels. Before partial
 * shipments, a 3PL dispatch was only reported once the whole order had shipped,
 * so existing 3PL dispatch rows are complete.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('sync_mappings', 'order_complete')) {
            return;
        }

        Schema::table('sync_mappings', function (Blueprint $table) {
            $table->boolean('order_complete')->default(false);
        });

        DB::table('sync_mappings')
            ->where('entity_type', 'dispatch')
            ->where('ecom_driver', '3pl')
            ->update(['order_complete' => true]);
    }

    public function down(): void
    {
        if (Schema::hasColumn('sync_mappings', 'order_complete')) {
            Schema::table('sync_mappings', function (Blueprint $table) {
                $table->dropColumn('order_complete');
            });
        }
    }
};
