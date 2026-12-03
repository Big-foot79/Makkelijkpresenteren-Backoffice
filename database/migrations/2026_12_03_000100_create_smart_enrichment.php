<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 4d: proposals with a reason, confirmed by a person.
 *  - mount advice: which mounts in the shop fit a display (VESA pattern, weight, screen size);
 *  - "Geschikt voor": what a product is meant for, derived from its specifications.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mount_suggestions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('display_id')->constrained('products')->cascadeOnDelete();
            $table->foreignId('mount_id')->constrained('products')->cascadeOnDelete();
            $table->string('reason', 500);
            $table->unsignedSmallInteger('score')->default(0);  // higher = better fit
            $table->string('status', 20)->default('proposed');  // proposed, accepted, rejected
            $table->timestamps();

            $table->unique(['display_id', 'mount_id']);
        });

        Schema::table('products', function (Blueprint $table) {
            $table->json('applications')->nullable()->after('focus_keyword');  // {signage: {status, reason}, ...}
            $table->json('upsell_ids')->nullable()->after('applications');     // accepted accessories (backoffice product ids)
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn(['applications', 'upsell_ids']);
        });

        Schema::dropIfExists('mount_suggestions');
    }
};
