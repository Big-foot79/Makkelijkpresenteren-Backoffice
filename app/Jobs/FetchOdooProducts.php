<?php

namespace App\Jobs;

use App\Enums\TaskKind;
use App\Enums\TaskStatus;
use App\Models\JobRun;
use App\Models\Setting;
use App\Models\Task;
use App\Odoo\OdooCatalog;
use App\Odoo\OdooClient;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Carbon;

/** Phase 7: read the Odoo products, link them on barcode and refresh the Odoo report. Only reads Odoo. */
class FetchOdooProducts implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $timeout = 900;

    public int $tries = 1;

    public int $uniqueFor = 900;

    public function handle(OdooCatalog $catalog): void
    {
        if (! OdooClient::configured()) {
            return;
        }

        self::keyReminder();

        JobRun::track('odoo.fetch', 'Odoo-producten ophalen', fn (JobRun $run) => $catalog->fetch($run));
    }

    /** Odoo API keys last at most 3 months: a task two weeks before the key expires. */
    public static function keyReminder(): void
    {
        $expires = Setting::read('odoo.key_expires_at');
        $task = Task::query()->active()->where('kind', TaskKind::Other)->where('data->type', 'odoo_key')->first();

        if (! $expires || Carbon::parse($expires)->isAfter(today()->addDays(14))) {
            $task?->resolve(TaskStatus::Done, 'Nieuwe Odoo-sleutel ingesteld');

            return;
        }

        ($task ?? new Task(['kind' => TaskKind::Other, 'status' => TaskStatus::Open]))->fill([
            'title' => 'Odoo-API-sleutel verloopt op '.Carbon::parse($expires)->format('d-m-Y'),
            'description' => 'Maak in Odoo een nieuwe API-sleutel (Mijn profiel → Accountbeveiliging) en vul die met de nieuwe einddatum in onder Systeem → Instellingen → Odoo. Trek daarna de oude in.',
            'data' => ['type' => 'odoo_key', 'expires_at' => $expires],
        ])->save();
    }
}
