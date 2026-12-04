<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void {
        Schema::create('settings', function (Blueprint $table) {
            $table->string('key')->primary();
            $table->longText('value')->nullable();
            $table->timestamps();
        });

        // Empty company-wide Amazon contact; fill in per install
        DB::table('settings')->insert([
            'key'        => 'amazon_company_contact',
            'value'      => json_encode([[
                'contact_name'   => '',
                'phone_number'   => '',
                'address_line1'  => '',
                'city'           => '',
                'state_or_region'=> '',
                'postal_code'    => '',
                'country_code'   => '',
            ]]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void {
        Schema::dropIfExists('settings');
    }
};