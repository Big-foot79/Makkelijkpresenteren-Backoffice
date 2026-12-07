<?php

namespace App\Jobs;

use App\Models\JobRun;
use App\Models\OdooVariant;
use App\Odoo\OdooClient;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** The proposed EANs onto Odoo variants without barcode. Trial = only list them. */
class SetOdooBarcodes implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    /** @param list<int> $odooTemplateIds */
    public function __construct(public array $odooTemplateIds, public bool $trial = true) {}

    public function handle(): void
    {
        JobRun::track($this->trial ? 'odoo.barcodes.trial' : 'odoo.barcodes', $this->trial ? 'Proefrun barcodes in Odoo' : 'Barcodes zetten in Odoo', function (JobRun $run) {
            $client = OdooClient::make();
            $done = $skipped = 0;

            foreach (OdooVariant::query()->whereIn('odoo_template_id', $this->odooTemplateIds)->whereNull('barcode')->whereNotNull('proposed_barcode')->get() as $v) {
                // Right before writing: the EAN must not be on any product in Odoo yet (barcodes are unique there).
                $taken = $client->searchRead('product.product', [['barcode', '=', $v->proposed_barcode]], ['id'], 1)[0] ?? null;
                $current = $client->searchRead('product.product', [['id', '=', $v->odoo_id]], ['id', 'barcode'], 1)[0] ?? null;

                if ($taken || ! $current || (is_string($current['barcode'] ?? null) && $current['barcode'] !== '')) {
                    $run->warning("{$v->name}: overgeslagen (".($taken ? "EAN {$v->proposed_barcode} staat al op een ander product (id {$taken['id']})" : 'heeft intussen een barcode of bestaat niet meer').')');
                    $skipped++;

                    continue;
                }

                $run->info(($this->trial ? 'Zou zetten: ' : 'Gezet: ')."{$v->name} → {$v->proposed_barcode} ({$v->proposed_barcode_from})");

                if (! $this->trial) {
                    $client->write('product.product', [$v->odoo_id], ['barcode' => $v->proposed_barcode]);
                    $v->update(['barcode' => $v->proposed_barcode, 'proposed_barcode' => null, 'proposed_barcode_from' => null]);
                }
                $done++;
            }

            return ($this->trial ? 'Proefrun: ' : '')."{$done} barcodes".($this->trial ? ' zouden worden gezet' : ' gezet').($skipped ? ", {$skipped} overgeslagen" : '');
        });

        if (! $this->trial) {
            FetchOdooProducts::dispatch();
        }
    }
}
