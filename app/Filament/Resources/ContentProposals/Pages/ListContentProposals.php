<?php

namespace App\Filament\Resources\ContentProposals\Pages;

use App\Filament\Resources\ContentProposals\ContentProposalResource;
use Filament\Resources\Pages\ListRecords;

class ListContentProposals extends ListRecords
{
    protected static string $resource = ContentProposalResource::class;

    public function getSubheading(): ?string
    {
        return 'Teksten die de AI schreef voor velden die al gevuld waren. Lege velden vult de AI direct (als concept). Overnemen maakt een concept; publiceren doe je daarna.';
    }
}
