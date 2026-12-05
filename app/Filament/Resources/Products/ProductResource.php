<?php

namespace App\Filament\Resources\Products;

use App\Enrichment\AiClient;
use App\Enrichment\AiWriter;
use App\Enrichment\ApplicationAdvisor;
use App\Enrichment\Enricher;
use App\Enrichment\SeoCheck;
use App\Filament\Resources\OdooExports\ToOdooActions;
use App\Filament\Resources\Products\Pages\EditProduct;
use App\Filament\Resources\Products\Pages\ListProducts;
use App\Filament\Resources\Products\Pages\ViewProduct;
use App\Filament\Resources\Products\RelationManagers\MountSuggestionsRelationManager;
use App\Jobs\EnrichProduct;
use App\Jobs\PublishProductContent;
use App\Jobs\SmartEnrich;
use App\Jobs\SyncShopProducts;
use App\Jobs\WriteProductTexts;
use App\Models\Advice;
use App\Models\Product;
use App\Models\ShopConnection;
use App\Models\WooCategory;
use App\Pricing\MarginCheck;
use App\Pricing\PurchasePrice;
use App\Shop\Lifecycle;
use App\Suppliers\StockAvailability;
use App\Support\Parse;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;
use UnitEnum;

/** The backoffice's own products: what the shop sells, with price, purchase price and availability. */
class ProductResource extends Resource
{
    protected static ?string $model = Product::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCube;

    protected static string|UnitEnum|null $navigationGroup = 'Webshop';

    protected static ?int $navigationSort = 10;

    protected static ?string $modelLabel = 'product';

    protected static ?string $pluralModelLabel = 'producten';

    protected static ?string $recordTitleAttribute = 'name';

    public const AVAILABILITY_COLORS = [
        'ample' => 'success',
        'limited' => 'warning',
        'available' => 'success',
        'backorder' => 'danger',
        'unknown' => 'gray',
    ];

