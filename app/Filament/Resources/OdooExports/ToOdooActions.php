<?php

namespace App\Filament\Resources\OdooExports;

use App\Models\OdooExport;
use App\Models\Product;
use App\Models\SupplierItem;
use App\Odoo\OdooProposal;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Collection;

/** "Naar Odoo" on products and distributor articles: makes a proposal to check under Odoo → Naar Odoo. */
class ToOdooActions
{
    private const HELP = 'Er komt een voorstel onder Odoo → Naar Odoo, met kostprijs (verwachte inkoop) en verkoopprijs (adviesprijs, anders kostprijs + 30%). Staat het product al in Odoo (zelfde barcode), dan worden alleen de prijzen bijgewerkt. Er gaat nog niets naar Odoo: dat doe je daar na controle.';

    public static function product(): Action
    {
        return Action::make('to_odoo')
            ->label('Naar Odoo')
            ->icon(Heroicon::OutlinedArrowUpTray)
            ->color('gray')
            ->visible(fn () => auth()->user()?->isAdmin())
            ->requiresConfirmation()
            ->modalDescription(self::HELP)
            ->action(fn (Product $record) => self::open([app(OdooProposal::class)->forProduct($record, auth()->user())]));
    }

    public static function products(): BulkAction
    {
        return BulkAction::make('to_odoo')
            ->label('Naar Odoo')
            ->icon(Heroicon::OutlinedArrowUpTray)
            ->visible(fn () => auth()->user()?->isAdmin())
            ->requiresConfirmation()
            ->modalDescription(self::HELP)
            ->action(fn (Collection $records) => self::open($records->map(fn (Product $p) => app(OdooProposal::class)->forProduct($p, auth()->user()))->all()))
            ->deselectRecordsAfterCompletion();
    }

    public static function supplierItem(): Action
    {
        return Action::make('to_odoo')
            ->label('Naar Odoo')
            ->icon(Heroicon::OutlinedArrowUpTray)
            ->color('gray')
            ->visible(fn () => auth()->user()?->isAdmin())
            ->requiresConfirmation()
            ->modalDescription(self::HELP)
            ->action(fn (SupplierItem $record) => self::open([app(OdooProposal::class)->forSupplierItem($record, auth()->user())]));
    }

    public static function supplierItems(): BulkAction
    {
        return BulkAction::make('to_odoo')
            ->label('Naar Odoo')
            ->icon(Heroicon::OutlinedArrowUpTray)
            ->visible(fn () => auth()->user()?->isAdmin())
            ->requiresConfirmation()
            ->modalDescription(self::HELP)
            ->action(fn (Collection $records) => self::open($records->map(fn (SupplierItem $i) => app(OdooProposal::class)->forSupplierItem($i, auth()->user()))->all()))
            ->deselectRecordsAfterCompletion();
    }

    /** @param list<OdooExport> $exports */
    private static function open(array $exports): void
    {
        $ready = collect($exports)->where('status', 'ready')->count();

        Notification::make()
            ->title(count($exports).' voorstellen voor Odoo')
            ->body(($ready ? "{$ready} klaar om te schrijven. " : '').'Controleer ze onder Odoo → Naar Odoo.')
            ->actions([Action::make('open')->label('Bekijken')->url(OdooExportResource::getUrl('index'))])
            ->success()
            ->send();
    }
}
