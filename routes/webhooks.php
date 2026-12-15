<?php

use App\Http\Controllers\PixelforgeWebhookController;
use Illuminate\Support\Facades\Route;

// Loaded outside the "web" middleware group (see bootstrap/app.php): Pixelforge has no
// session and no CSRF token. The request is authenticated by its signature instead.
Route::post('webhooks/pixelforge', PixelforgeWebhookController::class)->name('webhooks.pixelforge');
