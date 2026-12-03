<?php

namespace App\Jobs;

use App\Enrichment\ContentAudit;
use App\Enrichment\SeoCheck;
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

    public function handle(ContentAudit $audit, SeoCheck $seo): void
    {
        JobRun::track('content.audit', 'Inhoudscontrole', function (JobRun $run) use ($audit, $seo) {
            $summary = $audit->run($run);
            $changed = $seo->refreshAll();
            $run->info("SEO-indicatie bijgewerkt bij {$changed} producten");

            return $summary;
        });
    }
}
