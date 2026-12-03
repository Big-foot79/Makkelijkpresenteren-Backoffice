<?php

namespace App\Filament\Resources\TextTemplates\Pages;

use App\Filament\Resources\TextTemplates\TextTemplateResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageTextTemplates extends ManageRecords
{
    protected static string $resource = TextTemplateResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label('Productgroep toevoegen')];
    }
}
