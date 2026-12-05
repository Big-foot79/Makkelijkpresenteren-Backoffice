<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('odoo_variants', function (Blueprint $table) {
            // For linked variants: the backoffice's expected purchase, to see when Odoo's cost price is out of date.
            $table->decimal('expected_cost', 12, 2)->nullable()->after('sales_price');
            $table->boolean('cost_differs')->default(false)->index()->after('expected_cost');
            // Changed in Odoo by hand after the backoffice wrote it.
            $table->string('changed_by_hand')->nullable()->after('cost_differs');
        });
    }

    public function down(): void
    {
        Schema::table('odoo_variants', function (Blueprint $table) {
            $table->dropColumn(['expected_cost', 'cost_differs', 'changed_by_hand']);
        });
    }
};
