<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Restoring the Yoast fields from the old site (they were lost in the move to the new site).
 * One row per old product: what it had, which backoffice product it was matched to, what happened.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('seo_restore_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('old_woo_id')->unique();
            $table->string('name')->nullable();
            $table->string('sku', 100)->nullable();
            $table->string('ean', 14)->nullable();
            $table->string('slug')->nullable();
            $table->string('seo_title')->nullable();
            $table->string('seo_description', 500)->nullable();
            $table->string('focus_keyword')->nullable();
            $table->foreignId('product_id')->nullable()->constrained()->nullOnDelete();
            $table->string('matched_by', 10)->nullable();   // sku, ean, slug, name
            $table->string('result', 20);                   // restored, kept, partly, no_seo, not_found
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('seo_restore_items');
    }
};
