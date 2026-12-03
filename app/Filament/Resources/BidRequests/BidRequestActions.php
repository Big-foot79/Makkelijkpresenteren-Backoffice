<?php

namespace App\Filament\Resources\BidRequests;

use App\Enums\TaskStatus;
use App\Inbox\GraphMailbox;
use App\Models\BidRequest;
use App\Models\Task;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Model;

/** Send or skip a prepared bid request; used on the task and on the bid request list. */
class BidRequestActions
{
    private static function request(Model $record): ?BidRequest
    {
        return $record instanceof BidRequest ? $record : BidRequest::find($record->data['bid_request_id'] ?? null);
    }

    public static function send(): Action
    {
        return Action::make('send_bid_request')
            ->label('Bidaanvraag versturen')
            ->icon(Heroicon::OutlinedPaperAirplane)
            ->color('success')
            ->visible(fn (Model $record) => self::request($record)?->status === 'draft')
            ->modalHeading('Bidaanvraag versturen')
            ->modalDescription(fn () => 'Verstuurd vanuit '.(GraphMailbox::configured() ? app(GraphMailbox::class)->mailbox() : 'de mailbox (nog niet ingesteld)').'. Lees na en pas aan waar nodig.')
            ->modalSubmitActionLabel('Versturen')
            ->modalWidth('3xl')
            ->fillForm(fn (Model $record) => ($r = self::request($record)) ? ['to' => $r->mail_to, 'cc' => $r->mail_cc, 'subject' => $r->subject, 'body' => $r->body] : [])
            ->schema([
                TextInput::make('to')->label('Aan')->email()->required(),
                TextInput::make('cc')->label('Cc')->email(),
                TextInput::make('subject')->label('Onderwerp')->required()->maxLength(250),
                Textarea::make('body')->label('Bericht')->rows(16)->required(),
            ])
            ->action(function (Model $record, array $data, Action $action) {
                $request = self::request($record);

                if (! GraphMailbox::configured()) {
                    Notification::make()->title('Geen mailbox ingesteld')->body('Systeem → Instellingen → Mailbox (Microsoft 365).')->danger()->send();
                    $action->halt();
                }

                try {
                    app(GraphMailbox::class)->send([$data['to']], array_filter([$data['cc'] ?? null]), $data['subject'], $data['body']);
                } catch (\Throwable $e) {
                    Notification::make()->title('Versturen mislukt')->body($e->getMessage())->danger()->persistent()->send();
                    $action->halt();
                }

                $request->update([
                    'mail_to' => $data['to'], 'mail_cc' => $data['cc'] ?? null, 'subject' => $data['subject'], 'body' => $data['body'],
                    'status' => 'sent', 'sent_at' => now(), 'sent_by_user_id' => auth()->id(),
                ]);
                self::resolveTasks($request, TaskStatus::Done, "Bidaanvraag verstuurd aan {$data['to']}");

                Notification::make()->title('Bidaanvraag verstuurd')->body('De bid komt straks binnen in het Postvak.')->success()->send();
            });
    }

    public static function skip(): Action
    {
        return Action::make('skip_bid_request')
            ->label('Niet aanvragen')
            ->icon(Heroicon::OutlinedXCircle)
            ->color('gray')
            ->visible(fn (Model $record) => self::request($record)?->status === 'draft')
            ->schema([Textarea::make('reason')->label('Waarom niet?')->rows(2)->required()])
            ->action(function (Model $record, array $data) {
                $request = self::request($record);
                $request->update(['status' => 'cancelled']);
                self::resolveTasks($request, TaskStatus::Dismissed, $data['reason']);
            })
            ->successNotificationTitle('Bidaanvraag vervallen');
    }

    private static function resolveTasks(BidRequest $request, TaskStatus $status, string $resolution): void
    {
        Task::query()->where('subject_type', $request->getMorphClass())->where('subject_id', $request->id)
            ->whereIn('status', TaskStatus::active())->get()
            ->each(fn (Task $t) => $t->resolve($status, $resolution));
    }
}
