<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Decision of 4 December 2026: personal data stays in WooCommerce. Per order the backoffice keeps only the
 * WooCommerce customer number (with an account) and a customer key: an HMAC of the e-mail address with a
 * secret of the backoffice, the same for the same address and not reversible. Enough to recognise repeat
 * customers, also guests.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('woo_orders', function (Blueprint $table) {
            $table->unsignedBigInteger('customer_id')->nullable()->after('company')->index();
            $table->string('customer_key', 64)->nullable()->after('customer_id')->index();
        });
    }

    public function down(): void
    {
        Schema::table('woo_orders', fn (Blueprint $table) => $table->dropColumn(['customer_id', 'customer_key']));
    }
};
