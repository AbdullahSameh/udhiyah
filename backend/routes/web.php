<?php

declare(strict_types=1);

use App\Http\Controllers\Health\AiHealthController;
use App\Http\Controllers\Health\CoreHealthController;
use App\Http\Controllers\LocaleController;
use App\Http\Controllers\ReceiptController;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/admin');

Route::post('/locale', LocaleController::class)->middleware('auth')->name('locale');

Route::get('/receipts/{attachment}', ReceiptController::class)->middleware(['auth', 'signed:relative'])->whereNumber('attachment')->name('receipts.show');

// Without the `web` group: its session lives in the database, so these would fail exactly when they are needed.
Route::withoutMiddleware('web')->middleware('throttle:60,1')->prefix('health')->group(function () {
    Route::get('/core', CoreHealthController::class);
    Route::get('/ai', AiHealthController::class);
});
