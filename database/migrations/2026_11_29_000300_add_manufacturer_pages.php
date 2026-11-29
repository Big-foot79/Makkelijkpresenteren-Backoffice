<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Manufacturer pages as an extra source for the AI texts, held on a tight leash: only the website(s)
 * set per brand, and only a page that mentions the model number.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('brand_terms', function (Blueprint $table) {
            $table->json('website_domains')->nullable()->after('bid_source'); // e.g. ["pro.sony"]
        });

        // The discount is no longer required: a brand can be listed only for its website.
        Schema::table('brand_terms', function (Blueprint $table) {
            $table->decimal('discount_percent', 5, 2)->default(0)->change();
        });

        Schema::table('products', function (Blueprint $table) {
            $table->string('manufacturer_url', 500)->nullable()->after('focus_keyword');
            $table->text('manufacturer_text')->nullable()->after('manufacturer_url');
            $table->timestamp('manufacturer_checked_at')->nullable()->after('manufacturer_text');
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn(['manufacturer_url', 'manufacturer_text', 'manufacturer_checked_at']);
        });

        Schema::table('brand_terms', function (Blueprint $table) {
            $table->dropColumn('website_domains');
        });
    }
};
