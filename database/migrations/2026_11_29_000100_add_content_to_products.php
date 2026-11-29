<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 4: the backoffice owns product content (decision 28 Nov 2026). It is edited and approved here
 * and published to WooCommerce; WordPress is only for the site's own pages.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->text('short_description')->nullable()->after('name');
            $table->longText('description')->nullable()->after('short_description');
            $table->json('images')->nullable()->after('description');        // [{id?, src, alt?}] in order; first = main image
            $table->json('specifications')->nullable()->after('images');      // WooCommerce attributes: [{id?, name, options[], visible}]
            $table->json('categories')->nullable()->after('specifications');  // [woo category id, ...]
            $table->string('seo_title')->nullable()->after('categories');
            $table->string('seo_description', 320)->nullable()->after('seo_title');
            $table->string('focus_keyword')->nullable()->after('seo_description');
            $table->string('content_status', 20)->nullable()->after('focus_keyword'); // concept, approved, published
            $table->timestamp('content_published_at')->nullable()->after('content_status');
        });

        Schema::create('woo_categories', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('woo_id')->unique();
            $table->unsignedBigInteger('parent_woo_id')->nullable();
            $table->string('name');
            $table->string('path')->nullable();        // "Beeldschermen > Interactieve displays"
            $table->unsignedInteger('count')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('woo_categories');

        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn(['short_description', 'description', 'images', 'specifications', 'categories', 'seo_title', 'seo_description', 'focus_keyword', 'content_status', 'content_published_at']);
        });
    }
};
