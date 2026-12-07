<?php

namespace App\Filament\Resources\OdooTemplates;

use App\Filament\Resources\OdooExports\OdooExportResource;
use App\Filament\Resources\OdooTemplates\Pages\ListOdooTemplates;
use App\Filament\Resources\OdooTemplates\Pages\ViewOdooTemplate;
use App\Filament\Resources\Products\ProductResource;
use App\Jobs\ApplyOdooNames;
use App\Jobs\SetOdooBarcodes;
use App\Models\OdooTemplate;
use App\Models\OdooVariant;
use App\Models\SupplierItem;
use App\Odoo\OdooClient;
use App\Odoo\OdooProposal;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Actions\ViewAction;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use UnitEnum;

/** Phase 7: the Odoo products as the backoffice reads them, and the Odoo report. Read-only. */
class OdooTemplateResource extends Resource
{
    protected static ?string $model = OdooTemplate::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCube;

    protected static string|UnitEnum|null $navigationGroup = 'Odoo';

    protected static ?int $navigationSort = 10;

    protected static ?string $modelLabel = 'Odoo-product';

    protected static ?string $pluralModelLabel = 'Odoo-producten';

    protected static ?string $navigationLabel = 'Odoo-rapport';

    protected static ?string $slug = 'odoo';

    protected static ?string $recordTitleAttribute = 'name';

