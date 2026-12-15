<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Webhook log: "source" was limited to 'shopify'; 3PL webhooks log with source '3pl'. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('webhook_logs', function (Blueprint $table) {
            $table->string('source', 30)->default('shopify')->change();
        });
    }

    public function down(): void
    {
        // A text column cannot be turned back into the one-value enum safely.
    }
};
