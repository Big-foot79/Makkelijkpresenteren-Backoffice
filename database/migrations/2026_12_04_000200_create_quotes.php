<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 5g. Quotes made in the backoffice; the extra discount goes to the shop as one coupon for this
 * customer and these products. The customer accepts on a quote page in the shop (bridge plugin 1.5.0).
 * Contact name and e-mail are stored for quotes only (decision of 4 December 2026).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('quotes', function (Blueprint $table) {
            $table->id();
            $table->string('number', 30)->unique();          // OFF-2026-0001
            $table->string('token', 64)->unique();           // secret part of the link
            $table->string('company')->nullable();
            $table->string('contact_name')->nullable();
            $table->string('contact_email');
            $table->date('valid_until');
            $table->text('message')->nullable();             // shown on the page and in the mail
            $table->string('status', 20)->default('draft')->index();   // draft, sent, ordered, expired, cancelled
            $table->unsignedBigInteger('woo_coupon_id')->nullable();
            $table->string('coupon_code', 50)->nullable()->index();
            $table->timestamp('published_at')->nullable();   // last time the shop got this version
            $table->timestamp('sent_at')->nullable();
            $table->string('woo_order_number')->nullable();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('quote_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('quote_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('quantity')->default(1);
            $table->decimal('quote_price', 12, 2);             // per piece, excl. VAT, same basis as the shop price
            $table->unsignedInteger('sort')->default(0);
            $table->timestamps();
        });

        DB::table('settings')->insert(['key' => 'quote.min_margin', 'value' => '10', 'is_secret' => false, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function down(): void
    {
        DB::table('settings')->where('key', 'quote.min_margin')->delete();
        Schema::dropIfExists('quote_lines');
        Schema::dropIfExists('quotes');
    }
};
