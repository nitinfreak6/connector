<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('connector_settings')) {
            return;
        }

        $types = [
            'warehouse'        => 'Warehouse',
            'category'         => 'Category',
            'shipping'         => 'Shipping',
            'pricelist'        => 'Pricelist',
            'payment'          => 'Payment',
            'channel'          => 'Channel',
            'sales_order_type' => 'Order Type',
            'sales_rep'        => 'Sales Rep',
            'product_size'     => 'Product Size',
            'tax'              => 'Tax',
        ];

        $sort = 200;

        foreach ($types as $type => $label) {
            foreach ([
                'erp'  => "Default {$label} (ERP) — fallback when ecom value is not mapped",
                'ecom' => "Default {$label} (Ecom) — fallback when ERP value is not mapped",
            ] as $side => $description) {
                $key = "mapping_default_{$type}_{$side}";

                if (DB::table('connector_settings')->where('key', $key)->exists()) {
                    continue;
                }

                DB::table('connector_settings')->insert([
                    'group'       => 'mapping_defaults',
                    'key'         => $key,
                    'label'       => $description,
                    'value'       => '',
                    'is_secret'   => false,
                    'is_active'   => true,
                    'description' => 'Global fallback for all store×ERP pairs when channel_mappings has no matching row.',
                    'sort_order'  => $sort++,
                    'created_at'  => now(),
                    'updated_at'  => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        if (!Schema::hasTable('connector_settings')) {
            return;
        }

        DB::table('connector_settings')
            ->where('group', 'mapping_defaults')
            ->where('key', 'like', 'mapping_default_%')
            ->delete();
    }
};
