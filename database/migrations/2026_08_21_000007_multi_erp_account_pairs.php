<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('erp_accounts')) {
            Schema::create('erp_accounts', function (Blueprint $table) {
                $table->id();
                $table->string('name');
                $table->string('driver', 50);
                $table->string('url')->nullable();
                $table->text('api_key')->nullable();
                $table->text('api_secret')->nullable();
                $table->string('db_name')->nullable();
                $table->string('username')->nullable();
                $table->string('company')->nullable();
                $table->string('warehouse')->nullable();
                $table->string('selling_price_list')->nullable();
                $table->unsignedSmallInteger('timeout')->default(30);
                $table->json('meta')->nullable();
                $table->boolean('is_active')->default(true);
                $table->boolean('is_default')->default(false);
                $table->timestamps();

                $table->index(['driver', 'is_active']);
            });
        }

        if (!Schema::hasTable('account_pairs')) {
            Schema::create('account_pairs', function (Blueprint $table) {
                $table->id();
                $table->string('name')->nullable();
                $table->unsignedBigInteger('ecom_account_id');
                $table->unsignedBigInteger('erp_account_id');
                $table->boolean('is_active')->default(true);
                $table->boolean('is_default')->default(false);
                $table->timestamps();

                $table->unique(['ecom_account_id', 'erp_account_id'], 'account_pairs_unique');
                $table->index(['is_active']);
            });
        }

        if (Schema::hasTable('product_field_configs') && !Schema::hasColumn('product_field_configs', 'ecom_account_id')) {
            Schema::table('product_field_configs', function (Blueprint $table) {
                $table->unsignedBigInteger('ecom_account_id')->nullable()->after('erp_driver');
                $table->unsignedBigInteger('erp_account_id')->nullable()->after('ecom_account_id');
                $table->index(['entity_type', 'ecom_account_id', 'erp_account_id'], 'pfc_entity_accounts_idx');
            });
        }

        if (Schema::hasTable('sync_mappings') && !Schema::hasColumn('sync_mappings', 'erp_account_id')) {
            Schema::table('sync_mappings', function (Blueprint $table) {
                $table->unsignedBigInteger('erp_account_id')->nullable()->after('ecom_account_id');
                $table->index(['entity_type', 'erp_account_id'], 'sync_mappings_erp_account_idx');
            });
        }

        if (Schema::hasTable('channel_mappings') && !Schema::hasColumn('channel_mappings', 'erp_account_id')) {
            Schema::table('channel_mappings', function (Blueprint $table) {
                $table->unsignedBigInteger('erp_account_id')->nullable()->after('ecom_account_id');
            });
        }

        if (Schema::hasTable('sync_queue_state') && !Schema::hasColumn('sync_queue_state', 'erp_account_id')) {
            Schema::table('sync_queue_state', function (Blueprint $table) {
                try {
                    $table->dropUnique('sync_queue_state_type_account_unique');
                } catch (\Throwable) {
                }
            });

            Schema::table('sync_queue_state', function (Blueprint $table) {
                if (!Schema::hasColumn('sync_queue_state', 'erp_account_id')) {
                    $table->unsignedBigInteger('erp_account_id')->nullable()->after('ecom_account_id');
                }

                $table->unique(
                    ['sync_type', 'ecom_account_id', 'erp_account_id'],
                    'sync_queue_state_type_pair_unique'
                );
            });
        }

        $this->seedDefaultErpAccount();
        $this->seedDefaultAccountPairs();
        $this->backfillAccountColumns();
    }

    public function down(): void
    {
        if (Schema::hasTable('sync_queue_state') && Schema::hasColumn('sync_queue_state', 'erp_account_id')) {
            Schema::table('sync_queue_state', function (Blueprint $table) {
                try {
                    $table->dropUnique('sync_queue_state_type_pair_unique');
                } catch (\Throwable) {
                }
                $table->dropColumn('erp_account_id');
                $table->unique(['sync_type', 'ecom_account_id'], 'sync_queue_state_type_account_unique');
            });
        }

        if (Schema::hasTable('channel_mappings') && Schema::hasColumn('channel_mappings', 'erp_account_id')) {
            Schema::table('channel_mappings', function (Blueprint $table) {
                $table->dropColumn('erp_account_id');
            });
        }

        if (Schema::hasTable('sync_mappings') && Schema::hasColumn('sync_mappings', 'erp_account_id')) {
            Schema::table('sync_mappings', function (Blueprint $table) {
                $table->dropIndex('sync_mappings_erp_account_idx');
                $table->dropColumn('erp_account_id');
            });
        }

        if (Schema::hasTable('product_field_configs')) {
            Schema::table('product_field_configs', function (Blueprint $table) {
                if (Schema::hasColumn('product_field_configs', 'ecom_account_id')) {
                    $table->dropIndex('pfc_entity_accounts_idx');
                    $table->dropColumn(['ecom_account_id', 'erp_account_id']);
                }
            });
        }

        Schema::dropIfExists('account_pairs');
        Schema::dropIfExists('erp_accounts');
    }

    private function seedDefaultErpAccount(): void
    {
        if (!Schema::hasTable('erp_accounts') || DB::table('erp_accounts')->exists()) {
            return;
        }

        if (!Schema::hasTable('connector_settings')) {
            return;
        }

        $settings = \App\Models\ConnectorSetting::where('is_active', true)->get()->keyBy('key');
        $erpDriver = trim((string) ($settings['erp_driver']->value ?? config('connectors.default_erp', 'erpnext')));

        $data = [
            'name'        => 'Default ' . ucfirst($erpDriver),
            'driver'      => $erpDriver,
            'is_active'   => true,
            'is_default'  => true,
            'timeout'     => 30,
        ];

        if ($erpDriver === 'erpnext') {
            $data['url']                 = rtrim((string) ($settings['erpnext_url']->value ?? ''), '/');
            $data['api_key']             = ($settings['erpnext_api_key'] ?? null)?->getDecryptedValue() ?? '';
            $data['api_secret']          = ($settings['erpnext_api_secret'] ?? null)?->getDecryptedValue();
            $data['company']             = (string) ($settings['erpnext_company']->value ?? '');
            $data['warehouse']           = (string) ($settings['erpnext_warehouse']->value ?? '');
            $data['selling_price_list']  = trim((string) ($settings['erpnext_selling_price_list']->value ?? 'Standard Selling'));
            $data['timeout']             = (int) ($settings['erpnext_timeout']->value ?? 30);
            $mapRaw                      = (string) ($settings['erpnext_warehouse_map']->value ?? '{}');
            $data['meta']                = ['warehouse_map' => json_decode($mapRaw, true) ?: []];
        } else {
            $data['url']      = (string) ($settings['odoo_url']->value ?? '');
            $data['db_name']  = (string) ($settings['odoo_db']->value ?? '');
            $data['username'] = (string) ($settings['odoo_username']->value ?? '');
            $data['api_key']  = ($settings['odoo_api_key'] ?? null)?->getDecryptedValue() ?? '';
            $mapRaw           = (string) ($settings['odoo_location_map']->value ?? '{}');
            $data['meta']     = ['location_map' => json_decode($mapRaw, true) ?: []];
        }

        if (trim((string) ($data['url'] ?? '')) === '') {
            return;
        }

        \App\Models\ErpAccount::create($data);
    }

    private function seedDefaultAccountPairs(): void
    {
        if (!Schema::hasTable('account_pairs') || DB::table('account_pairs')->exists()) {
            return;
        }

        $erp = \App\Models\ErpAccount::active()->orderByDesc('is_default')->first();
        if (!$erp) {
            return;
        }

        $ecomAccounts = \App\Models\EcomAccount::active()->get();
        if ($ecomAccounts->isEmpty()) {
            return;
        }

        foreach ($ecomAccounts as $i => $ecom) {
            \App\Models\AccountPair::create([
                'name'            => ($ecom->name ?: $ecom->shopHandle()) . ' → ' . $erp->name,
                'ecom_account_id' => $ecom->id,
                'erp_account_id'  => $erp->id,
                'is_active'       => true,
                'is_default'      => $i === 0,
            ]);
        }
    }

    private function backfillAccountColumns(): void
    {
        $defaultErp  = \App\Models\ErpAccount::active()->orderByDesc('is_default')->first();
        $defaultEcom = \App\Models\EcomAccount::active()->orderByDesc('is_default')->first();

        if (!$defaultErp || !$defaultEcom) {
            return;
        }

        if (Schema::hasTable('product_field_configs') && Schema::hasColumn('product_field_configs', 'ecom_account_id')) {
            DB::table('product_field_configs')
                ->whereNull('ecom_account_id')
                ->update([
                    'ecom_account_id' => $defaultEcom->id,
                    'erp_account_id'  => $defaultErp->id,
                ]);
        }

        if (Schema::hasTable('sync_mappings') && Schema::hasColumn('sync_mappings', 'erp_account_id')) {
            DB::table('sync_mappings')
                ->whereNull('erp_account_id')
                ->update(['erp_account_id' => $defaultErp->id]);
        }

        if (Schema::hasTable('channel_mappings') && Schema::hasColumn('channel_mappings', 'erp_account_id')) {
            DB::table('channel_mappings')
                ->whereNull('erp_account_id')
                ->update(['erp_account_id' => $defaultErp->id]);
        }

        if (Schema::hasTable('sync_queue_state') && Schema::hasColumn('sync_queue_state', 'erp_account_id')) {
            DB::table('sync_queue_state')
                ->whereNull('erp_account_id')
                ->update(['erp_account_id' => $defaultErp->id]);
        }
    }
};
