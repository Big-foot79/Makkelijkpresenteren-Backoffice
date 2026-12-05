<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Restoring SEO from the old site is done. What stays: the SEO you wrote yourselves, as examples for the AI.
 * The old site's address and read key are removed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('seo_examples', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name')->nullable();
            $table->string('seo_title');
            $table->string('seo_description', 500)->nullable();
            $table->string('focus_keyword')->nullable();
            $table->timestamps();
        });

        if (Schema::hasTable('seo_restore_items')) {
            DB::table('seo_restore_items')
                ->whereIn('result', ['restored', 'partly', 'kept'])
                ->whereNotNull('seo_title')
                ->orderBy('id')
                ->get()
                ->each(fn ($i) => DB::table('seo_examples')->insert([
                    'product_id' => $i->product_id,
                    'name' => $i->name,
                    'seo_title' => $i->seo_title,
                    'seo_description' => $i->seo_description,
                    'focus_keyword' => $i->focus_keyword,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]));

            Schema::drop('seo_restore_items');
        }

        DB::table('settings')->whereIn('key', ['seo_restore.url', 'seo_restore.key', 'seo_restore.secret'])->delete();
    }

    public function down(): void
    {
        Schema::dropIfExists('seo_examples');
    }
};
