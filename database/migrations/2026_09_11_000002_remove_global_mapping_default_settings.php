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

        DB::table('connector_settings')
            ->where('group', 'mapping_defaults')
            ->orWhere('key', 'like', 'mapping_default_%')
            ->delete();
    }

    public function down(): void
    {
        // Global mapping defaults replaced by per-account fields — no restore.
    }
};
