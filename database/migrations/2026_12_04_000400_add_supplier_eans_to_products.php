<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Other EANs under which distributors carry the same product (same manufacturer part number and brand).
 * Manufacturers use several EANs per model (region, packaging); without this a product the distributor
 * carries under another EAN looked unavailable and without purchase price (R2, 4 December 2026).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->json('supplier_eans')->nullable()->after('ean');
        });
    }

    public function down(): void
    {
        Schema::table('products', fn (Blueprint $table) => $table->dropColumn('supplier_eans'));
    }
};
