<?php

namespace App\Filament\Resources\InboundMails;

use App\Filament\Resources\InboundMails\Pages\ListInboundMails;
use App\Filament\Resources\InboundMails\Pages\ViewInboundMail;
use App\Inbox\BidMailReader;
use App\Inbox\PriceMailReader;
use App\Inbox\RangeMailImporter;
use App\Models\InboundMail;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Actions\ViewAction;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\Collection;
use Illuminate\Support\HtmlString;
use UnitEnum;

/** Phase 5a: what came in at the backoffice mailbox. */
class InboundMailResource extends Resource
{
    protected static ?string $model = InboundMail::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedInbox;

    protected static string|UnitEnum|null $navigationGroup = 'Werk';

    protected static ?int $navigationSort = 20;

    protected static ?string $modelLabel = 'bericht';

    protected static ?string $pluralModelLabel = 'postvak';

    protected static ?string $navigationLabel = 'Postvak';

    protected static ?string $slug = 'postvak';

    public static function canAccess(): bool
    {
        return (bool) auth()->user()?->isAdmin();
    }

    public static function getNavigationBadge(): ?string
    {
        $new = InboundMail::query()->where('status', 'new')->where('kind', '!=', 'other')->count();

        return $new > 0 ? (string) $new : null;
    }

    public static function attachmentLinks(InboundMail $record): ?HtmlString
    {
        $links = collect($record->attachments ?? [])->map(fn (array $a, int $i) => $a['path']
            ? '<a class="text-primary-600 underline" href="'.e(route('inbox.attachment', [$record, $i])).'">'.e($a['name']).'</a> <span class="text-gray-500">('.number_format($a['size'] / 1024, 0, ',', '.').' kB)</span>'
            : e($a['name']).' <span class="text-gray-500">(te groot, niet opgeslagen)</span>');

        return $links->isEmpty() ? null : new HtmlString($links->implode('<br>'));
    }

    /** Read a sales quote into a bid (again); also for mail that came in before the reader existed. */
    public static function readBidAction(): Action
    {
        return Action::make('read_bid')
            ->label('Bid uitlezen')
            ->icon(Heroicon::OutlinedDocumentMagnifyingGlass)
            ->color('success')
            ->visible(fn (InboundMail $record) => (bool) preg_match('/Sales Quote\s+QT\d+/i', (string) $record->body_text))
            ->action(function (InboundMail $record) {
                $bid = app(BidMailReader::class)->read($record);
                $record->kind = 'bid_quote';
                $record->save();

                $bid
                    ? Notification::make()->title("Bid {$bid->number} voor {$bid->end_customer}")->body($record->note)->success()->send()
                    : Notification::make()->title('Geen bid gevonden')->body($record->note)->warning()->send();
            });
    }

    /** A price or range list as attachment: make it a range list (also for mail from before 5f, or forwarded). */
    public static function readRangeAction(): Action
    {
        return Action::make('read_range')
            ->label('Als assortimentslijst inlezen')
            ->icon(Heroicon::OutlinedTableCells)
            ->color('info')
            ->visible(fn (InboundMail $record) => collect($record->attachments ?? [])->contains(fn ($a) => preg_match('/\.(xlsx|ods|csv|xls)$/i', $a['name'])))
            ->action(function (InboundMail $record) {
                $lists = app(RangeMailImporter::class)->import($record);

                Notification::make()
                    ->title($lists ? count($lists).' assortimentslijst(en) aangemaakt' : 'Geen lijst aangemaakt')
                    ->body($record->note)
                    ->{$lists ? 'success' : 'warning'}()
                    ->send();
            });
    }

