<?php

namespace App\Filament\Resources\InboundMails\Pages;

use App\Filament\Resources\InboundMails\InboundMailResource;
use App\Inbox\GraphMailbox;
use App\Jobs\FetchMailbox;
use App\Models\JobRun;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Icons\Heroicon;

class ListInboundMails extends ListRecords
{
    protected static string $resource = InboundMailResource::class;

    public function getSubheading(): ?string
    {
        if (! GraphMailbox::configured()) {
            return 'Nog geen mailbox ingesteld: Systeem → Instellingen → Mailbox (Microsoft 365).';
        }

        $last = JobRun::query()->where('type', 'mail.fetch')->latest('id')->first();

        return 'Elke 10 minuten opgehaald uit '.app(GraphMailbox::class)->mailbox().'. De mailbox zelf wordt niet gewijzigd.'
            .($last ? ' Laatst: '.$last->created_at->timezone('Europe/Amsterdam')->format('d-m-Y H:i').', '.$last->summary.'.' : '');
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('test')
                ->label('Verbinding testen')
                ->icon(Heroicon::OutlinedSignal)
                ->color('gray')
                ->visible(fn () => GraphMailbox::configured())
                ->action(function () {
                    try {
                        Notification::make()->title('Verbinding gelukt')->body(app(GraphMailbox::class)->check())->success()->send();
                    } catch (\Throwable $e) {
                        Notification::make()->title('Verbinding mislukt')->body($e->getMessage())->danger()->persistent()->send();
                    }
                }),
            Action::make('fetch')
                ->label('Nu ophalen')
                ->icon(Heroicon::OutlinedArrowPath)
                ->visible(fn () => GraphMailbox::configured())
                ->action(function () {
                    FetchMailbox::dispatch();
                    Notification::make()->title('Ophalen gestart')->body('Ververs de pagina over een halve minuut.')->success()->send();
                }),
        ];
    }
}
