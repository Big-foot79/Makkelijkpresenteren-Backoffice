<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Audiobizz: XML price list behind a link with a key, read monthly. Inactive until the link is filled in. */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('suppliers')->insertOrIgnore([
            'code' => 'audiobizz',
            'name' => 'Audiobizz',
            'is_active' => false,
            'protocol' => 'http',
            'settings' => json_encode(['cron_full' => '0 4 1 * *']),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('suppliers')->where('code', 'audiobizz')->delete();
    }
};
