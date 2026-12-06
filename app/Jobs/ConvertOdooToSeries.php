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

    /** mode: series (single product to series) or zero_base (series price to 0, full price per variant) */
    public function __construct(public int $odooTemplateId, public string $name, public string $value, public bool $trial = true, public string $mode = 'series') {}

    public function handle(): void
    {
        $series = new OdooSeries(OdooClient::make());

        $this->mode === 'zero_base'
            ? JobRun::track($this->trial ? 'odoo.series_price.trial' : 'odoo.series_price', $this->trial ? 'Proefrun serieprijs naar 0' : 'Serieprijs naar 0 in Odoo',
                fn () => $series->zeroBasePrice($this->odooTemplateId, $this->trial))
            : JobRun::track($this->trial ? 'odoo.series.trial' : 'odoo.series', $this->trial ? 'Proefrun tot serie maken' : 'Tot serie maken in Odoo',
                fn () => $series->convert($this->odooTemplateId, $this->name, $this->value, $this->trial));

        if (! $this->trial) {
            FetchOdooProducts::dispatch();
        }
    }
}
