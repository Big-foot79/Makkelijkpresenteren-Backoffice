<?php

namespace App\Jobs;

use App\Models\JobRun;
use App\Models\OdooExport;
use App\Odoo\OdooWriter;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Phase 7e: checked proposals to Odoo, or a trial run that only says what would happen. */
class WriteToOdoo implements ShouldQueue
{
    use Queueable;

    public int $timeout = 900;

    public int $tries = 1;

    /** @param list<int> $exportIds */
    public function __construct(public array $exportIds, public bool $trial = true) {}

    public function handle(): void
    {
        $exports = OdooExport::query()->whereIn('id', $this->exportIds)->where('status', 'ready')->get();

        JobRun::track($this->trial ? 'odoo.write.trial' : 'odoo.write', $this->trial ? 'Proefrun naar Odoo' : 'Naar Odoo schrijven',
            fn (JobRun $run) => OdooWriter::run($run, $exports, $this->trial));

        // Refresh the local copy so the new products show up in the Odoo report right away.
        if (! $this->trial && $exports->contains(fn (OdooExport $e) => $e->fresh()->status === 'done')) {
            FetchOdooProducts::dispatch();
        }
    }
}
