<?php

namespace App\Odoo;

use App\Enums\TaskKind;
use App\Enums\TaskStatus;
use App\Models\OdooExport;
use App\Models\OdooVariant;
use App\Models\Task;
use App\Pricing\PurchasePrice;

/**
 * After each Odoo fetch: (1) for variants linked to a backoffice product, is Odoo's cost price still the
 * expected purchase? (2) did someone change by hand in Odoo what the backoffice wrote? Neither changes
 * Odoo; (1) shows in the Odoo report, (2) becomes one task.
 */
class OdooPriceCheck
{
    /** A cost price is out of date beyond this share (and at least € 1). */
    public const TOLERANCE = 0.02;

    public function __construct(private readonly PurchasePrice $prices) {}

    public function run(): string
    {
        $this->prices->flush();
        $differs = 0;

        OdooVariant::query()->whereNotNull('product_id')->with('product')->each(function (OdooVariant $v) use (&$differs) {
            $expected = $this->prices->forProduct($v->product)['expected'] ?? null;
            $cost = $v->cost_price !== null ? (float) $v->cost_price : null;
            $isOff = $expected !== null && ($cost === null || $cost == 0.0 || abs($expected - $cost) > max(1.0, $expected * self::TOLERANCE));

            $v->forceFill(['expected_cost' => $expected, 'cost_differs' => $isOff])->saveQuietly();
            $differs += $isOff ? 1 : 0;
        });

        $changed = $this->changedByHand();

        return "kostprijs wijkt af: {$differs}".($changed ? ", met de hand gewijzigd: {$changed}" : '');
    }

    /** Compare what the backoffice last wrote per variant with what Odoo has now. */
    public function changedByHand(): int
    {
        $latest = OdooExport::query()->where('status', 'done')->whereNotNull('odoo_variant_id')
            ->orderBy('written_at')->get()->keyBy('odoo_variant_id');

        $count = 0;

        OdooVariant::query()->whereIn('odoo_id', $latest->keys())->each(function (OdooVariant $v) use ($latest, &$count) {
            $written = $latest->get($v->odoo_id);
            $notes = array_filter([
                self::differs($v->cost_price, $written->cost_price) ? sprintf('kostprijs € %s (backoffice schreef € %s)', $v->cost_price, $written->cost_price) : null,
                self::differs($v->sales_price, $written->sales_price) ? sprintf('verkoopprijs € %s (backoffice schreef € %s)', $v->sales_price, $written->sales_price) : null,
            ]);

            $v->forceFill(['changed_by_hand' => $notes ? implode(', ', $notes) : null])->saveQuietly();
            $count += $notes ? 1 : 0;
        });

        $task = Task::query()->active()->where('kind', TaskKind::SyncConflict)->where('data->type', 'odoo_changed')->first();

        if ($count === 0) {
            $task?->resolve(TaskStatus::Done, 'Geen handmatige wijzigingen meer');
        } else {
            ($task ?? new Task(['kind' => TaskKind::SyncConflict, 'status' => TaskStatus::Open]))->fill([
                'title' => "Odoo: {$count} producten met de hand gewijzigd",
                'description' => 'Kostprijs of verkoopprijs in Odoo wijkt af van wat de backoffice schreef. Zie Odoo → Odoo-rapport, tabblad "Met de hand gewijzigd". '
                    .'Klopt Odoo, dan hoef je niets te doen; anders kies je daar "Prijzen bijwerken".',
                'data' => ['type' => 'odoo_changed', 'count' => $count],
            ])->save();
        }

        return $count;
    }

    private static function differs(mixed $now, mixed $written): bool
    {
        return $now !== null && $written !== null && abs((float) $now - (float) $written) > 0.009;
    }
}
