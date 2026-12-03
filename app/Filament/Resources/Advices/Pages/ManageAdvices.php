<?php

namespace App\Filament\Resources\Advices\Pages;

use App\Filament\Resources\Advices\AdviceResource;
use App\Models\Product;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageAdvices extends ManageRecords
{
    protected static string $resource = AdviceResource::class;

    public function getSubheading(): ?string
    {
        $inShop = Product::query()->whereNotNull('woo_id')->where(fn ($q) => $q->whereNull('lifecycle')->orWhere('lifecycle', '!=', 'archived'));
        $without = (clone $inShop)->whereDoesntHave('advices')->count();

        return "{$without} van de ".$inShop->count().' producten in de webshop hebben nog geen advies. In Producten filter je op "Ons advies: zonder".';
    }

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->label('Advies schrijven')
                ->modalWidth('3xl')
                ->mutateDataUsing(fn (array $data) => $data + ['created_by_user_id' => auth()->id()]),
        ];
    }
}
