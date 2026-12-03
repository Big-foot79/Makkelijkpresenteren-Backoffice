<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 4e: nothing is ever deleted from the shop (decision 27 Nov 2026).
 *  active -> phasing_out (phase A: hidden from catalogue and search, page stays, orderable while a
 *  supplier has stock) -> archived (phase B: 301 redirect to the successor or category).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->string('lifecycle', 20)->nullable()->after('status');            // null = active, phasing_out, archived
            $table->timestamp('lifecycle_changed_at')->nullable()->after('lifecycle');
            $table->foreignId('successor_id')->nullable()->after('lifecycle_changed_at')->constrained('products')->nullOnDelete();
            $table->date('unavailable_since')->nullable()->after('successor_id');      // first day no supplier carries it
            $table->timestamp('phase_out_proposed_at')->nullable()->after('unavailable_since');
            $table->string('phase_out_reason')->nullable()->after('phase_out_proposed_at');
        });

        Schema::table('price_lists', function (Blueprint $table) {
            $table->boolean('is_range')->default(false)->after('assume_available'); // a manufacturer's current range
        });

        DB::table('settings')->insert([
            ['key' => 'lifecycle.days_before_proposal', 'value' => '14', 'is_secret' => false, 'created_at' => now(), 'updated_at' => now()],
            ['key' => 'lifecycle.months_before_archive', 'value' => '6', 'is_secret' => false, 'created_at' => now(), 'updated_at' => now()],
        ]);
    }

    public function down(): void
    {
        DB::table('settings')->whereIn('key', ['lifecycle.days_before_proposal', 'lifecycle.months_before_archive'])->delete();

        Schema::table('price_lists', function (Blueprint $table) {
            $table->dropColumn('is_range');
        });

        Schema::table('products', function (Blueprint $table) {
            $table->dropConstrainedForeignId('successor_id');
            $table->dropColumn(['lifecycle', 'lifecycle_changed_at', 'unavailable_since', 'phase_out_proposed_at', 'phase_out_reason']);
        });
    }
};
