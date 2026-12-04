<?php

use App\Http\Controllers\InboundAttachmentController;
use App\Http\Controllers\SupplierFileController;
use App\Http\Controllers\WooWebhookController;
use Illuminate\Support\Facades\Route;

// The backoffice lives in the Filament panel.
Route::redirect('/', '/admin');

// WooCommerce webhooks (signed; CSRF does not apply, see bootstrap/app.php).
Route::post('/webhooks/woocommerce', WooWebhookController::class)
    ->middleware('throttle:600,1')
    ->name('webhooks.woocommerce');

// Download a file from a supplier's server (Leveranciers -> Bestanden). Administrators only.
Route::get('/admin/leveranciers/{supplier}/bestand', SupplierFileController::class)
    ->middleware(['auth'])
    ->name('suppliers.file');

// An attachment of a message in the backoffice mailbox (Werk -> Postvak). Administrators only.
Route::get('/admin/postvak/{mail}/bijlage/{index}', InboundAttachmentController::class)
    ->middleware(['auth'])
    ->whereNumber('index')
    ->name('inbox.attachment');

// Laravel (and Passport's OAuth consent screen) send guests to the route "login": that is Filament's sign-in.
// The intended URL stays in the session, so after signing in you land back on the consent screen.
Route::redirect('/login', '/admin/login')->name('login');
