<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 5d. A bid request to the manufacturer for a webshop order. Prepared by the backoffice, sent
 * from the shared mailbox only after someone approves it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('brand_terms', function (Blueprint $table) {
            $table->string('bid_email')->nullable()->after('bid_source');                 // contact for bid requests
            $table->string('bid_cc')->nullable()->after('bid_email');
            $table->unsignedInteger('bid_min_quantity')->nullable()->after('bid_cc');     // null = every order
            $table->json('bid_suppliers')->nullable()->after('bid_min_quantity');         // supplier ids in order of preference
        });

        Schema::create('bid_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('woo_order_id')->nullable()->constrained()->nullOnDelete();
            $table->string('order_number')->nullable()->index();
            $table->string('brand', 100);
            $table->string('end_customer')->nullable();
            $table->foreignId('supplier_id')->nullable()->constrained()->nullOnDelete();   // preferred distributor
            $table->text('supplier_reason')->nullable();
            $table->json('lines');                    // [{product_id, name, mpn, ean, quantity}]
            $table->string('mail_to')->nullable();
            $table->string('mail_cc')->nullable();
            $table->string('subject')->nullable();
            $table->text('body')->nullable();
            $table->string('status', 20)->default('draft')->index();   // draft, sent, received, cancelled
            $table->timestamp('sent_at')->nullable();
            $table->foreignId('sent_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('bid_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
            $table->unique(['woo_order_id', 'brand']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bid_requests');
        Schema::table('brand_terms', fn (Blueprint $table) => $table->dropColumn(['bid_email', 'bid_cc', 'bid_min_quantity', 'bid_suppliers']));
    }
};
