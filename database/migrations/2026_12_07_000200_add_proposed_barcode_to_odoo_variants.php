<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('odoo_variants', function (Blueprint $table) {
            // Odoo variant without barcode, recognised on brand + model at a distributor: the EAN to give it.
            $table->string('proposed_barcode', 14)->nullable()->after('barcode');
            $table->string('proposed_barcode_from')->nullable()->after('proposed_barcode');
        });
    }

    public function down(): void
    {
        Schema::table('odoo_variants', function (Blueprint $table) {
            $table->dropColumn(['proposed_barcode', 'proposed_barcode_from']);
        });
    }
};
