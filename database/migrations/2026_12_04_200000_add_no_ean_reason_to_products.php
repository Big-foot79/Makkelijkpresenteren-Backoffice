<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            // Linked to the shop on purpose without EAN: bundle, brand_without_ean or phase_out.
            $table->string('no_ean_reason', 30)->nullable()->after('ean');
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn('no_ean_reason');
        });
    }
};
