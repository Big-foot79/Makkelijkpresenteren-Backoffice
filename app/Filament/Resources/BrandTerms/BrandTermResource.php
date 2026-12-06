<?php

namespace App\Filament\Resources\BrandTerms;

use App\Filament\Resources\BrandTerms\Pages\ManageBrandTerms;
use App\Models\BrandTerm;
use App\Models\FavoriteBrand;
use App\Models\Supplier;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use UnitEnum;

/** Per brand: the usual discount on the advice price (expected purchase, margin) and the manufacturer's website (AI texts). */
class BrandTermResource extends Resource
{
    protected static ?string $model = BrandTerm::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedReceiptPercent;

    protected static string|UnitEnum|null $navigationGroup = 'Leveranciers';

    protected static ?int $navigationSort = 40;

    protected static ?string $modelLabel = 'merkafspraak';

    protected static ?string $pluralModelLabel = 'merkafspraken';

    protected static ?string $navigationLabel = 'Merkafspraken';

    protected static ?string $recordTitleAttribute = 'brand';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Select::make('brand')
                ->label('Merk')
                ->required()
                ->searchable()
                ->getSearchResultsUsing(fn (string $search) => FavoriteBrand::brandOptions($search))
                ->getOptionLabelUsing(fn ($value) => $value)
                ->options(fn () => FavoriteBrand::brandOptions())
                ->unique(ignoreRecord: true),
            TextInput::make('discount_percent')
                ->label('Gebruikelijke korting op de adviesprijs')
                ->numeric()
                ->suffix('%')
                ->minValue(0)
                ->maxValue(90)
                ->default(0)
                ->required()
                ->helperText('Verwachte inkoop = adviesprijs × (1 − korting). De adviesprijs komt uit een ingelezen prijslijst of van TD Synnex.'),
            Select::make('supplier_id')
                ->label('Inkoop via')
                ->relationship('supplier', 'name')
                ->placeholder('Elke distributeur')
                ->helperText('Bijv. Sony via TD Synnex.'),
            Select::make('bid_source')
                ->label('Bidprijzen komen')
                ->options(BrandTerm::BID_SOURCES)
                ->placeholder('Geen bids')
                ->live(),
            Section::make('Bidaanvragen')
                ->description('Bij een betaalde webshoporder met dit merk zet de backoffice een bidaanvraag klaar. Versturen gebeurt pas na akkoord, vanuit de mailbox van de backoffice.')
                ->visible(fn ($get) => $get('bid_source') === 'mail')
                ->columns(2)
                ->schema([
                    TextInput::make('bid_email')->label('Aanvragen naar')->email()->placeholder('bids@fabrikant.nl'),
                    TextInput::make('bid_cc')->label('Cc')->email(),
                    TextInput::make('bid_min_quantity')->label('Vanaf aantal stuks')->numeric()->minValue(1)
                        ->placeholder('Elke order')
                        ->helperText('Leeg: elke order. Anders pas vanaf dit aantal (alle regels van dit merk samen).'),
                    Select::make('bid_suppliers')->label('Voorkeursleveranciers')->multiple()
                        ->options(fn () => Supplier::query()->orderBy('name')->pluck('name', 'id'))
                        ->placeholder('ALSO, dan TD Synnex')
                        ->helperText('In volgorde van voorkeur. De eerste die alles op voorraad heeft, komt in de aanvraag.'),
                ]),
            TagsInput::make('website_domains')
                ->label('Fabrikantwebsite(s)')
                ->placeholder('bijv. pro.sony')
                ->helperText('Alleen op deze website(s) zoekt de backoffice de productpagina voor de AI-teksten. Leeg = niet zoeken.'),
            Textarea::make('note')->label('Notitie')->rows(2),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('brand')
            ->paginated(false)
            ->columns([
                TextColumn::make('brand')->label('Merk')->searchable()->sortable(),
                TextColumn::make('discount_percent')
                    ->label('Korting op adviesprijs')
                    ->formatStateUsing(fn ($state) => rtrim(rtrim(number_format((float) $state, 2, ',', ''), '0'), ',').'%')
                    ->sortable(),
                TextColumn::make('supplier.name')->label('Inkoop via')->placeholder('elke distributeur'),
                TextColumn::make('bid_source')
                    ->label('Bids')
                    ->formatStateUsing(fn (?string $state) => BrandTerm::BID_SOURCES[$state] ?? $state)
                    ->placeholder('—'),
                TextColumn::make('website_domains')->label('Website')->badge()->placeholder('—'),
                TextColumn::make('note')->label('Notitie')->limit(60)->placeholder('—')->toggleable(),
            ])
            ->recordActions([
                EditAction::make(),
                DeleteAction::make(),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageBrandTerms::route('/'),
        ];
    }
}
