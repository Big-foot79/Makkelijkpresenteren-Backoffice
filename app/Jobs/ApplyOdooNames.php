<?php

namespace App\Jobs;

use App\Models\JobRun;
use App\Models\OdooTemplate;
use App\Odoo\OdooClient;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * The Odoo report's name proposals into Odoo ("Merk - Type - extra -"). Renaming is safe for quotes:
 * they point at the product, not at its name. Trial = only list what would change.
 */
class ApplyOdooNames implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    /** @param list<int> $templateIds local ids */
    public function __construct(public array $templateIds, public bool $trial = true) {}

    public function handle(): void
    {
        JobRun::track($this->trial ? 'odoo.names.trial' : 'odoo.names', $this->trial ? 'Proefrun namen in Odoo' : 'Namen in Odoo aanpassen', function (JobRun $run) {
            $client = $this->trial ? null : OdooClient::make();
            $done = 0;

            foreach (OdooTemplate::query()->whereIn('id', $this->templateIds)->whereNotNull('proposed_name')->get() as $t) {
                $run->info(($this->trial ? 'Zou hernoemen: ' : 'Hernoemd: ')."\"{$t->name}\" → \"{$t->proposed_name}\"");

                if (! $this->trial) {
                    // Names are stored per language: the Dutch one (what the team sees) and the English one.
                    $client->write('product.template', [$t->odoo_id], ['name' => $t->proposed_name]);
                    $client->write('product.template', [$t->odoo_id], ['name' => $t->proposed_name], ['lang' => 'en_US']);
                    $t->update(['name' => $t->proposed_name, 'proposed_name' => null]);
                }
                $done++;
            }

            return ($this->trial ? 'Proefrun: ' : '')."{$done} namen".($this->trial ? ' zouden worden aangepast' : ' aangepast in Odoo');
        });
    }
}
