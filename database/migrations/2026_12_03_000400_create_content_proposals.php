<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * AI text proposals next to the current text. An empty field is filled directly (nothing to compare);
 * a field that has text gets a proposal that a person takes over or leaves.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('content_proposals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->string('field', 30);
            $table->longText('current_value')->nullable();
            $table->longText('proposed_value');
            $table->string('source', 20)->default('ai');
            $table->string('status', 20)->default('proposed');   // proposed, accepted, rejected
            $table->foreignId('decided_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'product_id']);
        });

        DB::table('settings')->insert(['key' => 'ai.use_examples', 'value' => '1', 'is_secret' => false, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function down(): void
    {
        DB::table('settings')->where('key', 'ai.use_examples')->delete();
        Schema::dropIfExists('content_proposals');
    }
};
