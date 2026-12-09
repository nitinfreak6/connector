<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The e-commerce and ERP display names used to be filled in with the platform's
 * name (Shopify, Odoo) and then stayed that way after switching platform.
 * A name that is just a platform's own name is emptied, so it follows the
 * selected platform. A name someone typed themselves is kept.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['ecom_display_name' => 'ecom', 'erp_display_name' => 'erp'] as $key => $group) {
            $labels = collect((array) config("connectors.{$group}", []))
                ->map(fn ($driver) => mb_strtolower(trim((string) ($driver['label'] ?? ''))))
                ->filter()
                ->all();

            DB::table('connector_settings')->where('key', $key)->get()->each(function ($row) use ($labels) {
                if (in_array(mb_strtolower(trim((string) $row->value)), $labels, true)) {
                    DB::table('connector_settings')->where('id', $row->id)->update(['value' => '']);
                }
            });
        }

        \Illuminate\Support\Facades\Cache::flush();
    }

    public function down(): void
    {
        // The old values cannot be told apart from a custom name; nothing to restore.
    }
};
