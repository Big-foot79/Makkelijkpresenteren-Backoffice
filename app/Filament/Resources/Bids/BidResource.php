<?php

namespace App\Filament\Resources\Bids;

use App\Filament\Resources\Bids\Pages\CreateBid;
use App\Filament\Resources\Bids\Pages\EditBid;
use App\Filament\Resources\Bids\Pages\ListBids;
use App\Models\Bid;
use App\Models\BidLine;
use App\Models\Product;
use App\Models\Supplier;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

/** Phase 5: project bids per end customer. */
class BidResource extends Resource
{
    protected static ?string $model = Bid::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedReceiptPercent;

    protected static string|UnitEnum|null $navigationGroup = 'Leveranciers';

    protected static ?int $navigationSort = 15;

    protected static ?string $modelLabel = 'bid';

    protected static ?string $pluralModelLabel = 'bids';

    protected static ?string $navigationLabel = 'Bids';

    protected static ?string $slug = 'bids';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Bid')
                ->columns(3)
                ->schema([
                    TextInput::make('number')->label('Quotenummer')->placeholder('QT-…')->maxLength(100),
                    Select::make('supplier_id')->label('Leverancier')
                        ->options(fn () => Supplier::query()->orderBy('name')->pluck('name', 'id'))
                        ->helperText('Bij wie je tegen de bidprijs bestelt.'),
                    TextInput::make('brand')->label('Fabrikant')->placeholder('iiyama')->maxLength(100),
                    TextInput::make('end_customer')->label('Eindklant')->required()->maxLength(255)->columnSpan(2),
                    DatePicker::make('valid_until')->label('Geldig tot')->native(false)->displayFormat('d-m-Y'),
                    Toggle::make('single_delivery')->label('In één keer afnemen (geen deelleveringen)')->default(true)->columnSpan(2),
                    Select::make('status')->label('Status')->options(Bid::STATUSES)->default('active')->required(),
                    TextInput::make('woo_order_number')->label('Webshoporder')->maxLength(50),
                    Textarea::make('conditions')->label('Voorwaarden')->rows(2)->columnSpan(2)
                        ->placeholder('Bijv.: aantallen zijn minimumaantallen; kick-back maandelijks claimen.'),
                    Textarea::make('note')->label('Notitie')->rows(2)->columnSpanFull(),
                ]),
            Section::make('Artikelen')
                ->schema([
                    Repeater::make('lines')
                        ->hiddenLabel()
                        ->relationship()
                        ->columns(6)
                        ->defaultItems(1)
                        ->addActionLabel('Artikel toevoegen')
                        ->schema([
                            Select::make('product_id')->label('Product')->columnSpan(2)
                                ->searchable()
                                ->getSearchResultsUsing(fn (string $search) => Product::query()
                                    ->where(fn ($q) => $q->where('name', 'like', "%{$search}%")->orWhere('sku', $search)->orWhere('ean', $search))
                                    ->limit(30)->pluck('name', 'id'))
                                ->getOptionLabelUsing(fn ($value) => Product::find($value)?->name)
                                ->helperText('Leeg laten: wordt gekoppeld op EAN of artikelnummer.'),
                            TextInput::make('ean')->label('EAN')->maxLength(14),
                            TextInput::make('mpn')->label('Artikelnr. fabrikant')->maxLength(100),
                            TextInput::make('min_quantity')->label('Min. aantal')->numeric()->minValue(1)->default(1)->required(),
                            TextInput::make('unit_price')->label('Bidprijs excl. btw')->numeric()->prefix('€')->required(),
                            TextInput::make('description')->label('Omschrijving')->columnSpan(4),
                            TextInput::make('distributor_price')->label('Normale prijs leverancier')->numeric()->prefix('€')
                                ->helperText('Vult zichzelf uit de leveranciersdata; basis voor de kick-back.'),
                            TextInput::make('quantity_ordered')->label('Besteld')->numeric()->minValue(0),
                        ]),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('valid_until')
            // Filament passes the query only to a parameter named $query.
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['supplier:id,name', 'lines'])->withCount('lines'))
            ->columns([
                TextColumn::make('number')->label('Quote')->searchable()->placeholder('—'),
                TextColumn::make('end_customer')->label('Eindklant')->searchable()->limit(40),
                TextColumn::make('articles')->label('Artikelen')
                    ->state(fn (Bid $record) => $record->lines->map(fn (BidLine $l) => ($l->product?->name ?? $l->description ?? $l->mpn ?? $l->ean).' ('.$l->min_quantity.'× € '.number_format((float) $l->unit_price, 2, ',', '.').')')->all())
                    ->listWithLineBreaks()->limitList(3),
                TextColumn::make('supplier.name')->label('Leverancier')->placeholder('—'),
                TextColumn::make('valid_until')->label('Geldig tot')->date('d-m-Y')->sortable()
                    ->color(fn (Bid $record) => $record->status === 'active' && $record->valid_until?->lt(today()->addDays(14)) ? 'warning' : null),
                TextColumn::make('status')->label('Status')->badge()
                    ->formatStateUsing(fn (string $state) => Bid::STATUSES[$state] ?? $state)
                    ->color(fn (string $state) => ['active' => 'success', 'ordered' => 'info'][$state] ?? 'gray'),
            ])
            ->filters([
                SelectFilter::make('status')->label('Status')->options(Bid::STATUSES)->default('active'),
                SelectFilter::make('supplier_id')->label('Leverancier')->options(fn () => Supplier::query()->orderBy('name')->pluck('name', 'id')),
            ])
            ->recordActions([BidActions::ordered(), EditAction::make()]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListBids::route('/'),
            'create' => CreateBid::route('/nieuw'),
            'edit' => EditBid::route('/{record}/bewerken'),
        ];
    }
}
