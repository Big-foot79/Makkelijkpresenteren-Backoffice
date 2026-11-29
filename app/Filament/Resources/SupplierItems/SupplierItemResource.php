<?php

namespace App\Filament\Resources\SupplierItems;

use App\Enrichment\AiClient;
use App\Filament\Resources\Products\ProductResource;
use App\Filament\Resources\SupplierItems\Pages\ListSupplierItems;
use App\Filament\Resources\SupplierItems\Pages\ViewSupplierItem;
use App\Filament\Resources\SupplierItems\Schemas\SupplierItemInfolist;
use App\Filament\Resources\SupplierItems\Tables\SupplierItemsTable;
use App\Jobs\EnrichProduct;
use App\Jobs\WriteProductTexts;
use App\Models\Product;
use App\Models\SupplierItem;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Bus;
use UnitEnum;

/** Read-only search through the full supplier catalogues. Written only by the imports. */
class SupplierItemResource extends Resource
{
    protected static ?string $model = SupplierItem::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedMagnifyingGlass;

    protected static string|UnitEnum|null $navigationGroup = 'Leveranciers';

    protected static ?int $navigationSort = 20;

    protected static ?string $modelLabel = 'leveranciersartikel';

    protected static ?string $pluralModelLabel = 'leveranciersartikelen';

    protected static ?string $navigationLabel = 'Artikelen';

    protected static ?string $recordTitleAttribute = 'sku';

    /** Page title and breadcrumb: brand + supplier article number (descriptions are long and messy). */
    public static function getRecordTitle(?Model $record): string|Htmlable|null
    {
        if (! $record instanceof SupplierItem) {
            return parent::getRecordTitle($record);
        }

        return trim(($record->brand ? $record->brand.' ' : '').$record->sku);
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function infolist(Schema $schema): Schema
    {
        return SupplierItemInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return SupplierItemsTable::configure($table);
    }

    /** "Toevoegen aan webshop": a new backoffice product (concept) from this article, or the existing one with this EAN. */
    public static function addToShopAction(): Action
    {
        return Action::make('add_to_shop')
            ->label(fn (SupplierItem $record) => self::existingProduct($record) ? 'Bekijk product' : 'Toevoegen aan webshop')
            ->icon(fn (SupplierItem $record) => self::existingProduct($record) ? Heroicon::OutlinedCube : Heroicon::OutlinedPlusCircle)
            ->visible(fn (SupplierItem $record) => filled($record->ean))
            ->url(fn (SupplierItem $record) => ($p = self::existingProduct($record)) ? ProductResource::getUrl('view', ['record' => $p]) : null)
            ->requiresConfirmation(fn (SupplierItem $record) => ! self::existingProduct($record))
            ->modalDescription('Er komt een nieuw product (concept) in de backoffice, dat meteen wordt gevuld vanuit Icecat en, als die is ingesteld, door de AI van teksten wordt voorzien. Vul de prijs aan, kijk de inhoud na en kies daarna "Publiceren in de webshop".')
            ->action(function (SupplierItem $record, $livewire) {
                $product = Product::create([
                    'ean' => $record->ean,
                    'name' => $record->description ?: trim($record->brand.' '.$record->mpn),
                    'brand' => $record->brand,
                    'sku' => $record->mpn,
                    'status' => 'draft',
                    'content_status' => 'concept',
                ]);

                // Fill the concept from Icecat right away, then let the AI write the texts (when set up).
                Bus::chain(array_filter([
                    new EnrichProduct($product->id),
                    AiClient::configured() ? new WriteProductTexts($product->id) : null,
                ]))->dispatch();

                $livewire->redirect(ProductResource::getUrl('edit', ['record' => $product]));
            });
    }

    private static function existingProduct(SupplierItem $record): ?Product
    {
        return $record->ean ? Product::query()->where('ean', $record->ean)->first() : null;
    }

    public static function getPages(): array
    {
        return [
            'index' => ListSupplierItems::route('/'),
            'view' => ViewSupplierItem::route('/{record}'),
        ];
    }
}
