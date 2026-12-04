<?php

namespace App\Inbox;

use App\Models\InboundMail;
use App\Models\JobRun;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Fetches new messages from the mailbox and stores them with their attachments. Recognises what a
 * message is by sender and subject; reading the content (a bid, a range list) is the next step.
 */
class MailFetcher
{
    /** Attachments larger than this are listed but not stored. */
    private const MAX_ATTACHMENT = 25 * 1024 * 1024;

    public function __construct(private readonly GraphMailbox $mailbox, private readonly BidMailReader $bids, private readonly RangeMailImporter $ranges, private readonly PriceMailReader $prices) {}

    /** New messages in the last run; 0 means nothing happened worth keeping. */
    public int $lastNew = 0;

    public function run(JobRun $run): string
    {
        // Two hours of overlap: a message is stored once (internet message id), late deliveries are not missed.
        $last = InboundMail::query()->max('received_at');
        $since = $last ? Carbon::parse($last)->subHours(2) : now()->subDays(14);

        $new = 0;

        foreach ($this->mailbox->messagesSince($since) as $message) {
            $id = (string) ($message['internetMessageId'] ?? $message['id']);

            if (InboundMail::where('internet_message_id', $id)->exists()) {
                continue;
            }

            $mail = InboundMail::create([
                'graph_id' => $message['id'],
                'internet_message_id' => $id,
                'from_address' => mb_strtolower((string) data_get($message, 'from.emailAddress.address')) ?: null,
                'from_name' => data_get($message, 'from.emailAddress.name'),
                'subject' => Str::limit((string) ($message['subject'] ?? ''), 495, ''),
                'received_at' => now()->parse($message['receivedDateTime']),
                'body_text' => Str::limit(trim((string) data_get($message, 'body.content')), 200_000, ''),
            ]);

            if ($message['hasAttachments'] ?? false) {
                $mail->attachments = $this->store($mail);
            }

            $mail->kind = self::classify($mail);
            $mail->save();
            $new++;

            if ($mail->kind === 'bid_quote' && ($bid = $this->bids->read($mail))) {
                $run->info("Bid {$bid->number} gelezen ({$bid->end_customer})");
            }

            if ($mail->kind === 'price_list' && ($list = $this->prices->read($mail))) {
                $run->info("Prijsinformatie {$list->name} uit de mailtekst");
            }

            if ($mail->kind === 'range_list') {
                foreach ($this->ranges->import($mail) as $list) {
                    $run->info("Assortimentslijst {$list->name} uit de mail");
                }
            }
        }

        $this->lastNew = $new;
        $run->info("Sinds {$since->timezone('Europe/Amsterdam')->format('d-m-Y H:i')} gekeken in ".$this->mailbox->mailbox());

        return $new === 1 ? '1 nieuw bericht' : "{$new} nieuwe berichten";
    }

    /** @return list<array{name: string, content_type: ?string, size: int, path: ?string}> */
    private function store(InboundMail $mail): array
    {
        return collect($this->mailbox->attachments($mail->graph_id))->map(function (array $a, int $i) use ($mail) {
            $path = null;

            if ($a['size'] <= self::MAX_ATTACHMENT && $a['content'] !== '') {
                // Our own file name: the sender's name is only shown, never used as a path.
                $extension = Str::lower(Str::limit(preg_replace('/[^a-z0-9]/i', '', pathinfo($a['name'], PATHINFO_EXTENSION)), 8, ''));
                $path = "inbox/{$mail->id}/{$i}".($extension !== '' ? ".{$extension}" : '');
                Storage::disk('local')->put($path, $a['content']);
            }

            return ['name' => $a['name'], 'content_type' => $a['content_type'], 'size' => $a['size'], 'path' => $path];
        })->all();
    }

    /** Sender and subject decide; the content is read in the next step (5b). */
    public static function classify(InboundMail $mail): string
    {
        $from = (string) $mail->from_address;
        $subject = mb_strtolower((string) $mail->subject);
        $files = collect($mail->attachments ?? [])->pluck('name')->map(fn ($n) => mb_strtolower($n));

        return match (true) {
            (bool) preg_match('/Sales Quote\s+QT\d+/i', (string) $mail->body_text) => 'bid_quote',
            $files->isEmpty() && PriceMailReader::looksLikePriceMail((string) $mail->body_text) => 'price_list',
            str_contains($subject, 'quote') || str_contains($subject, 'offerte') || str_contains($subject, 'bid') || str_contains($subject, 'projectpri') => 'bid_quote',
            $files->contains(fn ($n) => preg_match('/\.(xlsx|xls|csv)$/', $n)) && preg_match('/(assortiment|range|portfolio|pricelist|prijslijst|eol|end of life)/', $subject.' '.$files->implode(' ')) => 'range_list',
            default => 'other',
        };
    }
}
