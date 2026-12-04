<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 5f. Manufacturer lists (LG: several sheets, a header over two rows, product groups, an EOL note) and
 * lists that arrive by mail.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('price_lists', function (Blueprint $table) {
            $table->boolean('all_sheets')->default(false)->after('sheet');   // every sheet with an EAN column
            $table->foreignId('inbound_mail_id')->nullable()->after('uploaded_by_user_id')->constrained()->nullOnDelete();
        });

        Schema::table('price_list_items', function (Blueprint $table) {
            $table->string('category', 150)->nullable()->after('description');
            $table->string('note')->nullable()->after('category');   // e.g. "EOL `26 Jan", "MOQ 5unit"
        });
    }

    public function down(): void
    {
        Schema::table('price_list_items', fn (Blueprint $table) => $table->dropColumn(['category', 'note']));
        Schema::table('price_lists', function (Blueprint $table) {
            $table->dropConstrainedForeignId('inbound_mail_id');
            $table->dropColumn('all_sheets');
        });
    }
};
