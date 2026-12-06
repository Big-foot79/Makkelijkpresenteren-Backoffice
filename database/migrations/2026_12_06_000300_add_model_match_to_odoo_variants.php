<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('odoo_variants', function (Blueprint $table) {
            // Recognised on model number in a brand's price list (for products without barcode, e.g. Q-SYS).
            $table->string('list_model', 100)->nullable()->after('suppliers');
            $table->decimal('advice_price', 12, 2)->nullable()->after('list_model');
        });
    }

    public function down(): void
    {
        Schema::table('odoo_variants', function (Blueprint $table) {
            $table->dropColumn(['list_model', 'advice_price']);
        });
    }
};
