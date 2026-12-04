<?php

namespace App\Filament\Resources\KickBacks;

use App\Filament\Resources\Bids\BidResource;
use App\Filament\Resources\KickBacks\Pages\ListKickBacks;
use App\Models\BidLine;
use App\Models\Supplier;
use App\Pricing\KickBackExport;
use BackedEnum;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use UnitEnum;

/** Phase 5e: ordered bid lines and the kick-back to claim per supplier, per month. */
class KickBackResource extends Resource
{
    protected static ?string $model = BidLine::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBanknotes;

    protected static string|UnitEnum|null $navigationGroup = 'Leveranciers';

    protected static ?int $navigationSort = 16;

    protected static ?string $modelLabel = 'kick-back';

    protected static ?string $pluralModelLabel = 'kick-back';

    protected static ?string $navigationLabel = 'Kick-back';

    protected static ?string $slug = 'kick-back';

    public static function canCreate(): bool
    {
        return false;
    }

    private static function euro(?float $value): ?string
    {
        return $value === null ? null : '€ '.number_format($value, 2, ',', '.');
    }

    public static function table(Table $table): Table
    {
        return $table
            // Filament passes the query only to a parameter named $query.
            ->modifyQueryUsing(fn (Builder $query) => $query->where('quantity_ordered', '>', 0)->with(['bid.supplier:id,name', 'product:id,name,sku']))
            ->defaultSort('ordered_at', 'desc')
            ->columns([
                TextColumn::make('bid.supplier.name')->label('Leverancier'),
                TextColumn::make('ordered_at')->label('Besteld')->date('d-m-Y')->sortable(),
                TextColumn::make('bid.number')->label('Quote')
                    ->url(fn (BidLine $record) => BidResource::getUrl('edit', ['record' => $record->bid_id]))
                    ->description(fn (BidLine $record) => $record->bid->end_customer),
                TextColumn::make('article')->label('Artikel')->state(fn (BidLine $record) => $record->product?->name ?? $record->mpn)->limit(35),
                TextColumn::make('quantity_ordered')->label('Aantal')->alignEnd(),
                TextColumn::make('distributor_price')->label('Distributie')->alignEnd()
                    ->formatStateUsing(fn ($state) => self::euro((float) $state))
                    ->placeholder('onbekend')
                    ->tooltip(fn (BidLine $record) => $record->distributor_price === null ? 'Vul de normale prijs in bij de bid; anders is de kick-back niet te berekenen.' : null),
                TextColumn::make('unit_price')->label('Bid')->alignEnd()->formatStateUsing(fn ($state) => self::euro((float) $state)),
                TextColumn::make('kickback')->label('Kick-back')->alignEnd()
                    ->state(fn (BidLine $record) => self::euro($record->kickBackTotal()))
                    ->description(fn (BidLine $record) => $record->kickBack() !== null ? self::euro($record->kickBack()).' p.st.' : null)
                    ->color(fn (BidLine $record) => ($record->kickBack() ?? 0) > 0 ? 'success' : 'gray'),
                TextColumn::make('claimed_at')->label('Geclaimd')->date('d-m-Y')->description(fn (BidLine $record) => $record->claim_reference)->placeholder('open'),
            ])
            ->filters([
                TernaryFilter::make('claimed')
                    ->label('Geclaimd')
                    ->placeholder('Alle')
                    ->trueLabel('Geclaimd')
                    ->falseLabel('Nog te claimen')
                    ->default(false)
                    ->queries(true: fn (Builder $query) => $query->whereNotNull('claimed_at'), false: fn (Builder $query) => $query->whereNull('claimed_at')),
                SelectFilter::make('supplier')
                    ->label('Leverancier')
                    ->options(fn () => Supplier::query()->orderBy('name')->pluck('name', 'id'))
                    ->query(fn (Builder $query, array $data) => filled($data['value'] ?? null) ? $query->whereHas('bid', fn ($b) => $b->where('supplier_id', $data['value'])) : $query),
                Filter::make('month')
                    ->label('Maand')
                    ->schema([TextInput::make('month')->label('Besteld in maand')->type('month')])
                    ->query(fn (Builder $query, array $data) => filled($data['month'] ?? null)
                        ? $query->whereBetween('ordered_at', [$data['month'].'-01', date('Y-m-t', strtotime($data['month'].'-01'))])
                        : $query),
            ])
            ->toolbarActions([
                BulkAction::make('export')
                    ->label('Excel downloaden')
                    ->icon(Heroicon::OutlinedArrowDownTray)
                    ->action(function (Collection $records) {
                        $path = app(KickBackExport::class)->write($records->load('bid.supplier', 'product'));

                        return response()->download($path, 'kick-back-'.now()->format('Y-m-d').'.xlsx')->deleteFileAfterSend();
                    }),
                BulkAction::make('mark_claimed')
                    ->label('Als geclaimd markeren')
                    ->icon(Heroicon::OutlinedCheckBadge)
                    ->color('success')
                    ->schema([TextInput::make('reference')->label('Referentie van de claim')->placeholder('bijv. claim ALSO november 2026')->maxLength(100)])
                    ->action(function (Collection $records, array $data) {
                        $open = $records->whereNull('claimed_at');
                        BidLine::whereKey($open->modelKeys())->update(['claimed_at' => now(), 'claim_reference' => $data['reference'] ?? null]);
                        Notification::make()->title($open->count().' regels als geclaimd gemarkeerd')->success()->send();
                    })
                    ->deselectRecordsAfterCompletion(),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => ListKickBacks::route('/')];
    }
}
