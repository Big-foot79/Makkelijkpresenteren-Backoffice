<?php

namespace App\Mcp\Tools;

use App\Models\InboundMail;
use App\Support\Spreadsheet;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[Description('Read one message of the backoffice mailbox: the text, and per attachment its name and size. Spreadsheet attachments (.xlsx, .ods, .csv) come with their first rows per sheet, so the layout of a price or range list can be seen.')]
class ReadInboundMail extends Tool
{
    private const ROWS = 40;

    private const COLUMNS = 25;

    public function handle(Request $request): ResponseFactory
    {
        $validated = $request->validate([
            'id' => ['required', 'integer'],
            'rows' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);

        $mail = InboundMail::findOrFail($validated['id']);
        $rows = $validated['rows'] ?? self::ROWS;

        return Response::structured([
            'id' => $mail->id,
            'received_at' => $mail->received_at->toIso8601String(),
            'from' => trim(($mail->from_name ? $mail->from_name.' ' : '').'<'.$mail->from_address.'>'),
            'subject' => $mail->subject,
            'kind' => $mail->kind,
            'status' => $mail->status,
            'note' => $mail->note,
            'text' => Str::limit((string) $mail->body_text, 30_000),
            'attachments' => collect($mail->attachments ?? [])->map(fn (array $a) => [
                'name' => $a['name'],
                'size' => $a['size'],
                'stored' => (bool) $a['path'],
                'sheets' => $this->sheets($a, $rows),
            ])->all(),
        ]);
    }

    /** First rows of each sheet of a spreadsheet attachment; null for other files. */
    private function sheets(array $attachment, int $rows): ?array
    {
        if (! $attachment['path'] || ! in_array(Str::lower(pathinfo($attachment['name'], PATHINFO_EXTENSION)), Spreadsheet::EXTENSIONS, true)) {
            return null;
        }

        return rescue(function () use ($attachment, $rows) {
            $path = Storage::disk('local')->path($attachment['path']);
            $sheets = [];

            foreach (Spreadsheet::sheets($path) as $index => $name) {
                $lines = [];
                foreach (Spreadsheet::rows($path, $index) as $number => $cells) {
                    if ($number > $rows) {
                        break;
                    }
                    $lines[] = array_slice(array_map(fn ($c) => Str::limit($c, 60), $cells), 0, self::COLUMNS);
                }
                $sheets[] = ['name' => $name, 'rows' => $lines];
            }

            return $sheets;
        }, null, false);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()->description('Id from list-inbound-mails.')->required(),
            'rows' => $schema->integer()->min(1)->max(200)->description('Rows per sheet of a spreadsheet attachment, default 40.'),
        ];
    }
}
