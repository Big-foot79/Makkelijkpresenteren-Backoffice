<?php

namespace App\Filament\Resources\BidRequests\Pages;

use App\Filament\Resources\BidRequests\BidRequestResource;
use Filament\Resources\Pages\ListRecords;

class ListBidRequests extends ListRecords
{
    protected static string $resource = BidRequestResource::class;

    public function getSubheading(): ?string
    {
        return 'Klaargezet bij betaalde webshoporders van merken met "Bidprijzen per mail" (Merkafspraken). Er gaat niets weg zonder dat je op Versturen klikt.';
    }
}
