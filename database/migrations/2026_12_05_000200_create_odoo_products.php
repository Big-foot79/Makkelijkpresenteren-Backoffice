<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 7: a read-only copy of the Odoo products (Pro-Vision), linked to backoffice products on barcode.
 * A template (product.template) holds one or more variants (product.product), e.g. "Sony - BZ35L Series"
 * with one variant per screen size.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('odoo_templates', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('odoo_id')->unique();
            $table->string('name');
            $table->unsignedBigInteger('category_id')->nullable();
            $table->string('category')->nullable();
            $table->json('tags')->nullable();
            $table->string('type', 20)->nullable();
            $table->unsignedBigInteger('company_id')->nullable();
            $table->string('created_by')->nullable();
            $table->timestamp('odoo_created_at')->nullable();
            $table->timestamp('odoo_updated_at')->nullable();
            $table->unsignedInteger('variant_count')->default(0);
            // Report: what to clean up, and a proposal in the house style "Merk - Serie/Type - extra -".
            $table->json('findings')->nullable();
            $table->string('proposed_name')->nullable();
            $table->timestamp('findings_since')->nullable()->index();
            $table->timestamp('fetched_at')->nullable();
            $table->timestamps();
        });

        Schema::create('odoo_variants', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('odoo_id')->unique();
            $table->unsignedBigInteger('odoo_template_id')->index();
            $table->string('name');
            $table->string('barcode', 20)->nullable()->index();
            $table->string('default_code', 100)->nullable();
            $table->decimal('cost_price', 12, 2)->nullable();
            $table->decimal('sales_price', 12, 2)->nullable();
            $table->foreignId('product_id')->nullable()->constrained()->nullOnDelete();
            $table->string('matched_by', 20)->nullable(); // ean, supplier_ean
            $table->timestamp('fetched_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('odoo_variants');
        Schema::dropIfExists('odoo_templates');
        DB::table('settings')->whereIn('key', ['odoo.url', 'odoo.database', 'odoo.company_id', 'odoo.api_key', 'odoo.key_expires_at'])->delete();
    }
};
