<?php

namespace App\Filament\Resources\Products\Pages;

use App\Filament\Resources\Products\ProductResource;
use App\Models\Product;
use App\Shop\Lifecycle;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ListProducts extends ListRecords
{
    protected static string $resource = ProductResource::class;

    public function getTabs(): array
    {
        $lifecycle = app(Lifecycle::class);

        return [
            'active' => Tab::make('Actief')->modifyQueryUsing(fn (Builder $query) => $query->whereNull('lifecycle')),
            'proposed' => Tab::make('Uitfaseren?')
                ->badge(fn () => Product::query()->whereNull('lifecycle')->whereNotNull('phase_out_proposed_at')->count() ?: null)
                ->badgeColor('warning')
                ->modifyQueryUsing(fn (Builder $query) => $query->whereNull('lifecycle')->whereNotNull('phase_out_proposed_at')),
            'margin_low' => Tab::make('Marge te laag')
                ->badge(fn () => Product::query()->whereNull('lifecycle')->whereNotNull('margin_low_since')->count() ?: null)
                ->badgeColor('danger')
                ->modifyQueryUsing(fn (Builder $query) => $query->whereNull('lifecycle')->whereNotNull('margin_low_since')),
            'phasing_out' => Tab::make('Uitgefaseerd')->modifyQueryUsing(fn (Builder $query) => $query->where('lifecycle', 'phasing_out')),
            'archive' => Tab::make('Archiveren?')
                ->badge(fn () => $lifecycle->readyToArchive()->count() ?: null)
                ->badgeColor('warning')
                ->modifyQueryUsing(fn (Builder $query) => $query->whereIn('products.id', $lifecycle->readyToArchive()->select('id'))),
            'archived' => Tab::make('Gearchiveerd')->modifyQueryUsing(fn (Builder $query) => $query->where('lifecycle', 'archived')),
            'all' => Tab::make('Alle'),
        ];
    }
}