    public static function form(Schema $schema): Schema
    {
        $counter = fn (int $max) => fn (?string $state) => mb_strlen((string) $state).' / '.$max.' tekens';

        return $schema
            ->columns(3)
            ->components([
                Section::make('Product')
                    ->columnSpan(2)
                    ->columns(2)
                    ->description('Wijzigingen in de inhoud worden een concept. Met "Publiceren" gaan ze naar de webshop.')
                    ->schema([
                        TextInput::make('name')->label('Naam')->required()->maxLength(255)->columnSpanFull(),
                        TextInput::make('brand')->label('Merk')->maxLength(100),
                        TextInput::make('sku')
                            ->label('SKU')
                            ->maxLength(100)
                            ->disabled(fn (?Product $record) => (bool) $record?->woo_id)
                            ->helperText(fn (?Product $record) => $record?->woo_id ? 'De SKU van een product dat al in de shop staat, verandert niet.' : null),
                        RichEditor::make('short_description')
                            ->label('Korte omschrijving')
                            ->toolbarButtons(['bold', 'italic', 'bulletList', 'link'])
                            ->columnSpanFull(),
                        RichEditor::make('description')
                            ->label('Omschrijving')
                            ->toolbarButtons(['h2', 'h3', 'bold', 'italic', 'bulletList', 'orderedList', 'link', 'undo', 'redo'])
                            ->columnSpanFull(),
                    ]),
                Section::make('Prijs in de webshop')
                    ->description('Exclusief btw. Een prijswijziging gaat direct naar de webshop, ook zonder publiceren.')
                    ->schema([
                        TextInput::make('webshop_price')->label('Prijs')->numeric()->prefix('€')->minValue(0),
                        TextInput::make('sale_price')
                            ->label('Actieprijs')
                            ->numeric()
                            ->prefix('€')
                            ->minValue(0)
                            ->lt('webshop_price')
                            ->helperText('Leeg = geen actie.'),
                    ]),
                Section::make('Afbeeldingen')
                    ->columnSpan(2)
                    ->description('De eerste is de hoofdafbeelding. Een nieuwe afbeelding geef je op als URL; de webshop downloadt hem bij het publiceren.')
                    ->schema([
                        Repeater::make('images')
                            ->hiddenLabel()
                            ->reorderable()
                            ->columns(3)
                            ->addActionLabel('Afbeelding toevoegen')
                            ->itemLabel(fn (array $state) => isset($state['id']) ? 'In de webshop' : 'Nieuw')
                            ->schema([
                                TextEntry::make('preview')
                                    ->hiddenLabel()
                                    ->state(fn ($get) => filled($get('src')) ? new HtmlString('<img src="'.e($get('src')).'" alt="" style="max-height:80px;max-width:120px;object-fit:contain">') : null),
                                TextInput::make('src')->label('URL')->url()->required()->columnSpan(2)
                                    ->disabled(fn ($get) => filled($get('id')))->dehydrated(),
                                TextInput::make('alt')->label('Alt-tekst')->columnSpanFull(),
                                Hidden::make('id'),
                            ]),
                    ]),
                Section::make('Indeling')
                    ->schema([
                        Select::make('categories')
                            ->label('Categorieën')
                            ->multiple()
                            ->searchable()
                            // Categories not (yet) in the local list stay selectable, so saving never drops them.
                            ->options(fn (?Product $record) => WooCategory::query()->orderBy('path')->pluck('path', 'woo_id')->all()
                                + collect($record?->categories ?? [])->mapWithKeys(fn ($id) => [$id => "Categorie {$id}"])->all())
                            ->helperText('Uit de webshop; bijgewerkt bij elke nachtelijke controle.'),
                    ]),
                Section::make('Specificaties')
                    ->columnSpan(2)
                    ->description('De productattributen in de webshop. Attributen die in WooCommerce globaal zijn aangemaakt, houden hun koppeling.')
                    ->schema([
                        Repeater::make('specifications')
                            ->hiddenLabel()
                            ->reorderable()
                            ->columns(3)
                            ->addActionLabel('Specificatie toevoegen')
                            ->schema([
                                TextInput::make('name')->label('Naam')->required()->disabled(fn ($get) => filled($get('id')))->dehydrated(),
                                TagsInput::make('options')->label('Waarde(n)')->required()->columnSpan(1),
                                Toggle::make('visible')->label('Zichtbaar op productpagina')->default(true)->inline(false),
                                Hidden::make('id'),
                            ]),
                    ]),
                Section::make('SEO (Yoast)')
                    ->schema([
                        TextInput::make('focus_keyword')->label('Focus keyphrase')->maxLength(100),
                        TextInput::make('seo_title')->label('SEO-titel')->maxLength(120)->live(onBlur: true)->helperText($counter(60)),
                        Textarea::make('seo_description')->label('Metabeschrijving')->rows(3)->maxLength(320)->live(onBlur: true)->helperText($counter(160)),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('name')
            ->modifyQueryUsing(fn (Builder $query) => $query->select('products.*')->addSelect([
                'lowest_purchase' => DB::table('supplier_items')
                    ->selectRaw('min(net_price)')
                    ->whereColumn('supplier_items.ean', 'products.ean')
                    ->where('is_listed', true),
            ]))
            ->searchPlaceholder('Naam, SKU, EAN of merk')
            ->columns([
                TextColumn::make('name')
                    ->label('Product')
                    ->description(fn (Product $record) => collect([$record->brand, $record->sku])->filter()->implode(' · '))
                    ->limit(70)
                    ->tooltip(fn (Product $record) => $record->name)
                    ->sortable()
                    ->searchable(query: function (Builder $query, string $search) {
                        $ean = Parse::ean($search);
                        $query->where(fn (Builder $q) => $q->where('products.name', 'like', "%{$search}%")
                            ->orWhere('products.sku', $search)
                            ->orWhere('products.brand', 'like', "{$search}%")
                            ->when($ean, fn (Builder $q) => $q->orWhere('products.ean', $ean)));
                    }),
                TextColumn::make('ean')->label('EAN')->fontFamily('mono')->placeholder('—')->toggleable(),
                TextColumn::make('webshop_price')->label('Prijs')->money('EUR', locale: 'nl')->placeholder('—')->sortable(),
                TextColumn::make('lowest_purchase')
                    ->label('Inkoop lijst')
                    ->money('EUR', locale: 'nl')
                    ->placeholder('—')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('expected_purchase')
                    ->label('Verwachte inkoop')
                    ->state(fn (Product $record) => self::purchase($record)['expected'] ?? null)
                    ->money('EUR', locale: 'nl')
                    ->placeholder('—')
                    ->description(fn (Product $record) => ['bid' => 'prijslijst', 'discount' => 'merkkorting', 'list' => 'distributeur'][self::purchase($record)['source'] ?? ''] ?? null)
                    ->tooltip(fn (Product $record) => self::purchase($record)['label'] ?? null),
                TextColumn::make('margin')
                    ->label('Marge')
                    ->state(fn (Product $record) => PurchasePrice::marginPercent(
                        $record->sale_price !== null ? (float) $record->sale_price : ($record->webshop_price !== null ? (float) $record->webshop_price : null),
                        self::purchase($record)['expected'] ?? null,
                    ))
                    ->formatStateUsing(fn (?float $state) => $state === null ? null : number_format($state, 1, ',', '.').'%')
                    ->placeholder('—')
                    ->description(fn (Product $record) => $record->margin_low_since && isset($record->margin_check['margin'])
                        ? 'afgesproken: '.number_format($record->margin_check['margin'], 1, ',', '.').'%'.($record->margin_check['msrp'] ?? null ? ' · advies € '.number_format($record->margin_check['msrp'], 2, ',', '.') : '')
                        : null)
                    ->color(fn (?float $state, Product $record) => $record->margin_low_since ? 'danger' : ($state === null ? 'gray' : ($state < 5 ? 'danger' : ($state < 12 ? 'warning' : 'success')))),
                TextColumn::make('availability')
                    ->label('Beschikbaarheid')
                    ->badge()
                    ->formatStateUsing(fn (?string $state) => StockAvailability::STATUS_LABELS[$state] ?? '—')
                    ->color(fn (?string $state) => self::AVAILABILITY_COLORS[$state] ?? 'gray')
                    ->description(fn (Product $record) => $record->availability === 'backorder' && $record->availability_date
                        ? 'verwacht '.$record->availability_date->format('d-m-Y') : null),
                TextColumn::make('status')
                    ->label('Publicatie')
                    ->formatStateUsing(fn (?string $state) => Product::STATUSES[$state] ?? $state)
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('lifecycle')
                    ->label('Levenscyclus')
                    ->badge()
                    ->state(fn (Product $record) => $record->lifecycle ?? ($record->phase_out_proposed_at ? 'proposed' : null))
                    ->formatStateUsing(fn (?string $state) => (Lifecycle::STATES + ['proposed' => 'Uitfaseren?'])[$state] ?? null)
                    ->color(fn (?string $state) => ['proposed' => 'warning', 'phasing_out' => 'gray', 'archived' => 'gray'][$state] ?? 'gray')
                    ->tooltip(fn (Product $record) => $record->phase_out_reason)
                    ->placeholder('Actief')
                    ->toggleable(),
                TextColumn::make('content_status')
                    ->label('Inhoud')
                    ->badge()
                    ->formatStateUsing(fn (?string $state) => Product::CONTENT_STATUSES[$state] ?? 'Nog niet overgenomen')
                    ->color(fn (?string $state) => ['published' => 'success', 'concept' => 'warning'][$state] ?? 'gray')
                    ->placeholder('Nog niet overgenomen')
                    ->toggleable(),
                TextColumn::make('seo_score')
                    ->label('SEO')
                    ->badge()
                    ->sortable()
                    ->color(fn (?int $state) => SeoCheck::color(SeoCheck::rating($state)))
                    ->tooltip(fn (Product $record) => collect($record->seo_checks ?? [])->where('status', '!=', 'good')->pluck('label')->implode(', ') ?: null)
                    ->placeholder('—')
                    ->toggleable(),
                TextColumn::make('woo_synced_at')->label('Naar webshop')->since()->placeholder('nog niet')->toggleable(),
            ])
            ->filters([
                SelectFilter::make('availability')->label('Beschikbaarheid')->options(StockAvailability::STATUS_LABELS),
                SelectFilter::make('status')->label('Publicatie')->options(Product::STATUSES),
                SelectFilter::make('content_status')->label('Inhoud')->options(Product::CONTENT_STATUSES),
                TernaryFilter::make('advice')
                    ->label('Ons advies')
                    ->trueLabel('Met advies')
                    ->falseLabel('Zonder advies')
                    ->queries(true: fn (Builder $query) => $query->whereHas('advices'), false: fn (Builder $query) => $query->whereDoesntHave('advices')),
                SelectFilter::make('seo')
                    ->label('SEO-indicatie')
                    ->options(SeoCheck::RATINGS + ['keyphrase_unique' => 'Keyphrase dubbel'])
                    ->query(fn (Builder $query, array $data) => match ($data['value'] ?? null) {
                        'good' => $query->where('seo_score', '>=', 75),
                        'ok' => $query->whereBetween('seo_score', [45, 74]),
                        'bad' => $query->where('seo_score', '<', 45),
                        'keyphrase_unique' => $query->where('seo_checks', 'like', '%"key":"keyphrase_unique","label":"Keyphrase uniek","status":"bad"%'),
                        default => $query,
                    }),
                TernaryFilter::make('in_shop')
                    ->label('In de webshop')
                    ->queries(true: fn (Builder $query) => $query->whereNotNull('woo_id'), false: fn (Builder $query) => $query->whereNull('woo_id')),
                SelectFilter::make('brand')
                    ->label('Merk')
                    ->multiple()
                    ->searchable()
                    ->options(fn () => Product::query()->whereNotNull('brand')->distinct()->orderBy('brand')->pluck('brand', 'brand')),
            ])
            ->recordActions([
                ViewAction::make(),
                EditAction::make(),
            ])
            ->toolbarActions([
                BulkAction::make('attach_advice')
                    ->label('Advies koppelen')
                    ->icon(Heroicon::OutlinedChatBubbleLeftRight)
                    ->schema([
                        Select::make('advice_id')
                            ->label('Advies')
                            ->options(fn () => Advice::query()->orderBy('title')->pluck('title', 'id'))
                            ->searchable()
                            ->required()
                            ->helperText('De producten worden concepten; het advies gaat mee bij het publiceren.'),
                    ])
                    ->action(function (Collection $records, array $data) {
                        Advice::findOrFail($data['advice_id'])->products()->syncWithoutDetaching($records->modelKeys());
                        Advice::touchProducts($records->modelKeys());
                        Notification::make()->title("Advies gekoppeld aan {$records->count()} producten")->success()->send();
                    })
                    ->deselectRecordsAfterCompletion(),
                BulkAction::make('publish')
                    ->label('Publiceren')
                    ->icon(Heroicon::OutlinedCloudArrowUp)
                    ->visible(fn () => (bool) ShopConnection::current()?->canWrite())
                    ->requiresConfirmation()
                    ->modalDescription('Concepten met een prijs gaan naar de webshop. Producten zonder prijs of zonder wijzigingen worden overgeslagen.')
                    ->action(function (Collection $records) {
                        $todo = $records->filter(fn (Product $p) => $p->webshop_price !== null && (! $p->woo_id || $p->content_status !== 'published'));
                        $todo->each(fn (Product $p) => PublishProductContent::dispatch($p->id));
                        Notification::make()->title("{$todo->count()} producten worden gepubliceerd")->body(($records->count() - $todo->count()).' overgeslagen.')->success()->send();
                    })
                    ->deselectRecordsAfterCompletion(),
                BulkAction::make('phase_out')
                    ->label('Uitfaseren')
                    ->icon(Heroicon::OutlinedArchiveBoxArrowDown)
                    ->color('warning')
                    ->visible(fn () => (bool) ShopConnection::current()?->canWrite())
                    ->requiresConfirmation()
                    ->modalDescription('Zonder opvolger; een opvolger kies je per product op het productscherm. Producten die niet in de shop staan of al uitgefaseerd zijn, worden overgeslagen.')
                    ->action(function (Collection $records) {
                        $todo = $records->filter(fn (Product $p) => $p->woo_id && $p->lifecycle === null);
                        $todo->each(fn (Product $p) => app(Lifecycle::class)->phaseOut($p, $p->successor_id));
                        SyncShopProducts::dispatch($todo->pluck('id')->all());
                        app(Lifecycle::class)->summaryTask();
                        Notification::make()->title("{$todo->count()} producten uitgefaseerd")->success()->send();
                    })
                    ->deselectRecordsAfterCompletion(),
                BulkAction::make('archive')
                    ->label('Archiveren')
                    ->icon(Heroicon::OutlinedArchiveBox)
                    ->color('gray')
                    ->visible(fn () => (bool) ShopConnection::current()?->canWrite())
                    ->requiresConfirmation()
                    ->modalDescription('Alleen uitgefaseerde producten: hun pagina stuurt door naar de opvolger of de categorie.')
                    ->action(function (Collection $records) {
                        $todo = $records->filter(fn (Product $p) => $p->lifecycle === 'phasing_out');
                        $todo->each(fn (Product $p) => app(Lifecycle::class)->archive($p));
                        app(Lifecycle::class)->summaryTask();
                        Notification::make()->title("{$todo->count()} producten gearchiveerd")->success()->send();
                    })
                    ->deselectRecordsAfterCompletion(),
                ToOdooActions::products(),
                BulkAction::make('to_advice_price')
                    ->label('Prijs naar adviesprijs')
                    ->icon(Heroicon::OutlinedArrowTrendingUp)
                    ->color('warning')
                    ->requiresConfirmation()
                    ->modalDescription('De webshopprijs (excl. btw) wordt de adviesprijs uit de laatste margecontrole. Een actieprijs blijft staan. Producten zonder bekende adviesprijs worden overgeslagen. De nieuwe prijs gaat met de sync naar de webshop als schrijven aan staat.')
                    ->action(function (Collection $records) {
                        $done = $records->filter(fn (Product $p) => MarginCheck::toAdvicePrice($p));
                        if ($done->isNotEmpty()) {
                            SyncShopProducts::dispatch($done->modelKeys());
                        }
                        app(MarginCheck::class)->summaryTask();
                        Notification::make()->title("{$done->count()} prijzen naar de adviesprijs")->body(($records->count() - $done->count()).' overgeslagen (geen adviesprijs bekend).')->success()->send();
                    })
                    ->deselectRecordsAfterCompletion(),
                BulkAction::make('accept_margin')
                    ->label('Lage marge accepteren')
                    ->icon(Heroicon::OutlinedHandThumbUp)
                    ->color('gray')
                    ->modalDescription('Deze producten worden niet meer gemeld, totdat de afgesproken inkoopprijs verandert.')
                    ->requiresConfirmation()
                    ->action(function (Collection $records) {
                        $records->each(fn (Product $p) => MarginCheck::accept($p));
                        app(MarginCheck::class)->summaryTask();
                    })
                    ->deselectRecordsAfterCompletion(),
                BulkAction::make('dismiss_phase_out')
                    ->label('Niet uitfaseren')
                    ->icon(Heroicon::OutlinedXMark)
                    ->color('gray')
                    ->action(function (Collection $records) {
                        $records->filter(fn (Product $p) => $p->phase_out_proposed_at)->each(fn (Product $p) => app(Lifecycle::class)->dismiss($p));
                        app(Lifecycle::class)->summaryTask();
                    })
                    ->deselectRecordsAfterCompletion(),
                BulkAction::make('rewrite')
                    ->label('Teksten schrijven met AI')
                    ->icon(Heroicon::OutlinedPencilSquare)
                    ->color('gray')
                    ->visible(fn () => AiClient::configured())
                    ->requiresConfirmation()
                    ->modalDescription('Het resultaat wordt een concept.')
                    ->schema([
                        CheckboxList::make('parts')->label('Wat schrijven')->options(AiWriter::PARTS)->default(array_keys(AiWriter::PARTS))->required(),
                        Toggle::make('only_empty_seo')->label('Alleen producten zonder SEO-titel')->helperText('Handig na het SEO-herstel: de rest blijft zoals het is.'),
                    ])
                    ->action(function (Collection $records, array $data) {
                        $todo = $data['only_empty_seo'] ? $records->filter(fn (Product $p) => blank($p->seo_title)) : $records;
                        $todo->each(fn (Product $p) => WriteProductTexts::dispatch($p->id, $data['parts']));
                        Notification::make()->title("{$todo->count()} producten worden herschreven")->success()->send();
                    })
                    ->deselectRecordsAfterCompletion(),
            ]);
    }

    /** "Publiceren": the content (and for a new product: the product itself) goes to the shop. */
    public static function publishAction(): Action
    {
        return Action::make('publish')
            ->label(fn (Product $record) => $record->woo_id ? 'Publiceren' : 'Publiceren in de webshop')
            ->icon(Heroicon::OutlinedCloudArrowUp)
            ->visible(fn (Product $record) => ! $record->woo_id || $record->content_status !== 'published')
            ->disabled(fn (Product $record) => ! ShopConnection::current()?->canWrite() || $record->webshop_price === null)
            ->tooltip(fn (Product $record) => match (true) {
                ! ShopConnection::current()?->canWrite() => 'Schrijven naar de webshop staat uit (Systeem → Webshop).',
                $record->webshop_price === null => 'Vul eerst een webshopprijs in.',
                default => null,
            })
            ->requiresConfirmation()
            ->modalDescription(fn (Product $record) => $record->woo_id
                ? 'Naam, teksten, afbeeldingen, specificaties, categorieën en SEO gaan naar de webshop en vervangen wat daar staat.'
                : 'Het product wordt aangemaakt in de webshop en gepubliceerd, met prijs en beschikbaarheid.')
            ->action(function (Product $record) {
                PublishProductContent::dispatch($record->id);
                Notification::make()->title('Publiceren gestart')->body('Volg de voortgang onder Werk → Runs.')->success()->send();
            });
    }

    /** "Verrijken met Icecat": fill content from the Icecat sheet, as a concept. */
    public static function enrichAction(): Action
    {
        return Action::make('enrich')
            ->label('Verrijken met Icecat')
            ->icon(Heroicon::OutlinedSparkles)
            ->color('gray')
            ->visible(fn (Product $record) => filled($record->ean))
            ->modalDescription('Het resultaat wordt een concept; er gaat niets naar de webshop tot je publiceert.')
            ->schema([
                CheckboxList::make('parts')
                    ->label('Wat vullen')
                    ->options(Enricher::PARTS)
                    ->default(array_keys(Enricher::PARTS))
                    ->required(),
                Toggle::make('replace')
                    ->label('Ook velden overschrijven die al inhoud hebben')
                    ->helperText('Uit: alleen lege velden vullen en ontbrekende specificaties toevoegen.'),
                Toggle::make('refresh')->label('Icecat opnieuw opvragen (anders de bewaarde gegevens, tot 30 dagen oud)'),
            ])
            ->action(function (Product $record, array $data) {
                EnrichProduct::dispatch($record->id, $data['parts'], (bool) $data['replace'], (bool) $data['refresh']);
                Notification::make()->title('Verrijken gestart')->body('Ververs de pagina als de run onder Werk → Runs klaar is.')->success()->send();
            });
    }

    /** "Teksten schrijven met AI": description, short description and SEO as a concept. */
    public static function writeTextsAction(): Action
    {
        return Action::make('write_texts')
            ->label('Teksten schrijven met AI')
            ->icon(Heroicon::OutlinedPencilSquare)
            ->color('gray')
            ->visible(fn () => AiClient::configured())
            ->modalDescription('Op basis van de Icecat-gegevens en de specificaties. Het resultaat wordt een concept; de huidige tekst blijft terug te vinden in de wijzigingshistorie.')
            ->schema([
                CheckboxList::make('parts')
                    ->label('Wat schrijven')
                    ->options(AiWriter::PARTS)
                    ->default(array_keys(AiWriter::PARTS))
                    ->required(),
            ])
            ->action(function (Product $record, array $data) {
                WriteProductTexts::dispatch($record->id, $data['parts']);
                Notification::make()->title('AI schrijft de teksten')->body('Dit duurt meestal een halve minuut. Ververs daarna de pagina.')->success()->send();
            });
    }

    /** Expected purchase price for a product (cached per request by the scoped service). */
    public static function purchase(Product $record): ?array
    {
        return app(PurchasePrice::class)->forProduct($record);
    }

    /** Phase A: hidden from catalogue and search, page stays; orderable while a supplier has stock. */
    public static function phaseOutAction(): Action
    {
        return Action::make('phase_out')
            ->label('Uitfaseren')
            ->icon(Heroicon::OutlinedArchiveBoxArrowDown)
            ->color('warning')
            ->visible(fn (Product $record) => $record->woo_id && $record->lifecycle === null)
            ->disabled(fn () => ! ShopConnection::current()?->canWrite())
            ->modalDescription('De productpagina blijft bestaan maar verdwijnt uit de catalogus en de zoekresultaten. De pagina toont "Niet meer leverbaar" en een link naar de opvolger. Bestellen kan zolang een leverancier nog voorraad heeft.')
            ->fillForm(fn (Product $record) => ['successor_id' => $record->successor_id])
            ->schema([
                Select::make('successor_id')
                    ->label('Opvolger (optioneel)')
                    ->searchable()
                    ->getSearchResultsUsing(fn (string $search) => Product::query()->whereNotNull('woo_id')->whereNull('lifecycle')
                        ->where(fn ($q) => $q->where('name', 'like', "%{$search}%")->orWhere('sku', 'like', "{$search}%"))
                        ->limit(30)->pluck('name', 'id')->all())
                    ->getOptionLabelUsing(fn ($value) => Product::find($value)?->name),
            ])
            ->action(function (Product $record, array $data) {
                app(Lifecycle::class)->phaseOut($record, $data['successor_id'] ?? null);
                SyncShopProducts::dispatch([$record->id]);
                Notification::make()->title('Uitgefaseerd')->success()->send();
            });
    }

    /** Phase B: the page redirects (301) to the successor, or to the category. */
    public static function archiveAction(): Action
    {
        return Action::make('archive')
            ->label('Archiveren')
            ->icon(Heroicon::OutlinedArchiveBox)
            ->color('gray')
            ->visible(fn (Product $record) => $record->woo_id && $record->lifecycle === 'phasing_out')
            ->disabled(fn () => ! ShopConnection::current()?->canWrite())
            ->requiresConfirmation()
            ->modalDescription(fn (Product $record) => 'De productpagina stuurt bezoekers en Google door (301) naar '
                .($record->successor ? 'de opvolger: '.$record->successor->name : 'de categorie van het product')
                .'. Alle gegevens blijven in de backoffice; met "Weer actief maken" draai je het terug.')
            ->action(function (Product $record) {
                app(Lifecycle::class)->archive($record);
                Notification::make()->title('Gearchiveerd')->success()->send();
            });
    }

    public static function reactivateAction(): Action
    {
        return Action::make('reactivate')
            ->label('Weer actief maken')
            ->icon(Heroicon::OutlinedArrowUturnLeft)
            ->color('gray')
            ->visible(fn (Product $record) => $record->woo_id && $record->lifecycle !== null)
            ->disabled(fn () => ! ShopConnection::current()?->canWrite())
            ->requiresConfirmation()
            ->action(function (Product $record) {
                app(Lifecycle::class)->reactivate($record);
                SyncShopProducts::dispatch([$record->id]);
                Notification::make()->title('Weer actief')->success()->send();
            });
    }

    public static function dismissPhaseOutAction(): Action
    {
        return Action::make('dismiss_phase_out')
            ->label('Niet uitfaseren')
            ->icon(Heroicon::OutlinedXMark)
            ->color('gray')
            ->visible(fn (Product $record) => $record->phase_out_proposed_at !== null && $record->lifecycle === null)
            ->action(function (Product $record) {
                app(Lifecycle::class)->dismiss($record);
                app(Lifecycle::class)->summaryTask();
            });
    }

    public static function getRelations(): array
    {
        return [MountSuggestionsRelationManager::class];
    }

    /** Mount advice and "Geschikt voor" for this product: proposals only. */
    public static function smartEnrichAction(): Action
    {
        return Action::make('smart_enrich')
            ->label('Montage-advies en "Geschikt voor"')
            ->icon(Heroicon::OutlinedLightBulb)
            ->color('gray')
            ->action(function (Product $record) {
                SmartEnrich::dispatch($record->id);
                Notification::make()->title('Voorstellen worden berekend')->body('Ververs de pagina over een paar seconden.')->success()->send();
            });
    }

    /** Confirm what the product is meant for; the confirmed ones become the attribute "Geschikt voor". */
    public static function applicationsAction(): Action
    {
        return Action::make('applications')
            ->label('"Geschikt voor" bevestigen')
            ->icon(Heroicon::OutlinedCheckBadge)
            ->color(fn (Product $record) => collect($record->applications ?? [])->contains(fn ($a) => $a['status'] === 'proposed') ? 'warning' : 'gray')
            ->modalDescription('Aangevinkt = bevestigd en zichtbaar in de webshop als "Geschikt voor" (na publiceren). Niet aangevinkt = afgewezen; dat voorstel komt niet terug.')
            ->fillForm(fn (Product $record) => ['confirmed' => collect($record->applications ?? [])->filter(fn ($a) => $a['status'] !== 'rejected')->keys()->all()])
            ->schema(fn (Product $record) => [
                CheckboxList::make('confirmed')
                    ->hiddenLabel()
                    ->options(ApplicationAdvisor::APPLICATIONS)
                    ->descriptions(collect($record->applications ?? [])->map(fn ($a) => ($a['status'] === 'proposed' ? 'Voorstel: ' : '').$a['reason'])->all()),
            ])
            ->action(fn (Product $record, array $data) => app(ApplicationAdvisor::class)->decide($record, $data['confirmed'] ?? []));
    }

    public static function getPages(): array
    {
        return [
            'index' => ListProducts::route('/'),
            'view' => ViewProduct::route('/{record}'),
            'edit' => EditProduct::route('/{record}/edit'),
        ];
    }
}
