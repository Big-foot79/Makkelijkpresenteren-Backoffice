<?php

namespace App\Filament\Resources\OdooTemplates\Pages;

use App\Filament\Resources\OdooTemplates\OdooTemplateResource;
use App\Models\OdooTemplate;
use Filament\Actions\Action;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;

class ViewOdooTemplate extends ViewRecord
{
    protected static string $resource = OdooTemplateResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('open_odoo')
                ->label('Openen in Odoo')
                ->icon(Heroicon::OutlinedArrowTopRightOnSquare)
                ->url(fn (OdooTemplate $record) => OdooTemplate::odooUrl($record->odoo_id), shouldOpenInNewTab: true),
        ];
    }
}
