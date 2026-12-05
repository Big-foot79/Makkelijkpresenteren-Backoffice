<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 7e: what goes to Odoo. One row per product chosen with "Naar Odoo", independent of the shop:
 * a shop product or a distributor article (e.g. Audiobizz). A person checks the proposal, then it is
 * written as a new product, as a new variant ("Uitvoering") of a series, or as prices of an existing one.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('odoo_categories', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('odoo_id')->unique();
            $table->string('name');
            $table->timestamps();
        });

        Schema::create('odoo_exports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('supplier_item_id')->nullable()->constrained()->nullOnDelete();
            $table->string('ean', 14)->nullable()->index();
            $table->string('brand', 100)->nullable();
            $table->string('model', 100)->nullable();      // the "Uitvoering" value, e.g. 85BZ35P
            $table->string('series', 100)->nullable();     // e.g. "BZ35L Series"; empty = single product
            $table->string('extra')->nullable();           // e.g. "8,500lm - WUXGA - Laser Projector"
            $table->unsignedBigInteger('odoo_template_id')->nullable(); // add as variant to this existing template
            $table->unsignedBigInteger('odoo_category_id')->nullable();
            $table->decimal('cost_price', 12, 2)->nullable();
            $table->string('cost_source')->nullable();
            $table->decimal('sales_price', 12, 2)->nullable();
            $table->string('price_source')->nullable();   // advice price, or cost x 1.3
            $table->string('status', 20)->default('draft'); // draft, ready, done, failed
            $table->string('action', 20)->nullable();       // new, variant, prices
            $table->unsignedBigInteger('odoo_variant_id')->nullable();
            $table->text('message')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('written_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('odoo_exports');
        Schema::dropIfExists('odoo_categories');
    }
};
