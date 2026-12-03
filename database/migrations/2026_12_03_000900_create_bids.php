<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 5. A project bid: a special purchase price from the manufacturer (iiyama) for one end customer,
 * confirmed by a distributor (ALSO or TD Synnex). Entered by hand or read from the mailbox (5b).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bids', function (Blueprint $table) {
            $table->id();
            $table->string('number', 100)->nullable()->index();          // QT-number of the distributor
            $table->string('brand', 100)->nullable();
            $table->foreignId('supplier_id')->nullable()->constrained()->nullOnDelete();
            $table->string('end_customer')->nullable()->index();
            $table->date('valid_until')->nullable()->index();
            $table->boolean('single_delivery')->default(true);           // one delivery, no partial deliveries
            $table->text('conditions')->nullable();
            $table->string('status', 20)->default('active')->index();   // active, ordered, expired, cancelled
            $table->foreignId('inbound_mail_id')->nullable()->constrained()->nullOnDelete();
            $table->string('woo_order_number')->nullable();
            $table->text('note')->nullable();
            $table->timestamps();
            $table->unique(['supplier_id', 'number']);
        });

        Schema::create('bid_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bid_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->nullable()->constrained()->nullOnDelete();
            $table->string('ean', 14)->nullable()->index();
            $table->string('mpn', 100)->nullable();
            $table->string('description')->nullable();
            $table->unsignedInteger('min_quantity')->default(1);
            $table->decimal('unit_price', 12, 2);                        // excl. VAT
            $table->decimal('distributor_price', 12, 2)->nullable();     // normal price at that supplier when the bid came in (kick-back)
            $table->unsignedInteger('quantity_ordered')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bid_lines');
        Schema::dropIfExists('bids');
    }
};
