<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** Legacy global Shopify credential keys — replaced by ecom_accounts. */
    private const LEGACY_SHOPIFY_KEYS = [
        'shopify_shop',
        'shopify_store_url',
        'shopify_access_token',
        'shopify_api_version',
        'shopify_webhook_secret',
    ];

    public function up(): void
    {
        if (!DB::getSchemaBuilder()->hasTable('connector_settings')) {
            return;
        }

        DB::table('connector_settings')
            ->whereIn('key', self::LEGACY_SHOPIFY_KEYS)
            ->update(['is_active' => false]);
    }

    public function down(): void
    {
        if (!DB::getSchemaBuilder()->hasTable('connector_settings')) {
            return;
        }

        DB::table('connector_settings')
            ->whereIn('key', self::LEGACY_SHOPIFY_KEYS)
            ->update(['is_active' => true]);
    }
};
