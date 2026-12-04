<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Hide unused rows from Global Settings -> Common Settings.
 *
 * The four sync switches are old copies: the direction cards on the same page
 * (product_sync_enabled etc.) are what the code uses. Rows are deactivated,
 * not deleted, so this can be rolled back.
 */
return new class extends Migration
{
    private const KEYS = [
        'sync_products_enabled',
        'sync_inventory_enabled',
        'sync_orders_enabled',
        'sync_customers_enabled',
        'shopify_channel_enabled',
        'amazon_channel_enabled',
        'amazon_display_name',
    ];

    public function up(): void
    {
        $this->setActive(false);
    }

    public function down(): void
    {
        $this->setActive(true);
    }

    private function setActive(bool $active): void
    {
        DB::table('connector_settings')
            ->where('group', 'general')
            ->whereIn('key', self::KEYS)
            ->update(['is_active' => $active, 'updated_at' => now()]);

        Cache::forget('connector_settings_all');
    }
};
