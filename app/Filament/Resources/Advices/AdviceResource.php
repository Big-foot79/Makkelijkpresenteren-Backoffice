<?php

namespace App\Filament\Resources\Advices;

use App\Enrichment\AiClient;
use App\Enrichment\ApplicationAdvisor;
use App\Filament\Resources\Advices\Pages\ManageAdvices;
use App\Models\Advice;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\HtmlString;
use UnitEnum;

/** "Ons advies": our own advice per series and purpose, shown as its own block on the product page. */
class AdviceResource extends Resource
{
    protected static ?string $model = Advice::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChatBubbleLeftRight;

    protected static string|UnitEnum|null $navigationGroup = 'Webshop';

    protected static ?int $navigationSort = 23;

    protected static ?string $modelLabel = 'advies';

    protected static ?string $pluralModelLabel = 'ons advies';

    protected static ?string $navigationLabel = 'Ons advies';

    protected static ?string $slug = 'ons-advies';

    /** The form fields, also used on the product screen for a new advice. */
    public static function fields(): array
    {
        return [
            TextInput::make('title')
                ->label('Naam (intern)')
                ->required()
                ->maxLength(150)
                ->placeholder('Bijv. iiyama LH-serie voor signage'),
            Select::make('application')
                ->label('Doel')
                ->options(ApplicationAdvisor::APPLICATIONS)
                ->placeholder('Algemeen')
                ->helperText('De kop in de shop wordt dan "Ons advies voor digital signage".'),
            Textarea::make('body')
                ->label('Advies')
                ->required()
                ->rows(8)
                ->formatStateUsing(fn (?string $state) => Advice::toText($state))
                ->dehydrateStateUsing(fn (?string $state) => Advice::toHtml($state))
                ->helperText(new HtmlString('In je eigen woorden, zoals je het een klant zou vertellen. Lege regel = nieuwe alinea, "- " = opsomming. Inspreken kan ook (Windows: Win+H, Mac: tweemaal Fn).<br>Hulpvragen:<br>· '.implode('<br>· ', array_map('e', Advice::QUESTIONS))))
                ->hintAction(self::proofreadAction()),
            TextInput::make('author_name')->label('Advies van')->default(fn () => auth()->user()?->name)->maxLength(100),
            TextInput::make('author_role')->label('Functie of bedrijf')->default('Pro-Vision AV')->maxLength(100),
        ];
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            ...self::fields(),
            Select::make('products')
                ->label('Producten')
                ->multiple()
                ->searchable()
                ->relationship('products', 'name')
                ->helperText('Eén advies voor een hele serie kan. Meer producten tegelijk koppelen: in Producten filteren, selecteren en "Advies koppelen".')
                // Products that gain or lose this advice get new content: concept, published with the rest.
                ->saveRelationshipsUsing(function (Advice $record, ?array $state) {
                    $before = $record->products()->pluck('products.id')->all();
                    $record->products()->sync($state ?? []);
                    Advice::touchProducts(array_merge(array_diff($before, $state ?? []), array_diff($state ?? [], $before)));
                }),
        ])->columns(1);
    }

    /** Spelling and grammar only. The AI adds nothing and changes no meaning: the advice stays ours. */
    public static function proofreadAction(): Action
    {
        return Action::make('proofread')
            ->label('Taal nakijken')
            ->icon(Heroicon::OutlinedLanguage)
            ->visible(fn () => AiClient::configured())
            ->action(function (Textarea $component) {
                $corrected = self::proofread((string) $component->getState());

                if ($corrected !== null) {
                    $component->state($corrected);
                    Notification::make()->title('Taal nagekeken')->body('Lees het even na voor je opslaat.')->success()->send();
                }
            });
    }

    /** The text with only spelling, punctuation and grammar fixed; null when there is nothing to fix or no answer. */
    public static function proofread(string $text): ?string
    {
        $text = trim($text);

        if ($text === '') {
            return null;
        }

        $answer = app(AiClient::class)->json(
            'Je bent corrector. Verbeter in de tekst alleen spelling, interpunctie en lopende zinnen. Voeg niets toe, '
            .'haal niets weg, verander de toon, de woordkeus en de inhoud niet, en maak het niet formeler of '
            .'enthousiaster. Houd de regels en lege regels zoals ze zijn. Antwoord met alleen JSON: {"text": "..."}.',
            $text,
            2000,
        );

        return filled($answer['text'] ?? null) ? trim(strip_tags($answer['text'])) : null;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('updated_at', 'desc')
            ->description('Het advies is van jullie zelf, niet van de AI: waarom je een product aanraadt voor een doel, en waarvoor juist niet. In de shop staat het als eigen blok met naam. Het meest specifieke advies (de minste producten) staat bovenaan.')
            ->columns([
                TextColumn::make('title')->label('Naam')->searchable()->description(fn (Advice $record) => str(strip_tags($record->body))->limit(90)),
                TextColumn::make('application')->label('Doel')->badge()->formatStateUsing(fn (?string $state) => ApplicationAdvisor::APPLICATIONS[$state] ?? $state)->placeholder('Algemeen'),
                TextColumn::make('products_count')->label('Producten')->counts('products')->sortable(),
                TextColumn::make('author_name')->label('Van')->placeholder('—'),
                TextColumn::make('updated_at')->label('Bijgewerkt')->since()->sortable(),
            ])
            ->filters([
                SelectFilter::make('application')->label('Doel')->options(ApplicationAdvisor::APPLICATIONS),
            ])
            ->recordActions([EditAction::make()->modalWidth('3xl'), DeleteAction::make()]);
    }

    public static function getPages(): array
    {
        return ['index' => ManageAdvices::route('/')];
    }
}