    public static function getNavigationBadge(): ?string
    {
        return (string) (OdooTemplate::query()->whereNotNull('findings_since')->count() ?: '') ?: null;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->withCount([
                'variants as linked_count' => fn (Builder $q) => $q->whereNotNull('product_id'),
                'variants as supplier_count' => fn (Builder $q) => $q->whereNotNull('suppliers'),
            ]))
            ->defaultSort('odoo_created_at', 'desc')
            ->columns([
                TextColumn::make('name')->label('Naam in Odoo')->searchable()->wrap()
                    ->description(fn (OdooTemplate $record) => $record->proposed_name ? 'Voorstel: '.$record->proposed_name : null),
                TextColumn::make('category')->label('Categorie')->placeholder('geen')->toggleable()
                    ->color(fn (OdooTemplate $record) => $record->category_id ? null : 'danger'),
                TextColumn::make('findings')->label('Op te ruimen')->badge()
                    ->formatStateUsing(fn (string $state) => OdooTemplate::FINDINGS[$state] ?? $state)
                    ->color(fn (string $state) => in_array($state, ['naming', 'no_barcode', 'series_price'], true) ? 'gray' : 'warning'),
                TextColumn::make('variant_count')->label('Varianten')->alignEnd()
                    ->description(fn (OdooTemplate $record) => collect([
                        $record->linked_count ? "{$record->linked_count} in shop" : null,
                        $record->supplier_count ? "{$record->supplier_count} bij leverancier" : null,
                    ])->filter()->implode(' · ') ?: null),
                TextColumn::make('created_by')->label('Aangemaakt door')->placeholder('—')
                    ->description(fn (OdooTemplate $record) => $record->odoo_created_at?->timezone('Europe/Amsterdam')->format('d-m-Y')),
                TextColumn::make('tags')->label('Tags')->badge()->color('gray')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('odoo_created_at')->label('Aangemaakt')->date('d-m-Y')->sortable()->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('finding')
                    ->label('Bevinding')
                    ->options(OdooTemplate::FINDINGS)
                    ->query(fn (Builder $query, array $data) => $data['value'] ? $query->whereJsonContains('findings', $data['value']) : $query),
                SelectFilter::make('created_by')
                    ->label('Aangemaakt door')
                    ->options(fn () => OdooTemplate::query()->whereNotNull('created_by')->distinct()->orderBy('created_by')->pluck('created_by', 'created_by')),
            ])
            ->toolbarActions([
                BulkAction::make('update_prices')
                    ->label('Prijzen bijwerken')
                    ->icon(Heroicon::OutlinedCurrencyEuro)
                    ->visible(fn () => auth()->user()?->isAdmin())
                    ->requiresConfirmation()
                    ->modalDescription('Voor de varianten die aan een backofficeproduct gekoppeld zijn of bij een leverancier staan (bijv. Audiobizz) komt een voorstel onder Odoo → Naar Odoo: kostprijs = verwachte inkoop, verkoopprijs = adviesprijs, anders de huidige prijs in Odoo (of kostprijs + 30% als die lager is). Daar doe je de proefrun en het schrijven.')
                    ->action(function (Collection $records) {
                        $variants = OdooVariant::query()->whereIn('odoo_template_id', $records->pluck('odoo_id'))->whereNotNull('barcode')
                            ->where(fn ($q) => $q->whereNotNull('product_id')->orWhereNotNull('suppliers'))->with('product')->get();
                        $byModel = OdooVariant::query()->whereIn('odoo_template_id', $records->pluck('odoo_id'))->whereNotNull('list_model')->get();
                        $count = 0;
                        foreach ($variants as $v) {
                            $item = $v->product ? null : SupplierItem::query()->where('ean', $v->barcode)->where('is_listed', true)->orderBy('net_price')->first();
                            if ($v->product || $item) {
                                // This very variant: a product can be in Odoo twice (a series and a loose product).
                                $v->product ? app(OdooProposal::class)->forProduct($v->product, auth()->user(), $v) : app(OdooProposal::class)->forSupplierItem($item, auth()->user());
                                $count++;
                            }
                        }
                        $byModel->each(fn (OdooVariant $v) => app(OdooProposal::class)->forOdooVariant($v, auth()->user()));
                        $count += $byModel->count();
                        Notification::make()->title("{$count} voorstellen onder Naar Odoo")->success()
                            ->actions([Action::make('open')->label('Bekijken')->url(OdooExportResource::getUrl('index'))])->send();
                    })
                    ->deselectRecordsAfterCompletion(),
                BulkAction::make('set_barcodes')
                    ->label(fn () => OdooClient::canWrite() ? 'Barcodes zetten' : 'Proefrun barcodes')
                    ->icon(Heroicon::OutlinedQrCode)
                    ->color('gray')
                    ->visible(fn () => auth()->user()?->isAdmin())
                    ->requiresConfirmation()
                    ->modalDescription(fn () => 'Varianten zonder barcode krijgen de voorgestelde EAN (gevonden op merk en modelnummer bij een leverancier). Vlak voor het schrijven controleert de backoffice in Odoo dat die EAN nergens anders op staat.'
                        .(OdooClient::canWrite() ? '' : ' Schrijven naar Odoo staat uit: dit wordt een proefrun.'))
                    ->action(function (Collection $records) {
                        SetOdooBarcodes::dispatch($records->pluck('odoo_id')->all(), ! OdooClient::canWrite());
                        Notification::make()->title('Gestart')->body('Zie Werk → Runs.')->success()->send();
                    })
                    ->deselectRecordsAfterCompletion(),
                BulkAction::make('apply_names')
                    ->label(fn () => OdooClient::canWrite() ? 'Naam toepassen' : 'Proefrun namen')
                    ->icon(Heroicon::OutlinedPencilSquare)
                    ->color('gray')
                    ->visible(fn () => auth()->user()?->isAdmin())
                    ->requiresConfirmation()
                    ->modalDescription(fn () => OdooClient::canWrite()
                        ? 'De naam in Odoo wordt het voorstel ("Merk - Type - extra -"). Alleen producten met een voorstel. Offertes blijven naar hetzelfde product wijzen.'
                        : 'Schrijven naar Odoo staat uit: de run laat alleen zien welke namen zouden veranderen.')
                    ->action(function (Collection $records) {
                        ApplyOdooNames::dispatch($records->whereNotNull('proposed_name')->modelKeys(), ! OdooClient::canWrite());
                        Notification::make()->title('Gestart')->body('Zie Werk → Runs.')->success()->send();
                    })
                    ->deselectRecordsAfterCompletion(),
            ])
            ->recordActions([
                ViewAction::make(),
                Action::make('open_odoo')
                    ->label('In Odoo')
                    ->icon(Heroicon::OutlinedArrowTopRightOnSquare)
                    ->color('gray')
                    ->url(fn (OdooTemplate $record) => OdooTemplate::odooUrl($record->odoo_id), shouldOpenInNewTab: true),
            ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make()->columns(3)->schema([
                TextEntry::make('name')->label('Naam in Odoo')->columnSpan(2),
                TextEntry::make('proposed_name')->label('Voorstel')->placeholder('—')
                    ->helperText('In de schrijfwijze "Merk - Serie/Type - extra -". Aanpassen doe je voorlopig in Odoo zelf.'),
                TextEntry::make('category')->label('Categorie')->placeholder('geen'),
                TextEntry::make('attribute')->label('Serie: kenmerk')->placeholder('geen serie')
                    ->helperText(fn (OdooTemplate $record) => $record->attribute ? 'Serieprijs € '.number_format((float) $record->list_price, 2, ',', '.') : null),
                TextEntry::make('tags')->label('Tags')->badge()->color('gray')->placeholder('—'),
                TextEntry::make('findings')->label('Op te ruimen')->badge()->placeholder('niets')
                    ->formatStateUsing(fn (string $state) => OdooTemplate::FINDINGS[$state] ?? $state),
                TextEntry::make('created_by')->label('Aangemaakt door')->placeholder('—')
                    ->helperText(fn (OdooTemplate $record) => $record->odoo_created_at?->timezone('Europe/Amsterdam')->format('d-m-Y H:i')),
                TextEntry::make('odoo_updated_at')->label('Laatst gewijzigd in Odoo')->dateTime('d-m-Y H:i', 'Europe/Amsterdam'),
                TextEntry::make('fetched_at')->label('Gelezen')->dateTime('d-m-Y H:i', 'Europe/Amsterdam'),
            ]),
            Section::make('Varianten')->schema([
                RepeatableEntry::make('variants')->hiddenLabel()->columns(6)->schema([
                    TextEntry::make('name')->label('Variant')->columnSpan(2),
                    TextEntry::make('barcode')->label('Barcode')->placeholder('geen')->copyable()
                        ->helperText(fn (OdooVariant $record) => $record->proposed_barcode ? "Voorstel: {$record->proposed_barcode} ({$record->proposed_barcode_from})" : null),
                    TextEntry::make('prices')->label('Kostprijs / verkoopprijs')
                        ->state(fn (OdooVariant $record) => '€ '.number_format((float) $record->cost_price, 2, ',', '.').' / € '.number_format((float) $record->sales_price, 2, ',', '.')),
                    TextEntry::make('cost_check')->label('Kostprijs')
                        ->state(fn (OdooVariant $record) => match (true) {
                            filled($record->changed_by_hand) => 'Met de hand gewijzigd: '.$record->changed_by_hand,
                            $record->cost_differs => 'Verwacht € '.number_format((float) $record->expected_cost, 2, ',', '.'),
                            default => null,
                        })
                        ->color('warning')
                        ->placeholder('klopt')
                        ->visible(fn (OdooVariant $record) => $record->product_id !== null || $record->suppliers !== null),
                    TextEntry::make('product.name')->label('In backoffice')->placeholder('niet gekoppeld')
                        ->url(fn (OdooVariant $record) => $record->product_id ? ProductResource::getUrl('view', ['record' => $record->product_id]) : null)
                        ->helperText(fn (OdooVariant $record) => collect([
                            $record->matched_by === 'supplier_ean' ? 'via de EAN van een distributeur' : null,
                            $record->suppliers ? 'Bij: '.$record->suppliers.($record->list_model ? " ({$record->list_model}, lijstprijs € ".number_format((float) $record->advice_price, 2, ',', '.').')' : '') : null,
                        ])->filter()->implode(' · ') ?: null),
                ]),
            ]),
        ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListOdooTemplates::route('/'),
            'view' => ViewOdooTemplate::route('/{record}'),
        ];
    }
}
