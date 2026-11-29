<?php

namespace App\Filament\Resources\ContentFindings;

use App\Enrichment\AiClient;
use App\Filament\Resources\ContentFindings\Pages\ListContentFindings;
use App\Filament\Resources\Products\ProductResource;
use App\Jobs\WriteProductTexts;
use App\Models\ContentFinding;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use UnitEnum;

/** What the content check found in the product texts. */
class ContentFindingResource extends Resource
{
    protected static ?string $model = ContentFinding::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentMagnifyingGlass;

    protected static string|UnitEnum|null $navigationGroup = 'Webshop';

    protected static ?int $navigationSort = 25;

    protected static ?string $modelLabel = 'bevinding';

    protected static ?string $pluralModelLabel = 'inhoudscontrole';

    protected static ?string $navigationLabel = 'Inhoudscontrole';

    protected static ?string $slug = 'inhoudscontrole';

    public static function getNavigationBadge(): ?string
    {
        $high = ContentFinding::query()->open()->where('severity', 'high')->count();

        return $high > 0 ? (string) $high : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'danger';
    }

    public static function table(Table $table): Table
    {
        return $table
            // Highest severity first.
            // Filament passes the query only to a parameter named $query.
            ->modifyQueryUsing(fn (Builder $query) => $query->with('product:id,name,brand,sku,woo_id')
                ->orderByRaw("case severity when 'high' then 1 when 'medium' then 2 else 3 end")->orderBy('product_id'))
            ->columns([
                TextColumn::make('severity')
                    ->label('Ernst')
                    ->badge()
                    ->formatStateUsing(fn (string $state) => ContentFinding::SEVERITIES[$state] ?? $state)
                    ->color(fn (string $state) => ['high' => 'danger', 'medium' => 'warning'][$state] ?? 'gray'),
                TextColumn::make('product.name')
                    ->label('Product')
                    ->description(fn (ContentFinding $record) => collect([$record->product?->brand, $record->product?->sku])->filter()->implode(' · '))
                    ->limit(60)
                    ->url(fn (ContentFinding $record) => ProductResource::getUrl('view', ['record' => $record->product_id]))
                    ->searchable(),
                TextColumn::make('type')->label('Soort')->formatStateUsing(fn (string $state) => ContentFinding::TYPES[$state] ?? $state),
                TextColumn::make('detail')->label('Wat')->wrap(),
                TextColumn::make('field')
                    ->label('Veld')
                    ->formatStateUsing(fn (?string $state) => ['description' => 'Omschrijving', 'short_description' => 'Korte omschrijving', 'seo_title' => 'SEO-titel', 'seo_description' => 'Metabeschrijving', 'focus_keyword' => 'Focus keyphrase'][$state] ?? $state)
                    ->toggleable(),
            ])
            ->filters([
                SelectFilter::make('severity')->label('Ernst')->options(ContentFinding::SEVERITIES)->default('high'),
                SelectFilter::make('type')->label('Soort')->options(ContentFinding::TYPES),
                TernaryFilter::make('ignored')
                    ->label('Genegeerd')
                    ->placeholder('Alleen open')
                    ->trueLabel('Alleen genegeerd')
                    ->falseLabel('Alle')
                    ->queries(
                        true: fn (Builder $query) => $query->whereNotNull('ignored_at'),
                        false: fn (Builder $query) => $query,
                        blank: fn (Builder $query) => $query->whereNull('ignored_at'),
                    ),
            ])
            ->recordActions([
                Action::make('ignore')
                    ->label('Negeren')
                    ->icon(Heroicon::OutlinedEyeSlash)
                    ->color('gray')
                    ->visible(fn (ContentFinding $record) => $record->ignored_at === null)
                    ->action(fn (ContentFinding $record) => $record->update(['ignored_at' => now(), 'ignored_by_user_id' => auth()->id()])),
            ])
            ->toolbarActions([
                BulkAction::make('rewrite')
                    ->label('Teksten herschrijven met AI')
                    ->icon(Heroicon::OutlinedPencilSquare)
                    ->visible(fn () => AiClient::configured())
                    ->requiresConfirmation()
                    ->modalDescription('De teksten van de producten van de geselecteerde bevindingen worden opnieuw geschreven, als concept. Er gaat niets naar de webshop tot je publiceert.')
                    ->action(function (Collection $records) {
                        $ids = $records->pluck('product_id')->unique()->values();
                        $ids->each(fn ($id) => WriteProductTexts::dispatch($id));
                        Notification::make()->title("{$ids->count()} producten worden herschreven")->body('Volg de voortgang onder Werk → Runs.')->success()->send();
                    })
                    ->deselectRecordsAfterCompletion(),
                BulkAction::make('ignore')
                    ->label('Negeren')
                    ->icon(Heroicon::OutlinedEyeSlash)
                    ->color('gray')
                    ->action(fn (Collection $records) => ContentFinding::query()->whereKey($records->modelKeys())->update(['ignored_at' => now(), 'ignored_by_user_id' => auth()->id()]))
                    ->deselectRecordsAfterCompletion(),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => ListContentFindings::route('/')];
    }
}
