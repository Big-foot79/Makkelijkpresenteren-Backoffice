<?php

namespace App\Jobs;

use App\Models\JobRun;
use App\Shop\Lifecycle;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Daily: which shop products are no longer available anywhere. Proposals only; nothing changes in the shop. */
class CheckLifecycle implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $timeout = 900;

    public int $tries = 1;

    public function handle(): void
    {
        JobRun::track('lifecycle.check', 'Controle levenscyclus', fn (JobRun $run) => (new Lifecycle)->check($run));
    }
}
