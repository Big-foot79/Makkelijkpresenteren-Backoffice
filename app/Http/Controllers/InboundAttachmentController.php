<?php

namespace App\Http\Controllers;

use App\Models\InboundMail;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** An attachment from the mailbox, always as a download (never shown inline). Administrators only. */
class InboundAttachmentController
{
    public function __invoke(Request $request, InboundMail $mail, int $index): StreamedResponse
    {
        abort_unless($request->user()?->isAdmin() && $request->user()->is_active, 403);

        $attachment = $mail->attachments[$index] ?? null;
        abort_if(! $attachment || ! $attachment['path'] || ! Storage::disk('local')->exists($attachment['path']), 404);

        return Storage::disk('local')->download($attachment['path'], $attachment['name'], ['Content-Type' => 'application/octet-stream']);
    }
}
