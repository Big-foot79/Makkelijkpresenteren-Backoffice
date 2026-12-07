<?php

namespace App\Filament\Resources\OdooExports;

use App\Filament\Resources\OdooExports\Pages\EditOdooExport;
use App\Filament\Resources\OdooExports\Pages\ListOdooExports;
use App\Filament\Resources\OdooTemplates\OdooTemplateResource;
use App\Filament\Resources\Products\ProductResource;
use App\Jobs\WriteToOdoo;
use App\Models\OdooCategory;
use App\Models\OdooExport;
use App\Models\OdooTemplate;
use App\Models\OdooVariant;
use App\Odoo\OdooClient;
use BackedEnum;
use Filament\Actions\BulkAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Collection;
use UnitEnum;

/** Phase 7e: products chosen with "Naar Odoo", checked by a person and then written to Odoo. */
class OdooExportResource extends Resource
{
    protected static ?string $model = OdooExport::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowUpTray;

    protected static string|UnitEnum|null $navigationGroup = 'Odoo';

    protected static ?int $navigationSort = 20;

    protected static ?string $modelLabel = 'product naar Odoo';

    protected static ?string $pluralModelLabel = 'naar Odoo';

    protected static ?string $navigationLabel = 'Naar Odoo';

    protected static ?string $slug = 'naar-odoo';

    public static function getNavigationBadge(): ?string
    {
        return (string) (OdooExport::query()->whereIn('status', ['draft', 'ready'])->count() ?: '') ?: null;
    }

