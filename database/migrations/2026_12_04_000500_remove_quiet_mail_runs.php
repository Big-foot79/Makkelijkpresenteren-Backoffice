<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** R1: the mailbox runs that found nothing are no longer kept; remove the ones from before (only those). */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('job_runs')->where('type', 'mail.fetch')->where('status', 'succeeded')->where('summary', '0 nieuwe berichten')->delete();
    }

    public function down(): void {}
};
