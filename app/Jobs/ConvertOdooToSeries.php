<?php

namespace App\Jobs;

use App\Models\JobRun;
use App\Odoo\OdooClient;
use App\Odoo\OdooSeries;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** "Tot serie maken": a single Odoo product becomes a series, keeping the product (and its quotes). */
class ConvertOdooToSeries implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public int $odooTemplateId, public string $name, public string $value, public bool $trial = true) {}

    public function handle(): void
    {
        JobRun::track($this->trial ? 'odoo.series.trial' : 'odoo.series', $this->trial ? 'Proefrun tot serie maken' : 'Tot serie maken in Odoo',
            fn (JobRun $run) => (new OdooSeries(OdooClient::make()))->convert($this->odooTemplateId, $this->name, $this->value, $this->trial));

        if (! $this->trial) {
            FetchOdooProducts::dispatch();
        }
    }
}