    private static function euro(mixed $value): ?string
    {
        return $value === null ? null : '€ '.number_format((float) $value, 2, ',', '.');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Zo komt het in Odoo')
                ->schema([
                    Text::make(fn (OdooExport $record, Get $get) => self::preview($record, $get))->weight('bold'),
                ]),
            Section::make('Staat het al in Odoo?')
                ->description('Zonder barcode kan de backoffice een bestaand product niet zeker herkennen. Kies het, dan worden alleen de prijzen bijgewerkt en krijgt het meteen deze barcode.')
                ->visible(fn (OdooExport $record) => $record->possiblyInOdoo()->isNotEmpty() || $record->odoo_variant_id !== null && blank($record->ean) === false)
                ->columns(2)
                ->schema([
                    Select::make('odoo_variant_id')
                        ->label('Bestaand product in Odoo bijwerken')
                        ->live()
                        ->searchable()
                        ->options(fn (OdooExport $record) => $record->possiblyInOdoo()->pluck('name', 'odoo_id')->all())
                        ->getSearchResultsUsing(fn (string $search) => OdooVariant::query()->where('name', 'like', "%{$search}%")->limit(30)->pluck('name', 'odoo_id')->all())
                        ->getOptionLabelUsing(fn ($value) => OdooVariant::query()->where('odoo_id', $value)->value('name'))
                        ->placeholder('Nee, niet in Odoo'),
                    Toggle::make('confirmed_new')
                        ->label('Toch als nieuw product aanmaken')
                        ->helperText('Alleen als het hierboven genoemde product echt een ander product is.')
                        ->hidden(fn (Get $get) => filled($get('odoo_variant_id'))),
                ]),
            Section::make('Naam en plek')
                ->description('Schrijfwijze "Merk - Serie/Type - extra -". Met een serie wordt het een Uitvoering (variant), zoals bij de Sony BZ35L; zonder serie een los product.')
                ->columns(2)
                ->schema([
                    TextInput::make('brand')->label('Merk')->live(onBlur: true)->maxLength(100),
                    TextInput::make('model')->label('Type / Uitvoering')->live(onBlur: true)->maxLength(100)
                        ->helperText(fn (Get $get) => self::modelHelp($get('odoo_template_id'))),
                    Select::make('odoo_template_id')
                        ->label('Toevoegen aan bestaande serie in Odoo')
                        ->searchable()
                        ->live()
                        ->getSearchResultsUsing(fn (string $search) => OdooTemplate::query()->where('name', 'like', "%{$search}%")->orderBy('name')->limit(30)->pluck('name', 'odoo_id')->all())
                        ->getOptionLabelUsing(fn ($value) => OdooTemplate::query()->where('odoo_id', $value)->value('name'))
                        ->helperText('Bijv. "Sony - BZ35L Series -". Leeg laten voor een nieuw product of een nieuwe serie.')
                        ->columnSpanFull(),
                    TextInput::make('series')->label('Nieuwe serie')->live(onBlur: true)->maxLength(100)
                        ->placeholder('BZ35L Series')
                        ->hidden(fn (Get $get) => filled($get('odoo_template_id'))),
                    TextInput::make('extra')->label('Extra')->live(onBlur: true)->maxLength(255)
                        ->placeholder('8,500lm - WUXGA - Laser Projector')
                        ->hidden(fn (Get $get) => filled($get('odoo_template_id'))),
                    Select::make('odoo_category_id')->label('Categorie in Odoo')
                        ->options(fn () => OdooCategory::options())
                        ->searchable()
                        ->hidden(fn (Get $get) => filled($get('odoo_template_id')))
                        ->helperText('Voorgesteld: waar dit merk in Odoo meestal staat. Controleer het.')
                        ->columnSpanFull(),
                ]),
            Section::make('Prijzen (excl. btw)')
                ->columns(2)
                ->schema([
                    TextInput::make('cost_price')->label('Kostprijs')->numeric()->prefix('€')
                        ->helperText(fn (OdooExport $record) => $record->cost_source ? 'Verwachte inkoop: '.$record->cost_source : null),
                    TextInput::make('sales_price')->label('Verkoopprijs')->numeric()->prefix('€')
                        ->helperText(fn (OdooExport $record) => $record->price_source),
                ]),
        ]);
    }

    private static function modelHelp(mixed $templateId): string
    {
        $attribute = $templateId ? OdooTemplate::query()->where('odoo_id', $templateId)->value('attribute') : null;

        return $attribute && $attribute !== 'Uitvoering'
            ? 'Deze serie gebruikt kenmerk "'.$attribute.'": vul de waarde in zoals bij de andere varianten, bijv. "43 inch".'
            : 'Bij een serie de waarde van "Uitvoering", bijv. 85BZ35P.';
    }

    private static function preview(OdooExport $record, Get $get): string
    {
        $draft = (clone $record)->fill([
            'brand' => $get('brand'), 'model' => $get('model'), 'series' => $get('series'),
            'extra' => $get('extra'), 'odoo_template_id' => $get('odoo_template_id') ?: null,
        ]);

        return OdooExport::ACTIONS[$draft->plannedAction()].': '.$draft->displayName();
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('name')->label('In Odoo')->state(fn (OdooExport $record) => $record->displayName())->wrap()
                    ->description(fn (OdooExport $record) => OdooExport::ACTIONS[$record->plannedAction()]
                        .($record->missing() ? ' · ontbreekt: '.implode(', ', $record->missing()) : '')),
                TextColumn::make('ean')->label('EAN')->placeholder('—')->toggleable()
                    ->url(fn (OdooExport $record) => $record->product_id ? ProductResource::getUrl('view', ['record' => $record->product_id]) : null),
                TextColumn::make('cost_price')->label('Kostprijs')->alignEnd()->formatStateUsing(fn ($state) => self::euro($state))->placeholder('—'),
                TextColumn::make('sales_price')->label('Verkoopprijs')->alignEnd()->formatStateUsing(fn ($state) => self::euro($state))->placeholder('—')
                    ->description(fn (OdooExport $record) => $record->price_source),
                TextColumn::make('status')->label('Status')->badge()
                    ->formatStateUsing(fn (string $state) => OdooExport::STATUSES[$state] ?? $state)
                    ->color(fn (string $state) => ['draft' => 'gray', 'ready' => 'info', 'done' => 'success', 'failed' => 'danger'][$state] ?? 'gray')
                    ->description(fn (OdooExport $record) => $record->message ? str($record->message)->limit(80) : null),
                TextColumn::make('written_at')->label('Geschreven')->dateTime('d-m-Y H:i', 'Europe/Amsterdam')->placeholder('—')
                    ->url(fn (OdooExport $record) => $record->odoo_variant_id && ($t = OdooTemplate::query()->whereHas('variants', fn ($q) => $q->where('odoo_id', $record->odoo_variant_id))->value('id'))
                        ? OdooTemplateResource::getUrl('view', ['record' => $t]) : null),
            ])
            ->recordActions([EditAction::make()->label('Controleren')])
            ->toolbarActions([
                BulkAction::make('trial')
                    ->label('Proefrun')
                    ->icon(Heroicon::OutlinedBeaker)
                    ->color('gray')
                    ->action(fn (Collection $records) => self::dispatch($records, true))
                    ->deselectRecordsAfterCompletion(),
                BulkAction::make('write')
                    ->label('Naar Odoo schrijven')
                    ->icon(Heroicon::OutlinedArrowUpTray)
                    ->visible(fn () => OdooClient::canWrite() && auth()->user()?->isAdmin())
                    ->requiresConfirmation()
                    ->modalDescription('Alleen voorstellen met status "Klaar om te schrijven". Nieuwe producten en uitvoeringen worden aangemaakt; bij bestaande producten worden kostprijs en verkoopprijs bijgewerkt. Er wordt niets verwijderd.')
                    ->action(fn (Collection $records) => self::dispatch($records, false))
                    ->deselectRecordsAfterCompletion(),
                DeleteBulkAction::make()->label('Voorstel weggooien'),
            ]);
    }

    private static function dispatch(Collection $records, bool $trial): void
    {
        $ids = $records->where('status', 'ready')->modelKeys();

        if ($ids === []) {
            Notification::make()->title('Niets klaar om te schrijven')->body('Vul eerst aan wat ontbreekt (Controleren).')->warning()->send();

            return;
        }

        WriteToOdoo::dispatch($ids, $trial);
        Notification::make()->title($trial ? 'Proefrun gestart' : 'Schrijven gestart')->body(count($ids).' producten. Zie Werk → Runs.')->success()->send();
    }

    public static function getPages(): array
    {
        return [
            'index' => ListOdooExports::route('/'),
            'edit' => EditOdooExport::route('/{record}/controleren'),
        ];
    }
}
