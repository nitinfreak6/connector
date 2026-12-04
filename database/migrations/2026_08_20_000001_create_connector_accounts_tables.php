<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('ecom_accounts')) {
            Schema::create('ecom_accounts', function (Blueprint $table) {
                $table->id();
                $table->string('name');
                $table->string('driver', 50);
                $table->string('shop')->nullable();
                $table->text('access_token')->nullable();
                $table->string('api_version', 20)->nullable();
                $table->text('webhook_secret')->nullable();
                $table->boolean('is_active')->default(true);
                $table->boolean('is_default')->default(false);
                $table->timestamps();

                $table->index(['driver', 'is_active']);
            });
        }

        if (Schema::hasTable('sync_mappings') && !Schema::hasColumn('sync_mappings', 'ecom_account_id')) {
            Schema::table('sync_mappings', function (Blueprint $table) {
                $table->unsignedBigInteger('ecom_account_id')->nullable()->after('ecom_driver');
                $table->index(['entity_type', 'ecom_account_id'], 'sync_mappings_ecom_account_idx');
            });
        }

        $this->seedDefaultShopifyAccount();
    }

    public function down(): void
    {
        if (Schema::hasTable('sync_mappings') && Schema::hasColumn('sync_mappings', 'ecom_account_id')) {
            Schema::table('sync_mappings', function (Blueprint $table) {
                $table->dropIndex('sync_mappings_ecom_account_idx');
                $table->dropColumn('ecom_account_id');
            });
        }

        Schema::dropIfExists('ecom_accounts');
    }

    private function seedDefaultShopifyAccount(): void
    {
        if (!Schema::hasTable('connector_settings') || DB::table('ecom_accounts')->exists()) {
            return;
        }

        $settings = \App\Models\ConnectorSetting::where('is_active', true)->get()->keyBy('key');
        $ecomDriver = trim((string) ($settings['ecom_driver']->value ?? config('connectors.default_ecom', 'shopify')));

        if ($ecomDriver !== 'shopify') {
            return;
        }

        $shop = trim((string) ($settings['shopify_shop']->value ?? ''));
        if ($shop === '') {
            return;
        }

        $tokenSetting = $settings['shopify_access_token'] ?? null;

        \App\Models\EcomAccount::create([
            'name'           => $shop,
            'driver'         => 'shopify',
            'shop'           => $shop,
            'access_token'   => $tokenSetting?->getDecryptedValue() ?? '',
            'api_version'    => (string) ($settings['shopify_api_version']->value ?? '2024-01'),
            'webhook_secret' => ($settings['shopify_webhook_secret'] ?? null)?->getDecryptedValue(),
            'is_active'      => true,
            'is_default'     => true,
        ]);
    }
};
