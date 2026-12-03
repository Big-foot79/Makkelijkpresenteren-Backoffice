<?php

namespace App\Jobs;

use App\Models\JobRun;
use App\Shop\SeoRestore;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Reads the old site and restores the Yoast fields into empty fields, as concepts. */
class RestoreSeo implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $timeout = 1800;

    public int $tries = 1;

    public function handle(SeoRestore $restore): void
    {
        JobRun::track('seo.restore', 'SEO herstellen uit de oude site', fn (JobRun $run) => $restore->run($run));
    }
}
