<?php

namespace App\Filament\Resources\SeoRestoreItems;

use App\Filament\Resources\Products\ProductResource;
use App\Filament\Resources\SeoRestoreItems\Pages\ListSeoRestoreItems;
use App\Models\SeoRestoreItem;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use UnitEnum;

/** The SEO restore from the old site: per old product what it had and what happened. */
class SeoRestoreItemResource extends Resource
{
    protected static ?string $model = SeoRestoreItem::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedMagnifyingGlassCircle;

    protected static string|UnitEnum|null $navigationGroup = 'Webshop';

    protected static ?int $navigationSort = 40;

    protected static ?string $modelLabel = 'SEO-herstel';

    protected static ?string $pluralModelLabel = 'SEO herstellen';

    protected static ?string $navigationLabel = 'SEO herstellen';

    protected static ?string $slug = 'seo-herstellen';

    public static function canCreate(): bool
    {
        return false;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('name')
            ->columns([
                TextColumn::make('result')
                    ->label('Resultaat')
                    ->badge()
                    ->formatStateUsing(fn (string $state) => SeoRestoreItem::RESULTS[$state] ?? $state)
                    ->color(fn (string $state) => ['restored' => 'success', 'partly' => 'info', 'not_found' => 'danger', 'no_seo' => 'warning'][$state] ?? 'gray'),
                TextColumn::make('name')
                    ->label('Product op de oude site')
                    ->description(fn (SeoRestoreItem $record) => collect([$record->sku, $record->ean])->filter()->implode(' · '))
                    ->limit(60)
                    ->searchable(['name', 'sku', 'ean', 'slug']),
                TextColumn::make('seo_title')->label('SEO-titel')->limit(50)->tooltip(fn (SeoRestoreItem $record) => $record->seo_description)->placeholder('—'),
                TextColumn::make('focus_keyword')->label('Focus keyphrase')->placeholder('—'),
                TextColumn::make('matched_by')
                    ->label('Gekoppeld op')
                    ->formatStateUsing(fn (?string $state) => ['sku' => 'SKU', 'ean' => 'EAN', 'slug' => 'URL-naam', 'name' => 'naam'][$state] ?? $state)
                    ->url(fn (SeoRestoreItem $record) => $record->product_id ? ProductResource::getUrl('view', ['record' => $record->product_id]) : null)
                    ->placeholder('—'),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => ListSeoRestoreItems::route('/')];
    }
}
