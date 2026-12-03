<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 4f. "Ons advies": the shop's own advice, written by a person, per series and purpose rather
 * than per product. Plus a list of typical AI phrases the AI must not use and the audit flags.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('advices', function (Blueprint $table) {
            $table->id();
            $table->string('title');                         // internal: "iiyama LH-serie voor signage"
            $table->string('application', 30)->nullable();   // ApplicationAdvisor::APPLICATIONS
            $table->text('body');
            $table->string('author_name')->nullable();
            $table->string('author_role')->nullable();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('advice_product', function (Blueprint $table) {
            $table->foreignId('advice_id')->constrained('advices')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->primary(['advice_id', 'product_id']);
        });

        $phrases = [
            'naadloos', 'naadloze', 'ideale keuze', 'perfecte keuze', 'perfecte oplossing', 'de ultieme',
            'of je nu', 'of u nu', 'of het nu gaat om', 'naar een hoger niveau', 'revolutionair', 'baanbrekend',
            'ongeëvenaard', 'state-of-the-art', 'toonaangevend', 'moeiteloos', 'game-changer', 'must-have',
            'geen compromissen', 'in de wereld van', 'in de huidige', 'ontdek de', 'kortom', 'tot leven',
            'een echte blikvanger', 'til je', 'til uw',
        ];

        DB::table('settings')->insert(['key' => 'ai.banned_phrases', 'value' => implode("\n", $phrases), 'is_secret' => false, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function down(): void
    {
        DB::table('settings')->where('key', 'ai.banned_phrases')->delete();
        Schema::dropIfExists('advice_product');
        Schema::dropIfExists('advices');
    }
};
