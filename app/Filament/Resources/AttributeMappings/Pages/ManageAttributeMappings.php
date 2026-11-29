<?php

namespace App\Filament\Resources\AttributeMappings\Pages;

use App\Filament\Resources\AttributeMappings\AttributeMappingResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageAttributeMappings extends ManageRecords
{
    protected static string $resource = AttributeMappingResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label('Attribuut toevoegen')];
    }
}
