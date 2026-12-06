<?php

namespace App\Filament\Resources\OdooTemplates\Pages;

use App\Filament\Resources\OdooTemplates\OdooTemplateResource;
use App\Jobs\ConvertOdooToSeries;
use App\Models\OdooTemplate;
use App\Models\SupplierItem;
use App\Odoo\OdooClient;
use App\Odoo\OdooSeries;
use App\Support\Brands;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;

class ViewOdooTemplate extends ViewRecord
{
    protected static string $resource = OdooTemplateResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('to_series')
                ->label('Tot serie maken')
                ->icon(Heroicon::OutlinedSquare3Stack3d)
                ->color('gray')
                ->visible(fn (OdooTemplate $record) => $record->variant_count === 1 && auth()->user()?->isAdmin())
                ->modalHeading('Tot serie maken')
                ->modalDescription(fn () => 'Het product blijft bestaan (zelfde product, barcode, kostprijs en offertes) en wordt de eerste uitvoering van de serie. De verkoopprijs verhuist naar die uitvoering. Daarna voeg je andere maten toe met "Naar Odoo" → bestaande serie.'
                    .(OdooClient::canWrite() ? '' : ' Schrijven naar Odoo staat uit: dit wordt een proefrun.'))
                ->fillForm(function (OdooTemplate $record) {
                    $variant = $record->variants()->first();
                    $model = ($variant?->barcode ? SupplierItem::query()->where('ean', $variant->barcode)->whereNotNull('mpn')->value('mpn') : null)
                        ?? (preg_match('/\b([A-Z]{1,4}\d{3,}[A-Z0-9\-]*)\b/', $record->name, $m) ? $m[1] : null);
                    $brand = Brands::canonical(strtok($record->name, ' -')) ?? strtok($record->name, ' ');
                    $series = OdooSeries::seriesFromModel($model);

                    return ['value' => $model, 'name' => $series ? "{$brand} - {$series} -" : null];
                })
                ->schema([
                    TextInput::make('name')->label('Naam van de serie')->required()->maxLength(255)
                        ->helperText('Schrijfwijze "Merk - Serie - extra -", bijv. "iiyama - TE15A-B2AG Series -".'),
                    TextInput::make('value')->label('Uitvoering van dit product')->required()->maxLength(100)
                        ->helperText('Het type van dit product, bijv. TE8615A-B2AG.'),
                ])
                ->action(function (OdooTemplate $record, array $data) {
                    ConvertOdooToSeries::dispatch($record->odoo_id, trim($data['name']), trim($data['value']), ! OdooClient::canWrite());
                    Notification::make()->title(OdooClient::canWrite() ? 'Wordt omgezet' : 'Proefrun gestart')->body('Zie Werk → Runs.')->success()->send();
                }),
            Action::make('zero_base')
                ->label('Serieprijs naar 0')
                ->icon(Heroicon::OutlinedCurrencyEuro)
                ->color('gray')
                ->visible(fn (OdooTemplate $record) => in_array('series_price', $record->findings ?? [], true) && auth()->user()?->isAdmin())
                ->requiresConfirmation()
                ->modalDescription(fn (OdooTemplate $record) => 'Nu is de serieprijs € '.number_format((float) $record->list_price, 2, ',', '.').' en staat bij elke variant het verschil. Daarna is de serieprijs € 0 en staat bij elke variant de volle prijs, zoals bij de Sony BZ35L. Elke variant houdt precies dezelfde prijs; de backoffice controleert dat.'
                    .(OdooClient::canWrite() ? '' : ' Schrijven naar Odoo staat uit: dit wordt een proefrun.'))
                ->action(function (OdooTemplate $record) {
                    ConvertOdooToSeries::dispatch($record->odoo_id, '', '', ! OdooClient::canWrite(), 'zero_base');
                    Notification::make()->title(OdooClient::canWrite() ? 'Wordt omgezet' : 'Proefrun gestart')->body('Zie Werk → Runs.')->success()->send();
                }),
            Action::make('open_odoo')
                ->label('Openen in Odoo')
                ->icon(Heroicon::OutlinedArrowTopRightOnSquare)
                ->url(fn (OdooTemplate $record) => OdooTemplate::odooUrl($record->odoo_id), shouldOpenInNewTab: true),
        ];
    }
}
