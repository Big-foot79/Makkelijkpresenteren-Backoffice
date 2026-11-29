<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Results of the content check (Webshop -> Inhoudscontrole). A finding someone ignored stays ignored. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('content_findings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->string('type', 30);          // other_brand, foreign_link, leftover, seo_missing, seo_length, focus_missing, duplicate
            $table->string('severity', 10);      // high, medium, low
            $table->string('field', 30)->nullable();
            $table->string('detail', 500);
            $table->string('fingerprint', 64);   // same product + type + detail = same finding across runs
            $table->timestamp('ignored_at')->nullable();
            $table->foreignId('ignored_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['product_id', 'fingerprint']);
            $table->index(['type', 'severity']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('content_findings');
    }
};
