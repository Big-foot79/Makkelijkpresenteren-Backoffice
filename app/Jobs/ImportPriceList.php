<?php

namespace App\Jobs;

use App\Enums\TaskKind;
use App\Enums\TaskStatus;
use App\Models\JobRun;
use App\Models\PriceList;
use App\Models\Task;
use App\Pricing\PriceListImporter;
use App\Shop\Lifecycle;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class ImportPriceList implements ShouldQueue
{
    use Queueable;

    public int $timeout = 900;

    public int $tries = 1;

    public function __construct(public int $priceListId) {}

    public function handle(PriceListImporter $importer): void
    {
        $list = PriceList::findOrFail($this->priceListId);

        try {
            JobRun::track(
                type: 'pricelist.import',
                label: 'Prijslijst inlezen: '.$list->name,
                work: fn (JobRun $run) => $importer->import($list, $run),
                subject: $list,
                input: ['price_list_id' => $list->id],
            );
        } catch (Throwable $e) {
            $list->update(['status' => 'failed']);

            throw $e;
        }

        // A range list from the mailbox: one task with what it means for the shop; the buttons are on the list.
        if ($list->inbound_mail_id && $list->is_range) {
            $diff = app(Lifecycle::class)->compareRange($list->fresh());

            Task::create([
                'kind' => TaskKind::Approval,
                'status' => TaskStatus::Open,
                'title' => "Nieuwe assortimentslijst {$list->brand}: {$diff['missing']->count()} niet meer op de lijst, {$diff['eol']->count()} EOL, {$diff['new']->count()} nieuw",
                'description' => "{$list->name} kwam binnen per mail en is ingelezen; de prijzen tellen mee in de verwachte inkoop en vervangen de vorige lijst van {$list->brand}.\n"
                    .'Op de prijslijst staan de knoppen "Niet meer op de lijst", "EOL volgens de fabrikant" en "Nieuw op de lijst".',
                'subject_type' => $list->getMorphClass(),
                'subject_id' => $list->id,
            ]);
        }
    }
}
