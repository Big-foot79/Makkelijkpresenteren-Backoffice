<?php

namespace App\Filament\Resources\BidRequests;

use App\Filament\Resources\BidRequests\Pages\ListBidRequests;
use App\Models\BidRequest;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use UnitEnum;

/** Phase 5d: bid requests to manufacturers, per webshop order. */
class BidRequestResource extends Resource
{
    protected static ?string $model = BidRequest::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedPaperAirplane;

    protected static string|UnitEnum|null $navigationGroup = 'Leveranciers';

    protected static ?int $navigationSort = 14;

    protected static ?string $modelLabel = 'bidaanvraag';

    protected static ?string $pluralModelLabel = 'bidaanvragen';

    protected static ?string $navigationLabel = 'Bidaanvragen';

    protected static ?string $slug = 'bidaanvragen';

    public static function getNavigationBadge(): ?string
    {
        $draft = BidRequest::query()->where('status', 'draft')->count();

        return $draft > 0 ? (string) $draft : null;
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('order_number')->label('Order')->searchable(),
                TextColumn::make('end_customer')->label('Eindklant')->searchable()->limit(40),
                TextColumn::make('brand')->label('Merk'),
                TextColumn::make('articles')->label('Artikelen')
                    ->state(fn (BidRequest $r) => collect($r->lines)->map(fn ($l) => "{$l['quantity']} × {$l['name']}")->all())
                    ->listWithLineBreaks()->limitList(3),
                TextColumn::make('supplier.name')->label('Via')->description(fn (BidRequest $r) => $r->supplier_reason)->placeholder('—'),
                TextColumn::make('status')->label('Status')->badge()
                    ->formatStateUsing(fn (string $state) => BidRequest::STATUSES[$state] ?? $state)
                    ->color(fn (string $state) => ['draft' => 'warning', 'sent' => 'info', 'received' => 'success'][$state] ?? 'gray'),
                TextColumn::make('sent_at')->label('Verstuurd')->dateTime('d-m-Y H:i', 'Europe/Amsterdam')->placeholder('—'),
            ])
            ->filters([SelectFilter::make('status')->label('Status')->options(BidRequest::STATUSES)])
            ->recordActions([BidRequestActions::send(), BidRequestActions::skip()]);
    }

    public static function getPages(): array
    {
        return ['index' => ListBidRequests::route('/')];
    }
}
