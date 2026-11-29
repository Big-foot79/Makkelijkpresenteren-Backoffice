<?php

namespace App\Http\Controllers;

use App\Models\Supplier;
use App\Suppliers\Files\RemoteFiles;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Download one file from a supplier's (S)FTP server through the backoffice. Administrators only. */
class SupplierFileController
{
    public function __invoke(Request $request, Supplier $supplier): StreamedResponse
    {
        abort_unless($request->user()?->isAdmin() && $request->user()->is_active, 403);

        $path = (string) $request->query('path');
        abort_if($path === '', 404);

        $stream = rescue(fn () => (new RemoteFiles($supplier))->readStream($path), null, false);
        abort_if($stream === null, 404, 'Bestand niet gevonden op de server van de leverancier.');

        return response()->streamDownload(function () use ($stream) {
            fpassthru($stream);

            if (is_resource($stream)) {
                fclose($stream);
            }
        }, basename($path));
    }
}
