<?php

namespace App\Filament\Resources\OdooExports\Pages;

use App\Filament\Resources\OdooExports\OdooExportResource;
use App\Odoo\OdooClient;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ListOdooExports extends ListRecords
{
    protected static string $resource = OdooExportResource::class;

    public function getSubheading(): ?string
    {
        return 'Kies producten met "Naar Odoo" bij Producten of Leveranciersartikelen. Controleer het voorstel en schrijf het daarna naar Odoo. '
            .(OdooClient::canWrite() ? 'Schrijven staat aan.' : 'Schrijven staat uit: alleen proefruns.');
    }

    public function getTabs(): array
    {
        return [
            'open' => Tab::make('Open')->modifyQueryUsing(fn (Builder $query) => $query->whereIn('status', ['draft', 'ready', 'failed'])),
            'done' => Tab::make('In Odoo')->modifyQueryUsing(fn (Builder $query) => $query->where('status', 'done')),
            'all' => Tab::make('Alle'),
        ];
    }
}
