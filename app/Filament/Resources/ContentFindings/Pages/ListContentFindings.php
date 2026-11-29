<?php

namespace App\Filament\Resources\ContentFindings\Pages;

use App\Filament\Resources\ContentFindings\ContentFindingResource;
use App\Jobs\RunContentAudit;
use App\Models\JobRun;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Icons\Heroicon;

class ListContentFindings extends ListRecords
{
    protected static string $resource = ContentFindingResource::class;

    public function getSubheading(): ?string
    {
        $last = JobRun::query()->where('type', 'content.audit')->latest('id')->first();

        return $last
            ? 'Laatste controle '.$last->created_at->timezone('Europe/Amsterdam')->format('d-m-Y H:i').': '.$last->summary.'. De controle draait elke nacht en verandert zelf niets.'
            : 'Nog niet uitgevoerd. De controle verandert zelf niets aan de teksten.';
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('run')
                ->label('Controle uitvoeren')
                ->icon(Heroicon::OutlinedArrowPath)
                ->action(function () {
                    RunContentAudit::dispatch();
                    Notification::make()->title('Controle gestart')->body('Ververs de pagina als de run klaar is.')->success()->send();
                }),
        ];
    }
}
