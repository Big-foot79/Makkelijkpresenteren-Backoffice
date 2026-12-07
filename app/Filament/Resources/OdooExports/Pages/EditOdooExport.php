<?php

namespace App\Filament\Resources\OdooExports\Pages;

use App\Filament\Resources\OdooExports\OdooExportResource;
use App\Models\OdooExport;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditOdooExport extends EditRecord
{
    protected static string $resource = OdooExportResource::class;

    protected function getHeaderActions(): array
    {
        return [DeleteAction::make()->label('Voorstel weggooien')];
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        if (filled($data['odoo_variant_id'] ?? null)) {
            // An existing product: only its prices (and barcode).
            $data['confirmed_new'] = false;
            $data['odoo_template_id'] = null;
        }

        if (filled($data['odoo_template_id'] ?? null)) {
            $data['series'] = null;
            $data['extra'] = null;
            $data['odoo_category_id'] = null;
        }

        return $data;
    }

    protected function afterSave(): void
    {
        /** @var OdooExport $export */
        $export = $this->record;
        $export->update(['status' => $export->missing() === [] ? 'ready' : 'draft', 'message' => null]);
    }

    protected function getRedirectUrl(): string
    {
        return OdooExportResource::getUrl('index');
    }
}
