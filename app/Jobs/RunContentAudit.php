<?php

namespace App\Jobs;

use App\Enrichment\ContentAudit;
use App\Models\JobRun;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Checks every product's texts with fixed rules; changes nothing. */
class RunContentAudit implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $timeout = 900;

    public int $tries = 1;

    public function handle(ContentAudit $audit): void
    {
        JobRun::track('content.audit', 'Inhoudscontrole', fn (JobRun $run) => $audit->run($run));
    }
}
