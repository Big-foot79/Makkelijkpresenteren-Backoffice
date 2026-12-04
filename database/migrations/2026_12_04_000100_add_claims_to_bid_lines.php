<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Phase 5e. When a bid line was ordered, and when its kick-back was claimed. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bid_lines', function (Blueprint $table) {
            $table->date('ordered_at')->nullable()->after('quantity_ordered')->index();
            $table->timestamp('claimed_at')->nullable()->after('ordered_at')->index();
            $table->string('claim_reference', 100)->nullable()->after('claimed_at');
        });
    }

    public function down(): void
    {
        Schema::table('bid_lines', fn (Blueprint $table) => $table->dropColumn(['ordered_at', 'claimed_at', 'claim_reference']));
    }
};
