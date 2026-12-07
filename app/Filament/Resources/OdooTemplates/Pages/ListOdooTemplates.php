<?php

namespace App\Filament\Resources\OdooTemplates\Pages;

use App\Filament\Resources\OdooTemplates\OdooTemplateResource;
use App\Jobs\FetchOdooProducts;
use App\Models\OdooTemplate;
use App\Odoo\OdooClient;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use Throwable;

class ListOdooTemplates extends ListRecords
{
    protected static string $resource = OdooTemplateResource::class;

    protected ?string $subheading = 'Wat de backoffice uit Odoo leest (Pro-Vision, elke nacht om 03:45). Er wordt niets naar Odoo geschreven.';

    public function getTabs(): array
    {
        return [
            'cleanup' => Tab::make('Op te ruimen')
                ->badge(fn () => OdooTemplate::query()->whereNotNull('findings_since')->count() ?: null)
                ->badgeColor('warning')
                ->modifyQueryUsing(fn (Builder $query) => $query->whereNotNull('findings_since')),
            'barcode' => Tab::make('Barcode voorstel')
                ->badge(fn () => OdooTemplate::query()->whereHas('variants', fn (Builder $q) => $q->whereNotNull('proposed_barcode'))->count() ?: null)
                ->badgeColor('info')
                ->modifyQueryUsing(fn (Builder $query) => $query->whereHas('variants', fn (Builder $q) => $q->whereNotNull('proposed_barcode'))),
            'cost' => Tab::make('Kostprijs wijkt af')
                ->badge(fn () => OdooTemplate::query()->whereHas('variants', fn (Builder $q) => $q->where('cost_differs', true))->count() ?: null)
                ->modifyQueryUsing(fn (Builder $query) => $query->whereHas('variants', fn (Builder $q) => $q->where('cost_differs', true))),
            'changed' => Tab::make('Met de hand gewijzigd')
                ->badge(fn () => OdooTemplate::query()->whereHas('variants', fn (Builder $q) => $q->whereNotNull('changed_by_hand'))->count() ?: null)
                ->badgeColor('danger')
                ->modifyQueryUsing(fn (Builder $query) => $query->whereHas('variants', fn (Builder $q) => $q->whereNotNull('changed_by_hand'))),
            'naming' => Tab::make('Schrijfwijze')
                ->modifyQueryUsing(fn (Builder $query) => $query->whereJsonContains('findings', 'naming')),
            'series_price' => Tab::make('Serieprijs')
                ->modifyQueryUsing(fn (Builder $query) => $query->whereJsonContains('findings', 'series_price')),
            'no_barcode' => Tab::make('Zonder barcode')
                ->modifyQueryUsing(fn (Builder $query) => $query->whereJsonContains('findings', 'no_barcode')),
            'linked' => Tab::make('In backoffice')
                ->modifyQueryUsing(fn (Builder $query) => $query->whereHas('variants', fn (Builder $q) => $q->whereNotNull('product_id'))),
            'all' => Tab::make('Alle'),
        ];
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('test')
                ->label('Verbinding testen')
                ->icon(Heroicon::OutlinedSignal)
                ->color('gray')
                ->action(function () {
                    try {
                        $count = OdooClient::make()->check();
                        Notification::make()->title('Verbinding met Odoo gelukt')->body("{$count} verkoopbare producten zichtbaar voor deze sleutel.")->success()->send();
                    } catch (Throwable $e) {
                        Notification::make()->title('Verbinding mislukt')->body($e->getMessage())->danger()->persistent()->send();
                    }
                }),
            Action::make('fetch')
                ->label('Nu ophalen')
                ->icon(Heroicon::OutlinedArrowDownTray)
                ->disabled(fn () => ! OdooClient::configured())
                ->requiresConfirmation()
                ->modalDescription('Leest de producten uit Odoo, koppelt ze op barcode en vernieuwt het rapport. Er wordt niets in Odoo veranderd.')
                ->action(function () {
                    FetchOdooProducts::dispatch();
                    Notification::make()->title('Ophalen gestart')->body('Zie Werk → Runs.')->success()->send();
                }),
        ];
    }
}