    /** A price table in the mail text (iiyama): a price list; also for mail from before this reader. */
    public static function readPriceAction(): Action
    {
        return Action::make('read_price')
            ->label('Prijsinformatie inlezen')
            ->icon(Heroicon::OutlinedCurrencyEuro)
            ->color('info')
            ->visible(fn (InboundMail $record) => empty($record->attachments) && PriceMailReader::looksLikePriceMail((string) $record->body_text))
            ->action(function (InboundMail $record) {
                $list = app(PriceMailReader::class)->read($record);

                Notification::make()
                    ->title($list ? "Prijslijst {$list->name}" : 'Geen prijslijst gemaakt')
                    ->body($record->fresh()->note)
                    ->{$list ? 'success' : 'warning'}()
                    ->send();
            });
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make()
                ->columns(3)
                ->schema([
                    TextEntry::make('from')->label('Van')->state(fn (InboundMail $r) => trim(($r->from_name ? $r->from_name.' ' : '').'<'.$r->from_address.'>')),
                    TextEntry::make('received_at')->label('Ontvangen')->dateTime('d-m-Y H:i', 'Europe/Amsterdam'),
                    TextEntry::make('kind')->label('Soort')->badge()->formatStateUsing(fn (?string $state) => InboundMail::KINDS[$state] ?? '—'),
                    TextEntry::make('subject')->label('Onderwerp')->columnSpanFull(),
                    TextEntry::make('attachments')->label('Bijlagen')->state(fn (InboundMail $r) => self::attachmentLinks($r))->placeholder('Geen')->columnSpanFull(),
                    TextEntry::make('note')->label('Notitie')->placeholder('—')->columnSpanFull(),
                ]),
            Section::make('Bericht')->schema([
                TextEntry::make('body_text')->hiddenLabel()->prose()->formatStateUsing(fn (?string $state) => new HtmlString(nl2br(e((string) $state)))),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('received_at', 'desc')
            ->columns([
                TextColumn::make('received_at')->label('Ontvangen')->dateTime('d-m-Y H:i', 'Europe/Amsterdam')->sortable(),
                TextColumn::make('from_name')->label('Van')->description(fn (InboundMail $r) => $r->from_address)->searchable(['from_name', 'from_address']),
                TextColumn::make('subject')->label('Onderwerp')->limit(70)->searchable()
                    ->description(fn (InboundMail $r) => count($r->attachments ?? []) ? count($r->attachments).' bijlage(n)' : null),
                TextColumn::make('kind')->label('Soort')->badge()
                    ->formatStateUsing(fn (?string $state) => InboundMail::KINDS[$state] ?? '—')
                    ->color(fn (?string $state) => ['bid_quote' => 'success', 'range_list' => 'info'][$state] ?? 'gray'),
                TextColumn::make('status')->label('Status')->badge()
                    ->formatStateUsing(fn (string $state) => InboundMail::STATUSES[$state] ?? $state)
                    ->color(fn (string $state) => ['new' => 'warning', 'processed' => 'success'][$state] ?? 'gray'),
            ])
            ->filters([
                SelectFilter::make('kind')->label('Soort')->options(InboundMail::KINDS),
                SelectFilter::make('status')->label('Status')->options(InboundMail::STATUSES),
            ])
            ->recordActions([
                self::readBidAction(),
                self::readRangeAction(),
                self::readPriceAction(),
                ViewAction::make(),
                Action::make('ignore')
                    ->label('Negeren')
                    ->icon(Heroicon::OutlinedEyeSlash)
                    ->color('gray')
                    ->visible(fn (InboundMail $r) => $r->status === 'new')
                    ->action(fn (InboundMail $r) => $r->update(['status' => 'ignored', 'processed_at' => now()])),
            ])
            ->toolbarActions([
                BulkAction::make('ignore')
                    ->label('Negeren')
                    ->icon(Heroicon::OutlinedEyeSlash)
                    ->color('gray')
                    ->action(fn (Collection $records) => InboundMail::whereKey($records->modelKeys())->where('status', 'new')->update(['status' => 'ignored', 'processed_at' => now()]))
                    ->deselectRecordsAfterCompletion(),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListInboundMails::route('/'),
            'view' => ViewInboundMail::route('/{record}'),
        ];
    }
}
