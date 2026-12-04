<?php

namespace App\Jobs;

use App\Models\JobRun;
use App\Pricing\MarginCheck;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Nightly and after a price list was read in: shop products below the minimum margin. Nothing changes in the shop. */
class CheckMargins implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $timeout = 900;

    public int $tries = 1;

    public int $uniqueFor = 600;

    public function handle(MarginCheck $check): void
    {
        JobRun::track('pricing.margin_check', 'Controle minimummarge', fn (JobRun $run) => $check->run($run));
    }
}
