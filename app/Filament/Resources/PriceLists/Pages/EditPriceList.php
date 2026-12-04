<?php

namespace App\Filament\Resources\PriceLists\Pages;

use App\Enrichment\AiClient;
use App\Filament\Resources\PriceLists\PriceListResource;
use App\Jobs\EnrichProduct;
use App\Jobs\ImportPriceList;
use App\Jobs\WriteProductTexts;
use App\Models\PriceList;
use App\Models\PriceListItem;
use App\Models\Product;
use App\Shop\Lifecycle;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Forms\Components\CheckboxList;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\HtmlString;

class EditPriceList extends EditRecord
{
    protected static string $resource = PriceListResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('import')
                ->label(fn (PriceList $record) => $record->status === 'imported' ? 'Opnieuw inlezen' : 'Inlezen')
                ->icon(Heroicon::OutlinedArrowDownTray)
                ->action(function () {
                    $this->save(shouldRedirect: false, shouldSendSavedNotification: false);
                    ImportPriceList::dispatch($this->record->id);

                    Notification::make()->title('Inlezen gestart')->body('Volg de voortgang onder Werk → Runs; ververs daarna deze pagina.')->success()->send();
                }),
            Action::make('range_missing')
                ->label(fn (PriceList $record) => 'Niet meer op de lijst ('.app(Lifecycle::class)->compareRange($record)['missing']->count().')')
                ->icon(Heroicon::OutlinedArchiveBoxArrowDown)
                ->color('warning')
                ->visible(fn (PriceList $record) => $record->is_range && $record->status === 'imported')
                ->modalHeading('Producten in de shop die niet meer op deze lijst staan')
                ->modalContent(fn (PriceList $record) => new HtmlString('<ul class="list-disc pl-5 text-sm">'
                    .app(Lifecycle::class)->compareRange($record)['missing']->take(200)->map(fn ($p) => '<li>'.e($p->name).' <span class="text-gray-500">'.e($p->sku).'</span></li>')->implode('')
                    .'</ul>'))
                ->modalSubmitActionLabel('Voorstellen om uit te faseren')
                ->action(function (PriceList $record) {
                    $count = app(Lifecycle::class)->proposeFromRange($record);
                    Notification::make()->title("{$count} producten voorgesteld om uit te faseren")->body('Zie Webshop → Producten, tabblad "Uitfaseren?".')->success()->send();
                }),
            Action::make('range_eol')
                ->label(fn (PriceList $record) => 'EOL volgens de fabrikant ('.app(Lifecycle::class)->compareRange($record)['eol']->count().')')
                ->icon(Heroicon::OutlinedClock)
                ->color('warning')
                ->visible(fn (PriceList $record) => $record->status === 'imported' && app(Lifecycle::class)->compareRange($record)['eol']->isNotEmpty())
                ->modalHeading('In de shop, en op deze lijst als EOL gemarkeerd')
                ->modalContent(fn (PriceList $record) => new HtmlString('<ul class="list-disc pl-5 text-sm">'
                    .(fn ($diff) => $diff['eol']->map(fn ($p) => '<li>'.e($p->name).' <span class="text-gray-500">'.e($diff['eol_notes'][$p->id] ?? '').'</span></li>')->implode(''))(app(Lifecycle::class)->compareRange($record))
                    .'</ul><p class="text-sm text-gray-500 mt-2">Uitgefaseerd blijft een product bestelbaar zolang een leverancier voorraad heeft.</p>'))
                ->modalSubmitActionLabel('Voorstellen om uit te faseren')
                ->action(function (PriceList $record) {
                    $count = app(Lifecycle::class)->proposeEolFromRange($record);
                    Notification::make()->title("{$count} producten voorgesteld om uit te faseren")->body('Zie Webshop → Producten, tabblad "Uitfaseren?".')->success()->send();
                }),
            Action::make('range_new')
                ->label(fn (PriceList $record) => 'Nieuw op de lijst ('.app(Lifecycle::class)->compareRange($record)['new']->count().')')
                ->icon(Heroicon::OutlinedPlusCircle)
                ->visible(fn (PriceList $record) => $record->status === 'imported' && ($record->is_range || $record->inbound_mail_id))
                ->modalHeading('Nieuw op de lijst, nog niet in de backoffice')
                ->modalDescription('Aangevinkte producten worden concepten, gevuld vanuit Icecat (en AI-teksten als die zijn ingesteld). Prijs aanvullen en publiceren doe je daarna zelf.')
                ->schema(fn (PriceList $record) => [
                    CheckboxList::make('items')
                        ->hiddenLabel()
                        ->options(app(Lifecycle::class)->compareRange($record)['new']->take(300)
                            ->mapWithKeys(fn ($i) => [$i->id => trim(($i->brand ? $i->brand.' ' : '').($i->description ?: $i->mpn)).' — '.$i->ean])->all())
                        ->bulkToggleable()
                        ->columns(1),
                ])
                ->action(function (PriceList $record, array $data) {
                    $created = 0;

                    foreach (PriceListItem::query()->whereIn('id', $data['items'] ?? [])->get() as $item) {
                        if (Product::query()->where('ean', $item->ean)->exists()) {
                            continue;
                        }

                        $product = Product::create([
                            'ean' => $item->ean,
                            'name' => $item->description ?: trim(($item->brand ?? $record->brand).' '.$item->mpn),
                            'brand' => $item->brand ?? $record->brand,
                            'sku' => $item->mpn,
                            'status' => 'draft',
                            'content_status' => 'concept',
                        ]);

                        Bus::chain(array_filter([
                            new EnrichProduct($product->id),
                            AiClient::configured() ? new WriteProductTexts($product->id) : null,
                        ]))->dispatch();
                        $created++;
                    }

                    Notification::make()->title("{$created} concepten aangemaakt")->body('Zie Webshop → Producten, filter Inhoud: Concept.')->success()->send();
                }),
            DeleteAction::make(),
        ];
    }
}
