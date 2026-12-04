<?php

namespace App\Filament\Resources\Quotes\Pages;

use App\Filament\Resources\Quotes\QuoteResource;
use App\Models\Quote;
use App\Sales\QuotePublisher;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\HtmlString;

class EditQuote extends EditRecord
{
    protected static string $resource = QuoteResource::class;

    public function getSubheading(): ?string
    {
        /** @var Quote $quote */
        $quote = $this->getRecord();

        return match (true) {
            $quote->status === 'ordered' => "Besteld in order {$quote->woo_order_number}.",
            $quote->status === 'cancelled' => 'Ingetrokken: de coupon is verlopen en de offertepagina zegt dat de offerte niet meer geldt.',
            $quote->published_at !== null && $quote->updated_at->gt($quote->published_at->addSeconds(2)) => 'Gewijzigd na de laatste keer in de shop. Kies "Bijwerken in de shop" (of opnieuw versturen).',
            $quote->sent_at !== null => 'Verstuurd op '.$quote->sent_at->timezone('Europe/Amsterdam')->format('d-m-Y H:i').'. Wijzigingen gaan mee met "Bijwerken in de shop"; de link blijft gelijk.',
            default => 'Nog niet verstuurd. Opslaan, dan "Versturen": de coupon komt in de shop en de klant krijgt de mail van de webshop.',
        };
    }

    private function run(callable $step, string $done): void
    {
        $this->save();

        try {
            $step(app(QuotePublisher::class), $this->getRecord()->fresh());
            Notification::make()->title($done)->success()->send();
        } catch (\Throwable $e) {
            Notification::make()->title('Niet gelukt')->body($e->getMessage())->danger()->persistent()->send();
        }

        $this->refreshFormData(['status']);
    }

    protected function getHeaderActions(): array
    {
        $open = fn () => in_array($this->getRecord()->status, ['draft', 'sent'], true);

        return [
            Action::make('send')
                ->label(fn () => $this->getRecord()->sent_at ? 'Opnieuw versturen' : 'Versturen')
                ->icon(Heroicon::OutlinedPaperAirplane)
                ->color('success')
                ->visible($open)
                ->requiresConfirmation()
                ->modalDescription(fn () => 'De coupon komt in de webshop en '.$this->getRecord()->contact_email.' krijgt de offertemail van de webshop met de link.')
                ->action(fn () => $this->run(fn (QuotePublisher $p, Quote $q) => $p->publish($q, send: true), 'Offerte verstuurd')),
            Action::make('publish')
                ->label('Bijwerken in de shop')
                ->icon(Heroicon::OutlinedArrowPath)
                ->color('gray')
                ->visible(fn () => $open() && $this->getRecord()->woo_coupon_id)
                ->action(fn () => $this->run(fn (QuotePublisher $p, Quote $q) => $p->publish($q), 'Bijgewerkt in de shop; de link blijft gelijk')),
            Action::make('link')
                ->label('Link')
                ->icon(Heroicon::OutlinedLink)
                ->color('gray')
                ->visible(fn () => $this->getRecord()->woo_coupon_id)
                ->modalHeading('Link naar de offerte in de shop')
                ->modalContent(fn () => new HtmlString('<p style="word-break:break-all"><a class="underline" target="_blank" href="'.e($this->getRecord()->url()).'">'.e($this->getRecord()->url()).'</a></p><p class="text-sm text-gray-500 mt-2">Wie deze link heeft, ziet de offerte. De coupon werkt alleen met het e-mailadres van de klant.</p>'))
                ->modalSubmitAction(false)
                ->modalCancelActionLabel('Sluiten'),
            Action::make('cancel')
                ->label('Intrekken')
                ->icon(Heroicon::OutlinedXCircle)
                ->color('danger')
                ->visible($open)
                ->requiresConfirmation()
                ->modalDescription('De coupon verloopt en de offertepagina zegt dat de offerte niet meer geldt. Er wordt niets verwijderd.')
                ->action(function () {
                    try {
                        app(QuotePublisher::class)->cancel($this->getRecord());
                        Notification::make()->title('Offerte ingetrokken')->success()->send();
                    } catch (\Throwable $e) {
                        Notification::make()->title('Niet gelukt')->body($e->getMessage())->danger()->persistent()->send();
                    }
                    $this->refreshFormData(['status']);
                }),
        ];
    }
}
