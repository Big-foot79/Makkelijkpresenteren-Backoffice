<?php

namespace App\Filament\Resources\TextTemplates;

use App\Enrichment\AiWriter;
use App\Filament\Resources\TextTemplates\Pages\ManageTextTemplates;
use App\Models\TextTemplate;
use App\Models\WooCategory;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Table;
use UnitEnum;

/** The structure of product descriptions per category, used by the AI. */
class TextTemplateResource extends Resource
{
    protected static ?string $model = TextTemplate::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedQueueList;

    protected static string|UnitEnum|null $navigationGroup = 'Webshop';

    protected static ?int $navigationSort = 31;

    protected static ?string $modelLabel = 'tekstopbouw';

    protected static ?string $pluralModelLabel = 'tekstopbouw';

    protected static ?string $navigationLabel = 'Tekstopbouw';

    protected static ?string $slug = 'tekstopbouw';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')->label('Productgroep')->required()->maxLength(100),
            Select::make('category_ids')
                ->label('Categorieën in de webshop')
                ->multiple()
                ->searchable()
                ->options(fn () => WooCategory::query()->orderBy('path')->get()->mapWithKeys(fn (WooCategory $c) => [$c->woo_id => $c->path ?: $c->name]))
                ->helperText('Subcategorieën horen er vanzelf bij. Past een product in meer sjablonen, dan wint de diepste categorie.'),
            TagsInput::make('keywords')
                ->label('Woorden in de categorie (reserve)')
                ->helperText('Voor producten die nog geen webshopcategorie hebben: zoekt in de categorie van Icecat en van de distributeur. Het eerste sjabloon in de lijst met een passend woord wint.'),
            Textarea::make('structure')
                ->label('Opbouw van de omschrijving')
                ->required()
                ->rows(9)
                ->default(trim(preg_replace('/^ +/m', '', AiWriter::DEFAULT_STRUCTURE)))
                ->helperText('Eén regel per onderdeel: de kop (<h2> of <h3>) en wat eronder komt. De AI houdt deze volgorde aan.'),
            Textarea::make('instructions')
                ->label('Extra instructies voor deze groep')
                ->rows(3)
                ->placeholder('Bijv.: noem altijd of het scherm geschikt is voor portretopstelling.'),
            Toggle::make('is_active')->label('Actief')->default(true),
        ])->columns(1);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->reorderable('sort')
            ->defaultSort('sort')
            ->paginated(false)
            ->description('De AI schrijft omschrijvingen volgens het sjabloon van de productgroep. Past er geen, dan de standaardopbouw: Productbeschrijving, Belangrijkste kenmerken, Technische toelichting. De volgorde telt bij de reservewoorden.')
            ->columns([
                TextColumn::make('name')->label('Productgroep')->searchable(),
                TextColumn::make('categories')
                    ->label('Categorieën')
                    ->state(fn (TextTemplate $record) => $record->categoryPaths()->all())
                    ->badge()
                    ->placeholder('Nog niet gekoppeld'),
                TextColumn::make('keywords')->label('Reservewoorden')->badge()->separator(',')->limitList(4)->toggleable(),
                TextColumn::make('structure')
                    ->label('Koppen')
                    ->state(fn (TextTemplate $record) => preg_match_all('/<h[23]>(.*?)<\/h[23]>/i', $record->structure, $m) ? implode(' · ', $m[1]) : null),
                ToggleColumn::make('is_active')->label('Actief'),
            ])
            ->recordActions([EditAction::make(), DeleteAction::make()]);
    }

    public static function getPages(): array
    {
        return ['index' => ManageTextTemplates::route('/')];
    }
}
