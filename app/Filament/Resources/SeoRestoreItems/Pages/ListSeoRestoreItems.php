<?php

namespace App\Filament\Resources\SeoRestoreItems\Pages;

use App\Filament\Resources\SeoRestoreItems\SeoRestoreItemResource;
use App\Jobs\RestoreSeo;
use App\Models\SeoRestoreItem;
use App\Shop\SeoRestore;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class ListSeoRestoreItems extends ListRecords
{
    protected static string $resource = SeoRestoreItemResource::class;

    public function getSubheading(): ?string
    {
        return 'Haalt SEO-titel, metabeschrijving en focus keyphrase op van de oude site en zet ze in lege velden, als concept. Daarna: Producten → filter Inhoud: Concept → Publiceren. Wat niet terugkomt, kan de AI aanvullen (bulkactie "Teksten schrijven met AI", alleen SEO).';
    }

    public function getTabs(): array
    {
        $counts = SeoRestoreItem::query()->groupBy('result')->pluck(DB::raw('count(*)'), 'result');
        $tabs = ['all' => Tab::make('Alle')];

        foreach (SeoRestoreItem::RESULTS as $result => $label) {
            $tabs[$result] = Tab::make($label)
                ->badge(($counts[$result] ?? 0) ?: null)
                ->modifyQueryUsing(fn (Builder $query) => $query->where('result', $result));
        }

        return $tabs;
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('run')
                ->label('Ophalen en herstellen')
                ->icon(Heroicon::OutlinedArrowDownTray)
                ->disabled(fn () => ! SeoRestore::configured())
                ->tooltip(fn () => SeoRestore::configured() ? null : 'Vul eerst de oude site in onder Systeem → Instellingen.')
                ->visible(fn () => auth()->user()?->isAdmin())
                ->requiresConfirmation()
                ->modalDescription('Leest de oude site (verandert daar niets). Alleen lege SEO-velden in de backoffice worden gevuld; die producten worden concepten.')
                ->action(function () {
                    RestoreSeo::dispatch();
                    Notification::make()->title('Herstel gestart')->body('Ververs de pagina als de run onder Werk → Runs klaar is.')->success()->send();
                }),
        ];
    }
}
