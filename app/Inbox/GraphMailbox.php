<?php

namespace App\Inbox;

use App\Models\Setting;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * One Microsoft 365 mailbox through Microsoft Graph, with an app registration (client credentials).
 * Only reads (permission Mail.Read, limited in Exchange to this one mailbox; see docs/BIDS.md).
 */
class GraphMailbox
{
    private const GRAPH = 'https://graph.microsoft.com/v1.0';

    public static function configured(): bool
    {
        return Setting::isSet('mail.client_secret') && filled(Setting::read('mail.tenant_id'))
            && filled(Setting::read('mail.client_id')) && filled(Setting::read('mail.mailbox'));
    }

    public function mailbox(): string
    {
        return (string) Setting::read('mail.mailbox');
    }

    private function token(): string
    {
        $tenant = (string) Setting::read('mail.tenant_id');
        $client = (string) Setting::read('mail.client_id');

        return Cache::remember('graph.token.'.md5($tenant.$client), now()->addMinutes(50), function () use ($tenant, $client) {
            $response = Http::asForm()->timeout(20)->post("https://login.microsoftonline.com/{$tenant}/oauth2/v2.0/token", [
                'client_id' => $client,
                'client_secret' => (string) Setting::read('mail.client_secret'),
                'scope' => 'https://graph.microsoft.com/.default',
                'grant_type' => 'client_credentials',
            ]);

            if ($response->failed()) {
                throw new RuntimeException('Aanmelden bij Microsoft mislukt: '.($response->json('error_description') ? strtok($response->json('error_description'), "\r\n") : $response->status()));
            }

            return (string) $response->json('access_token');
        });
    }

    private function http(): PendingRequest
    {
        return Http::withToken($this->token())->acceptJson()->timeout(30)->baseUrl(self::GRAPH);
    }

    private function user(): string
    {
        return '/users/'.rawurlencode($this->mailbox());
    }

    /** Connection check: name of the mailbox folder "Postvak IN" and the number of messages in it. */
    public function check(): string
    {
        $response = $this->http()->get($this->user().'/mailFolders/inbox', ['$select' => 'displayName,totalItemCount']);

        if ($response->failed()) {
            throw new RuntimeException($this->error($response->status(), $response->json('error.message')));
        }

        return $this->mailbox().': '.$response->json('displayName').' met '.$response->json('totalItemCount').' berichten';
    }

    /**
     * Messages in the inbox received after $since, oldest first.
     *
     * @return list<array<string, mixed>>
     */
    public function messagesSince(\DateTimeInterface $since, int $max = 200): array
    {
        $messages = [];
        $url = $this->user().'/mailFolders/inbox/messages';
        $query = [
            '$filter' => 'receivedDateTime gt '.gmdate('Y-m-d\TH:i:s\Z', $since->getTimestamp()),
            '$orderby' => 'receivedDateTime asc',
            '$select' => 'id,internetMessageId,subject,from,receivedDateTime,hasAttachments,body',
            '$top' => 50,
        ];

        while ($url && count($messages) < $max) {
            $response = $this->http()->withHeaders(['Prefer' => 'outlook.body-content-type="text"'])->get($url, $query);

            if ($response->failed()) {
                throw new RuntimeException($this->error($response->status(), $response->json('error.message')));
            }

            array_push($messages, ...$response->json('value', []));
            $url = $response->json('@odata.nextLink');
            $query = [];   // the next link carries the query
        }

        return array_slice($messages, 0, $max);
    }

    /** @return list<array{name: string, content_type: ?string, size: int, content: string}> file attachments only */
    public function attachments(string $messageId): array
    {
        $response = $this->http()->get($this->user().'/messages/'.rawurlencode($messageId).'/attachments');

        if ($response->failed()) {
            throw new RuntimeException($this->error($response->status(), $response->json('error.message')));
        }

        return collect($response->json('value', []))
            ->filter(fn ($a) => ($a['@odata.type'] ?? '') === '#microsoft.graph.fileAttachment' && empty($a['isInline']))
            ->map(fn ($a) => [
                'name' => (string) ($a['name'] ?? 'bijlage'),
                'content_type' => $a['contentType'] ?? null,
                'size' => (int) ($a['size'] ?? 0),
                'content' => (string) base64_decode((string) ($a['contentBytes'] ?? ''), true),
            ])
            ->values()
            ->all();
    }

    /**
     * Sends a plain-text mail from this mailbox; a copy lands in its Sent Items. Needs the Exchange role
     * "Application Mail.Send" for this mailbox only (docs/BIDS.md). Only called after a person approves.
     *
     * @param  list<string>  $to
     * @param  list<string>  $cc
     */
    public function send(array $to, array $cc, string $subject, string $body): void
    {
        $recipients = fn (array $addresses) => array_values(array_map(fn ($a) => ['emailAddress' => ['address' => $a]], array_filter($addresses)));

        $response = $this->http()->post($this->user().'/sendMail', [
            'message' => [
                'subject' => $subject,
                'body' => ['contentType' => 'Text', 'content' => $body],
                'toRecipients' => $recipients($to),
                'ccRecipients' => $recipients($cc),
            ],
            'saveToSentItems' => true,
        ]);

        if ($response->failed()) {
            throw new RuntimeException($response->status() === 403
                ? 'Versturen geweigerd (403). Heeft de app in Exchange ook de rol "Application Mail.Send" voor '.$this->mailbox().'? Zie docs/BIDS.md.'
                : $this->error($response->status(), $response->json('error.message')));
        }
    }

    private function error(int $status, ?string $message): string
    {
        return match ($status) {
            401 => 'Microsoft weigert de aanmelding (401). Klopt het clientgeheim, en is het niet verlopen?',
            403 => 'Geen toegang tot '.$this->mailbox().' (403). Heeft de app in Exchange de rol "Application Mail.Read" voor deze mailbox (zie docs/BIDS.md)?',
            404 => 'Mailbox '.$this->mailbox().' niet gevonden (404).',
            default => "Microsoft Graph gaf {$status}".($message ? ": {$message}" : ''),
        };
    }
}
