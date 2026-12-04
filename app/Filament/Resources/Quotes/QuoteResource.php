<?php

namespace App\Filament\Resources\Quotes;

use App\Filament\Resources\Quotes\Pages\CreateQuote;
use App\Filament\Resources\Quotes\Pages\EditQuote;
use App\Filament\Resources\Quotes\Pages\ListQuotes;
use App\Models\Product;
use App\Models\Quote;
use App\Models\QuoteLine;
use App\Models\Setting;
use App\Pricing\PurchasePrice;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\HtmlString;
use UnitEnum;

/** Phase 5g: quotes with an extra discount as a coupon in the shop. */
class QuoteResource extends Resource
{
    protected static ?string $model = Quote::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentText;

    protected static string|UnitEnum|null $navigationGroup = 'Webshop';

    protected static ?int $navigationSort = 5;

    protected static ?string $modelLabel = 'offerte';

    protected static ?string $pluralModelLabel = 'offertes';

    protected static ?string $navigationLabel = 'Offertes';

    protected static ?string $slug = 'offertes';

    private static function euro(?float $value): string
    {
        return $value === null ? '—' : '€ '.number_format($value, 2, ',', '.');
    }

    /** Margin line under a quote line, live while typing: shop price, purchase (bid or expected) and margin. */
    public static function lineInfo(Get $get): ?HtmlString
    {
        $product = Product::find($get('product_id'));

        if (! $product) {
            return null;
        }

        $shop = (float) ($product->sale_price ?? $product->webshop_price ?? 0);
        $price = (float) $get('quote_price');
        $purchase = QuoteLine::purchase($product, $get('../../company'));
        $margin = PurchasePrice::marginPercent($price, $purchase['price']);
        $min = (float) Setting::read('quote.min_margin', '10');
        $color = $margin === null ? '#6b7280' : ($margin < $min ? '#dc2626' : '#16a34a');

        return new HtmlString(
            'Shop '.self::euro($shop).' · inkoop '.self::euro($purchase['price']).' ('.e($purchase['source']).')'
            .' · <b style="color:'.$color.'">marge '.($margin === null ? 'onbekend' : number_format($margin, 1, ',', '.').'%').'</b>'
            .($margin !== null && $margin < $min ? ' <span style="color:#dc2626">onder de minimummarge van '.number_format($min, 0).'%</span>' : '')
            .(! $product->woo_id ? ' <span style="color:#dc2626">· staat niet in de webshop</span>' : '')
        );
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Klant')
                ->columns(3)
                ->schema([
                    TextInput::make('company')->label('Bedrijf')->maxLength(255)->live(onBlur: true),
                    TextInput::make('contact_name')->label('Contactpersoon')->maxLength(255),
                    TextInput::make('contact_email')->label('E-mail')->email()->required()->maxLength(255)
                        ->helperText('De coupon werkt alleen met dit adres bij het afrekenen.'),
                    DatePicker::make('valid_until')->label('Geldig tot')->native(false)->displayFormat('d-m-Y')->default(today()->addDays(14))->required(),
                    Textarea::make('message')->label('Bericht aan de klant')->rows(3)->columnSpan(2)
                        ->placeholder('Bijv.: Zoals besproken de schermen voor de vergaderzalen, inclusief montage.'),
                ]),
            Section::make('Producten')
                ->description('Prijzen exclusief btw, zoals in de webshop. Het verschil met de shopprijs wordt één coupon voor deze klant en deze producten.')
                ->schema([
                    Repeater::make('lines')
                        ->hiddenLabel()
                        ->relationship()
                        ->orderColumn('sort')
                        ->columns(6)
                        ->defaultItems(1)
                        ->addActionLabel('Product toevoegen')
                        ->schema([
                            Select::make('product_id')->label('Product')->columnSpan(3)->required()
                                ->searchable()
                                ->getSearchResultsUsing(fn (string $search) => Product::query()
                                    ->whereNotNull('woo_id')
                                    ->where(fn ($q) => $q->where('name', 'like', "%{$search}%")->orWhere('sku', 'like', "{$search}%")->orWhere('ean', $search))
                                    ->limit(30)->pluck('name', 'id'))
                                ->getOptionLabelUsing(fn ($value) => Product::find($value)?->name)
                                ->live()
                                ->afterStateUpdated(fn ($state, Set $set) => $set('quote_price', ($p = Product::find($state)) ? (float) ($p->sale_price ?? $p->webshop_price) : null)),
                            TextInput::make('quantity')->label('Aantal')->numeric()->minValue(1)->default(1)->required()->live(onBlur: true),
                            TextInput::make('quote_price')->label('Offerteprijs p.st.')->numeric()->prefix('€')->required()->live(onBlur: true)->columnSpan(2),
                            TextEntry::make('info')->hiddenLabel()->columnSpanFull()->state(fn (Get $get) => self::lineInfo($get)),
                        ]),
                    TextEntry::make('totals')
                        ->hiddenLabel()
                        ->state(function (Get $get) {
                            $lines = collect($get('lines') ?? [])->filter(fn ($l) => filled($l['product_id'] ?? null));
                            $products = Product::whereIn('id', $lines->pluck('product_id'))->get()->keyBy('id');
                            $shop = $lines->sum(fn ($l) => (float) ($products[$l['product_id']]->sale_price ?? $products[$l['product_id']]->webshop_price ?? 0) * (int) ($l['quantity'] ?? 0));
                            $quote = $lines->sum(fn ($l) => (float) ($l['quote_price'] ?? 0) * (int) ($l['quantity'] ?? 0));

                            return new HtmlString('Shop '.self::euro($shop).' · offerte <b>'.self::euro($quote).'</b> · coupon '.self::euro(max(0, $shop - $quote)).' (excl. btw)');
                        }),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('number')->label('Offerte')->searchable(),
                TextColumn::make('company')->label('Bedrijf')->searchable()->description(fn (Quote $r) => $r->contact_name)->placeholder('—'),
                TextColumn::make('total')->label('Bedrag')->state(fn (Quote $r) => self::euro($r->load('lines.product')->quoteTotal()))
                    ->description(fn (Quote $r) => 'korting '.self::euro($r->discount())),
                TextColumn::make('valid_until')->label('Geldig tot')->date('d-m-Y')->sortable(),
                TextColumn::make('status')->label('Status')->badge()
                    ->formatStateUsing(fn (string $state) => Quote::STATUSES[$state] ?? $state)
                    ->color(fn (string $state) => ['sent' => 'info', 'ordered' => 'success', 'draft' => 'warning'][$state] ?? 'gray')
                    ->description(fn (Quote $r) => $r->woo_order_number ? "order {$r->woo_order_number}" : null),
            ])
            ->filters([SelectFilter::make('status')->label('Status')->options(Quote::STATUSES)])
            ->recordActions([EditAction::make()]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListQuotes::route('/'),
            'create' => CreateQuote::route('/nieuw'),
            'edit' => EditQuote::route('/{record}/bewerken'),
        ];
    }
}
