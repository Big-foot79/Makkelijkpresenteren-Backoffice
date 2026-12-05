<?php

namespace App\Filament\Resources\Suppliers;

use App\Jobs\ImportSupplierFeed;
use App\Models\Supplier;
use App\Suppliers\Feeds\Feed;
use App\Suppliers\Files\RemoteFiles;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Number;
use Throwable;

/** Buttons shared by the supplier list and edit page. */
class SupplierActions
{
    /** One "import now" button per kind; only the kinds this supplier's feed offers are shown. */
    public static function imports(): ActionGroup
    {
        return ActionGroup::make(
            collect(Feed::KIND_LABELS)->map(fn (string $label, string $kind) => Action::make('import_'.$kind)
                ->label(ucfirst($label).' nu importeren')
                ->icon(Heroicon::OutlinedArrowDownTray)
                ->visible(fn (Supplier $record) => in_array($kind, $record->feed()->kinds(), true))
                ->requiresConfirmation()
                ->modalDescription('De import draait op de achtergrond; de voortgang staat onder Runs.')
                ->action(function (Supplier $record) use ($kind, $label) {
                    ImportSupplierFeed::dispatch($record->id, $kind);

                    Notification::make()
                        ->title("{$record->name}: {$label} gestart")
                        ->body('Volg de voortgang onder Werk → Runs.')
                        ->success()
                        ->send();
                }))->values()->all()
        )
            ->label('Importeren')
            ->icon(Heroicon::OutlinedArrowDownTray)
            ->button();
    }

    /** All files on the supplier's server, each a download link (e.g. to look at a new file). */
    public static function files(): Action
    {
        return Action::make('files')
            ->label('Bestanden')
            ->icon(Heroicon::OutlinedFolderOpen)
            ->color('gray')
            ->visible(fn (Supplier $record) => auth()->user()?->isAdmin() && $record->protocol !== 'http')
            ->modalHeading(fn (Supplier $record) => "Bestanden bij {$record->name}")
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Sluiten')
            ->modalContent(function (Supplier $record) {
                try {
                    $files = (new RemoteFiles($record))->listingWithDetails();
                } catch (Throwable $e) {
                    return new HtmlString('<p class="text-danger-600">'.e($e->getMessage()).'</p>');
                }

                usort($files, fn ($a, $b) => strcmp($a['path'], $b['path']));

                $rows = collect($files)->map(fn ($f) => '<tr>'
                    .'<td class="py-1 pr-4"><a class="text-primary-600 underline" href="'.e(route('suppliers.file', ['supplier' => $record, 'path' => $f['path']])).'">'.e($f['path']).'</a></td>'
                    .'<td class="py-1 pr-4 text-right text-gray-500">'.($f['size'] !== null ? Number::fileSize($f['size'], 1) : '—').'</td>'
                    .'<td class="py-1 text-gray-500">'.($f['modified'] ? date('d-m-Y H:i', $f['modified']) : '—').'</td>'
                    .'</tr>')->implode('');

                return new HtmlString($rows ? '<table class="w-full text-sm">'.$rows.'</table>' : '<p>Geen bestanden gevonden.</p>');
            });
    }

    public static function testConnection(): Action
    {
        return Action::make('test_connection')
            ->label('Verbinding testen')
            ->icon(Heroicon::OutlinedSignal)
            ->color('gray')
            ->action(function (Supplier $record) {
                try {
                    if ($record->protocol === 'http') {
                        // A link has no file list: fetch it once (can take minutes) and count the articles.
                        $feed = $record->feed();
                        $path = $feed->download();
                        $count = iterator_count($feed::articles($path));
                        @unlink($path);

                        Notification::make()->title('Verbinding gelukt')->body("{$count} artikelen in de prijslijst.")->success()->send();

                        return;
                    }

                    $files = (new RemoteFiles($record))->listing();

                    Notification::make()
                        ->title('Verbinding gelukt')
                        ->body(count($files).' bestanden gevonden: '.collect($files)->map(fn ($f) => basename($f))->take(8)->implode(', '))
                        ->success()
                        ->send();
                } catch (Throwable $e) {
                    Notification::make()
                        ->title('Verbinding mislukt')
                        ->body($e->getMessage())
                        ->danger()
                        ->persistent()
                        ->send();
                }
            });
    }
}
