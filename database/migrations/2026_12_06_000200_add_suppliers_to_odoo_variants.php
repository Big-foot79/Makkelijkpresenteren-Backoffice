<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('odoo_variants', function (Blueprint $table) {
            // Distributors that carry this barcode (e.g. "Audiobizz, TD Synnex"), also for products not in the shop.
            $table->string('suppliers')->nullable()->after('matched_by');
        });
    }

    public function down(): void
    {
        Schema::table('odoo_variants', function (Blueprint $table) {
            $table->dropColumn('suppliers');
        });
    }
};
