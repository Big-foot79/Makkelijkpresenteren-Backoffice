<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            // Last margin check against the agreed purchase price (bid, price list or advice price minus brand discount).
            $table->json('margin_check')->nullable();
            $table->timestamp('margin_low_since')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn(['margin_check', 'margin_low_since']);
        });
    }
};
