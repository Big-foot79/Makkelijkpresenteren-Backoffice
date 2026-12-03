<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 5a. Mail the backoffice reads from a Microsoft 365 shared mailbox (bids, quotes, range lists).
 * Read-only: the mailbox itself is never changed. Attachments are stored privately.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inbound_mails', function (Blueprint $table) {
            $table->id();
            $table->string('graph_id', 255);
            $table->string('internet_message_id', 500)->unique();
            $table->string('from_address')->nullable()->index();
            $table->string('from_name')->nullable();
            $table->string('subject', 500)->nullable();
            $table->timestamp('received_at')->index();
            $table->longText('body_text')->nullable();
            $table->json('attachments')->nullable();   // [{name, content_type, size, path}]
            $table->string('kind', 30)->nullable()->index();      // bid_quote, range_list, other
            $table->string('status', 20)->default('new')->index(); // new, processed, ignored
            $table->text('note')->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inbound_mails');
    }
};
