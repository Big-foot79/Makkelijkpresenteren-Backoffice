<?php

namespace App\Filament\Resources\Tasks\Schemas;

use App\Enums\TaskKind;
use App\Filament\Resources\JobRuns\JobRunResource;
use App\Filament\Resources\PriceLists\PriceListResource;
use App\Filament\Resources\Products\ProductResource;
use App\Filament\Resources\Suppliers\SupplierResource;
use App\Models\PriceList;
use App\Models\Product;
use App\Models\ShopConnection;
use App\Models\Supplier;
use App\Models\Task;
use App\Shop\ShopSync;
use Filament\Infolists\Components\KeyValueEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Support\HtmlString;

class TaskInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->columns(3)
            ->components([
                Section::make('Taak')
                    ->columnSpan(2)
                    ->columns(2)
                    ->schema([
                        TextEntry::make('title')->label('Taak')->columnSpanFull(),
                        TextEntry::make('kind')->label('Soort')->badge(),
                        TextEntry::make('status')->label('Status')->badge(),
                        TextEntry::make('description')
                            ->label('Omschrijving')
                            ->placeholder('—')
                            ->formatStateUsing(fn (?string $state) => $state ? new HtmlString(nl2br(e($state))) : null)
                            ->columnSpanFull(),
                        // A sync conflict: the fields side by side instead of raw data.
                        TextEntry::make('conflict')
                            ->label('Verschil')
                            ->visible(fn (Task $record) => $record->kind === TaskKind::SyncConflict && filled($record->data['fields'] ?? null))
                            ->state(fn (Task $record) => new HtmlString('<table class="text-sm"><thead><tr><th class="pr-6 text-left">Veld</th><th class="pr-6 text-left">Backoffice</th><th class="text-left">Webshop</th></tr></thead><tbody>'
                                .collect($record->data['fields'] ?? [])->map(fn ($c, $key) => '<tr><td class="pr-6">'.e(ShopSync::FIELD_LABELS[$key] ?? $key).'</td><td class="pr-6 font-mono">'.e($c['backoffice'] ?? '—').'</td><td class="font-mono">'.e($c['shop'] ?? '—').'</td></tr>')->implode('')
                                .'</tbody></table>'))
                            ->columnSpanFull(),
                        KeyValueEntry::make('data')
                            ->label('Gegevens')
                            ->visible(fn (Task $record) => filled($record->data) && $record->kind !== TaskKind::SyncConflict)
                            ->columnSpanFull(),
                    ]),
                Section::make('Herkomst')
                    ->schema([
                        TextEntry::make('created_at')->label('Aangemaakt')->dateTime('D j M Y, H:i'),
                        TextEntry::make('createdBy.name')->label('Door')->placeholder('Systeem'),
                        TextEntry::make('jobRun.label')
                            ->label('Run')
                            ->placeholder('—')
                            ->url(fn (Task $record) => $record->job_run_id
                                ? JobRunResource::getUrl('view', ['record' => $record->job_run_id])
                                : null),
                        TextEntry::make('subject_type')
                            ->label('Over')
                            ->state(fn (Task $record) => self::subjectLabel($record))
                            ->url(fn (Task $record) => self::subjectUrl($record))
                            ->placeholder('—'),
                        TextEntry::make('assignedTo.name')->label('Toegewezen aan')->placeholder('—'),
                    ]),
                Section::make('Afhandeling')
                    ->columnSpanFull()
                    ->columns(3)
                    ->visible(fn (Task $record) => $record->resolved_at !== null)
                    ->schema([
                        TextEntry::make('resolved_at')->label('Afgehandeld')->dateTime('D j M Y, H:i'),
                        TextEntry::make('resolvedBy.name')->label('Door')->placeholder('Systeem'),
                        TextEntry::make('resolution')->label('Toelichting')->placeholder('—'),
                    ]),
            ]);
    }

    private static function subjectLabel(Task $record): ?string
    {
        $subject = $record->subject;

        return match (true) {
            $subject instanceof Product => 'Product '.collect([$subject->brand, $subject->sku ?? $subject->ean])->filter()->implode(' '),
            $subject instanceof Supplier => 'Leverancier '.$subject->name,
            $subject instanceof PriceList => 'Prijslijst '.$subject->name,
            $subject instanceof ShopConnection => 'Webshop '.$subject->name,
            $record->subject_type !== null => class_basename($record->subject_type).' #'.$record->subject_id,
            default => null,
        };
    }

    private static function subjectUrl(Task $record): ?string
    {
        $subject = $record->subject;

        return match (true) {
            $subject instanceof Product => ProductResource::getUrl('view', ['record' => $subject]),
            $subject instanceof Supplier => SupplierResource::getUrl('edit', ['record' => $subject]),
            $subject instanceof PriceList => PriceListResource::getUrl('edit', ['record' => $subject]),
            default => null,
        };
    }
}
