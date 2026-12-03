<?php

namespace App\Filament\Resources\Products\RelationManagers;

use App\Filament\Resources\Products\ProductResource;
use App\Models\MountSuggestion;
use App\Models\Product;
use Filament\Actions\Action;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** Mount advice for a display: accept (becomes an upsell in the shop) or reject. */
class MountSuggestionsRelationManager extends RelationManager
{
    protected static string $relationship = 'mountSuggestions';

    protected static ?string $title = 'Montage-advies';

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return $ownerRecord instanceof Product && $ownerRecord->mountSuggestions()->exists();
    }

    public function isReadOnly(): bool
    {
        return false;
    }

    public function table(Table $table): Table
    {
        return $table
            ->description('Beugels, standaards en trolleys uit de backoffice die passen op VESA, gewicht en schermgrootte. Geaccepteerde komen bij het publiceren als gerelateerde producten (upsells) in de shop.')
            ->modifyQueryUsing(fn (Builder $query) => $query->with('mount:id,name,brand,sku,webshop_price,woo_id')->orderByRaw("case status when 'accepted' then 1 when 'proposed' then 2 else 3 end")->orderByDesc('score'))
            ->paginated(false)
            ->columns([
                TextColumn::make('mount.name')
                    ->label('Beugel / standaard')
                    ->description(fn (MountSuggestion $record) => collect([$record->mount?->brand, $record->mount?->sku])->filter()->implode(' · '))
                    ->url(fn (MountSuggestion $record) => ProductResource::getUrl('view', ['record' => $record->mount_id]))
                    ->limit(60),
                TextColumn::make('reason')->label('Waarom het past')->wrap(),
                TextColumn::make('mount.webshop_price')->label('Prijs')->money('EUR', locale: 'nl')->placeholder('—'),
                TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->formatStateUsing(fn (string $state) => MountSuggestion::STATUSES[$state] ?? $state)
                    ->color(fn (string $state) => ['accepted' => 'success', 'rejected' => 'gray'][$state] ?? 'warning'),
            ])
            ->recordActions([
                Action::make('accept')
                    ->label('Accepteren')
                    ->icon(Heroicon::OutlinedCheck)
                    ->color('success')
                    ->visible(fn (MountSuggestion $record) => $record->status !== 'accepted')
                    ->action(fn (MountSuggestion $record) => self::decide($record, true)),
                Action::make('reject')
                    ->label('Afwijzen')
                    ->icon(Heroicon::OutlinedXMark)
                    ->color('gray')
                    ->visible(fn (MountSuggestion $record) => $record->status !== 'rejected')
                    ->action(fn (MountSuggestion $record) => self::decide($record, false)),
            ]);
    }

    /** The decision also updates the display's upsells (its content then becomes a concept). */
    public static function decide(MountSuggestion $suggestion, bool $accept): void
    {
        $suggestion->update(['status' => $accept ? 'accepted' : 'rejected']);

        $display = $suggestion->display;
        $ids = collect($display->upsell_ids ?? [])->map(fn ($id) => (int) $id);
        $ids = $accept ? $ids->push($suggestion->mount_id)->unique() : $ids->reject(fn ($id) => $id === $suggestion->mount_id);

        $display->update(['upsell_ids' => $ids->values()->all()]);
    }
}
