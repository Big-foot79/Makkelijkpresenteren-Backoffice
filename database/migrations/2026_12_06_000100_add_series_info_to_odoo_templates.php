<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('odoo_templates', function (Blueprint $table) {
            // A series: which attribute its variants differ on ("Uitvoering", or e.g. "size"), and the
            // template's own price (house style: 0, the full price on each variant).
            $table->string('attribute')->nullable()->after('variant_count');
            $table->unsignedTinyInteger('attribute_count')->default(0)->after('attribute');
            $table->decimal('list_price', 12, 2)->nullable()->after('attribute_count');
        });
    }

    public function down(): void
    {
        Schema::table('odoo_templates', function (Blueprint $table) {
            $table->dropColumn(['attribute', 'attribute_count', 'list_price']);
        });
    }
};
