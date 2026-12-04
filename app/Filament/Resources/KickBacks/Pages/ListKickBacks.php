<?php

namespace App\Filament\Resources\KickBacks\Pages;

use App\Filament\Resources\KickBacks\KickBackResource;
use App\Models\BidLine;
use Filament\Resources\Pages\ListRecords;

class ListKickBacks extends ListRecords
{
    protected static string $resource = KickBackResource::class;

    public function getSubheading(): ?string
    {
        $open = BidLine::query()->where('quantity_ordered', '>', 0)->whereNull('claimed_at')->with('bid.supplier:id,name')->get();
        $perSupplier = $open->groupBy(fn (BidLine $l) => $l->bid->supplier?->name ?? 'onbekend')
            ->map(fn ($lines, $name) => $name.' € '.number_format($lines->sum(fn (BidLine $l) => $l->kickBackTotal() ?? 0), 2, ',', '.'))
            ->implode(' · ');
        $unknown = $open->whereNull('distributor_price')->count();

        return 'Nog te claimen: '.($perSupplier ?: 'niets').'.'
            .($unknown ? " Bij {$unknown} regel(s) ontbreekt de distributieprijs; vul die in bij de bid." : '')
            .' Filter op leverancier en maand, selecteer alles, download de Excel en markeer de regels daarna als geclaimd.';
    }
}
