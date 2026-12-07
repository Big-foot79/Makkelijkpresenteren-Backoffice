<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('odoo_exports', function (Blueprint $table) {
            // Possibly already in Odoo (found by name, without barcode): a person chose "new product anyway".
            $table->boolean('confirmed_new')->default(false)->after('odoo_category_id');
        });
    }

    public function down(): void
    {
        Schema::table('odoo_exports', function (Blueprint $table) {
            $table->dropColumn('confirmed_new');
        });
    }
};
