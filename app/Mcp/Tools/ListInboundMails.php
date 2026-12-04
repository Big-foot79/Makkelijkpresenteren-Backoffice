<?php

namespace App\Mcp\Tools;

use App\Models\InboundMail;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[Description('List messages in the backoffice mailbox (Werk → Postvak), newest first: sender, subject, kind (bid_quote, range_list, other), status and attachment names. Use read-inbound-mail for the text and attachments.')]
class ListInboundMails extends Tool
{
    public function handle(Request $request): ResponseFactory
    {
        $validated = $request->validate([
            'kind' => ['nullable', Rule::in(array_keys(InboundMail::KINDS))],
            'status' => ['nullable', Rule::in(array_keys(InboundMail::STATUSES))],
            'search' => ['nullable', 'string', 'max:100'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $mails = InboundMail::query()
            ->when($validated['kind'] ?? null, fn ($q, $v) => $q->where('kind', $v))
            ->when($validated['status'] ?? null, fn ($q, $v) => $q->where('status', $v))
            ->when($validated['search'] ?? null, fn ($q, $v) => $q->where(fn ($w) => $w->where('subject', 'like', "%{$v}%")->orWhere('from_address', 'like', "%{$v}%")->orWhere('from_name', 'like', "%{$v}%")))
            ->latest('received_at')
            ->limit($validated['limit'] ?? 25)
            ->get();

        return Response::structured([
            'count' => $mails->count(),
            'mails' => $mails->map(fn (InboundMail $m) => [
                'id' => $m->id,
                'received_at' => $m->received_at->toIso8601String(),
                'from' => trim(($m->from_name ? $m->from_name.' ' : '').'<'.$m->from_address.'>'),
                'subject' => $m->subject,
                'kind' => $m->kind,
                'status' => $m->status,
                'attachments' => collect($m->attachments ?? [])->pluck('name')->all(),
                'note' => $m->note,
            ])->all(),
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'kind' => $schema->string()->enum(array_keys(InboundMail::KINDS))->description('Only this kind.'),
            'status' => $schema->string()->enum(array_keys(InboundMail::STATUSES))->description('Only this status.'),
            'search' => $schema->string()->description('Words in the subject or sender.'),
            'limit' => $schema->integer()->min(1)->max(100)->description('Maximum number, default 25.'),
        ];
    }
}
