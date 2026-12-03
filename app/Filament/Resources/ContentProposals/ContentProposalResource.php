<?php

namespace App\Filament\Resources\ContentProposals;

use App\Enrichment\SeoCheck;
use App\Filament\Resources\ContentProposals\Pages\ListContentProposals;
use App\Filament\Resources\Products\ProductResource;
use App\Models\ContentProposal;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\HtmlString;
use UnitEnum;

/** AI texts next to the current text: take over or leave. Nothing changes until someone decides. */
class ContentProposalResource extends Resource
{
    protected static ?string $model = ContentProposal::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedSparkles;

    protected static string|UnitEnum|null $navigationGroup = 'Webshop';

    protected static ?int $navigationSort = 24;

    protected static ?string $modelLabel = 'AI-voorstel';

    protected static ?string $pluralModelLabel = 'AI-voorstellen';

    protected static ?string $navigationLabel = 'AI-voorstellen';

    protected static ?string $slug = 'ai-voorstellen';

    public static function getNavigationBadge(): ?string
    {
        $open = ContentProposal::query()->open()->count();

        return $open > 0 ? (string) $open : null;
    }

    /** Old and new side by side. The description is shown as it will look; other fields as plain text with a length. */
    public static function compare(ContentProposal $proposal): HtmlString
    {
        $render = function (?string $value) use ($proposal) {
            if (blank($value)) {
                return '<em style="opacity:.6">leeg</em>';
            }

            return in_array($proposal->field, ['description', 'short_description'], true)
                ? '<div class="prose prose-sm max-w-none dark:prose-invert">'.$value.'</div>'
                : e($value).'<div style="opacity:.6;font-size:.8em;margin-top:.25rem">'.mb_strlen($value).' tekens</div>';
        };

        $label = e(ContentProposal::FIELDS[$proposal->field] ?? $proposal->field);
        $seo = '';

        if (in_array($proposal->field, SeoCheck::FIELDS, true) && $proposal->product) {
            $now = app(SeoCheck::class)->evaluate($proposal->product)['score'];
            $after = app(SeoCheck::class)->evaluate($proposal->product, [$proposal->field => $proposal->proposed_value])['score'];
            $color = fn (int $s) => ['good' => '#16a34a', 'ok' => '#d97706', 'bad' => '#dc2626'][SeoCheck::rating($s)];
            $seo = '<div style="margin-bottom:.75rem">SEO-indicatie: <b style="color:'.$color($now).'">'.$now.'</b> → <b style="color:'.$color($after).'">'.$after.'</b>'
                .($after > $now ? ' (beter)' : ($after < $now ? ' (slechter)' : ' (gelijk)')).'</div>';
        }

        return new HtmlString($seo
            .'<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(260px,1fr));gap:1rem">'
            .'<div><div style="font-weight:600;margin-bottom:.5rem">'.$label.' nu</div>'.$render($proposal->current_value).'</div>'
            .'<div><div style="font-weight:600;margin-bottom:.5rem">'.$label.' voorstel</div>'.$render($proposal->proposed_value).'</div>'
            .'</div>'
        );
    }

    public static function table(Table $table): Table
    {
        return $table
            // Filament passes the query only to a parameter named $query.
            ->modifyQueryUsing(fn (Builder $query) => $query->with('product:id,name,brand,sku')->orderBy('product_id')->orderBy('field'))
            ->columns([
                TextColumn::make('product.name')
                    ->label('Product')
                    ->description(fn (ContentProposal $record) => collect([$record->product?->brand, $record->product?->sku])->filter()->implode(' · '))
                    ->limit(50)
                    ->url(fn (ContentProposal $record) => ProductResource::getUrl('view', ['record' => $record->product_id]))
                    ->searchable(),
                TextColumn::make('field')->label('Veld')->formatStateUsing(fn (string $state) => ContentProposal::FIELDS[$state] ?? $state),
                TextColumn::make('current_value')->label('Nu')->formatStateUsing(fn (?string $state) => strip_tags((string) $state))->limit(80)->wrap()->placeholder('leeg'),
                TextColumn::make('proposed_value')->label('Voorstel')->formatStateUsing(fn (?string $state) => strip_tags((string) $state))->limit(80)->wrap(),
                TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->formatStateUsing(fn (string $state) => ['proposed' => 'Open', 'accepted' => 'Overgenomen', 'rejected' => 'Laten staan'][$state] ?? $state)
                    ->color(fn (string $state) => ['proposed' => 'warning', 'accepted' => 'success'][$state] ?? 'gray'),
                TextColumn::make('created_at')->label('Gemaakt')->since()->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('status')->label('Status')->options(['proposed' => 'Open', 'accepted' => 'Overgenomen', 'rejected' => 'Laten staan'])->default('proposed'),
                SelectFilter::make('field')->label('Veld')->options(ContentProposal::FIELDS),
            ])
            ->recordActions([
                Action::make('compare')
                    ->label('Vergelijken')
                    ->icon(Heroicon::OutlinedArrowsRightLeft)
                    ->color('gray')
                    ->modalHeading(fn (ContentProposal $record) => $record->product?->name)
                    ->modalWidth('6xl')
                    ->modalContent(fn (ContentProposal $record) => self::compare($record))
                    ->modalSubmitActionLabel('Overnemen')
                    ->modalSubmitAction(fn ($action, ContentProposal $record) => $record->status === 'proposed' ? $action : false)
                    ->modalCancelActionLabel('Sluiten')
                    ->action(fn (ContentProposal $record) => self::decide(collect([$record]), true)),
                Action::make('accept')
                    ->label('Overnemen')
                    ->icon(Heroicon::OutlinedCheck)
                    ->color('success')
                    ->visible(fn (ContentProposal $record) => $record->status === 'proposed')
                    ->action(fn (ContentProposal $record) => self::decide(collect([$record]), true)),
                Action::make('reject')
                    ->label('Laten staan')
                    ->icon(Heroicon::OutlinedXMark)
                    ->color('gray')
                    ->visible(fn (ContentProposal $record) => $record->status === 'proposed')
                    ->action(fn (ContentProposal $record) => self::decide(collect([$record]), false)),
            ])
            ->toolbarActions([
                BulkAction::make('accept')
                    ->label('Overnemen')
                    ->icon(Heroicon::OutlinedCheck)
                    ->color('success')
                    ->requiresConfirmation()
                    ->modalDescription('De voorstellen vervangen de huidige tekst. Die producten worden concepten; er gaat niets naar de webshop tot je publiceert.')
                    ->action(fn (Collection $records) => self::decide($records, true))
                    ->deselectRecordsAfterCompletion(),
                BulkAction::make('reject')
                    ->label('Laten staan')
                    ->icon(Heroicon::OutlinedXMark)
                    ->color('gray')
                    ->action(fn (Collection $records) => self::decide($records, false))
                    ->deselectRecordsAfterCompletion(),
            ]);
    }

    /** @param  Collection<int, ContentProposal>  $proposals */
    public static function decide(Collection $proposals, bool $accept): void
    {
        $open = $proposals->where('status', 'proposed');
        $open->each(fn (ContentProposal $p) => $accept ? $p->accept() : $p->reject());

        Notification::make()
            ->title($accept ? "{$open->count()} voorstellen overgenomen" : "{$open->count()} voorstellen laten staan")
            ->body($accept ? 'De producten zijn concepten. Publiceer ze om ze in de webshop te zetten.' : null)
            ->success()
            ->send();
    }

    public static function getPages(): array
    {
        return ['index' => ListContentProposals::route('/')];
    }
}
