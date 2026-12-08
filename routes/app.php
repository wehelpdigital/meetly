<?php

use App\Http\Controllers\App\BillingController;
use App\Http\Controllers\App\DashboardController;
use App\Http\Controllers\App\PayController;
use App\Http\Controllers\App\SettingsController;
use App\Http\Controllers\App\SupportController;
use App\Http\Controllers\Media\MediaController;
use Illuminate\Support\Facades\Route;

/*
 * The signed-in app. Checkout: /billing/checkout asks DS AXIS for a payment,
 * then /pay/{token} takes GCash (receipt + Ref No., checked by DS AXIS's AI)
 * or PayPal (DS AXIS makes and captures the order). A payment page is one
 * person's: never in search.
 */
Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');

    Route::get('/billing', [BillingController::class, 'index'])->name('billing.index');
    Route::post('/billing/checkout', [BillingController::class, 'checkout'])->middleware('throttle:10,1')->name('billing.checkout');
    Route::post('/billing/storage', [BillingController::class, 'buyStorage'])->middleware('throttle:10,1')->name('billing.storage');
    Route::put('/billing/storage/{boost}', [BillingController::class, 'storageRenewal'])->whereNumber('boost')->name('billing.storage.renewal');

    Route::middleware('noindex')->group(function () {
        Route::get('/pay/{token}', [PayController::class, 'show'])->name('pay.show');
        Route::get('/pay/{token}/status', [PayController::class, 'status'])->middleware('throttle:90,1')->name('pay.status');
        Route::post('/pay/{token}/gcash', [PayController::class, 'gcash'])->middleware('throttle:8,1')->name('pay.gcash');
        Route::post('/pay/{token}/paypal', [PayController::class, 'paypal'])->middleware('throttle:10,1')->name('pay.paypal');
        Route::get('/pay/{token}/paypal/return', [PayController::class, 'paypalReturn'])->middleware('throttle:20,1')->name('pay.paypal.return');
        Route::post('/pay/{token}/cancel', [PayController::class, 'cancel'])->middleware('throttle:10,1')->name('pay.cancel');
    });

    Route::get('/settings', [SettingsController::class, 'index'])->name('settings.index');
    Route::put('/settings/profile', [SettingsController::class, 'profile'])->name('settings.profile');
    Route::put('/settings/password', [SettingsController::class, 'password'])->name('settings.password');
    Route::put('/settings/brand', [SettingsController::class, 'brand'])->name('settings.brand');
    Route::delete('/settings/account', [SettingsController::class, 'destroy'])->name('settings.destroy');

    Route::get('/support', [SupportController::class, 'index'])->name('support.index');
    Route::post('/support', [SupportController::class, 'store'])->middleware('throttle:5,1')->name('support.store');
    Route::post('/support/{ticket}/reply', [SupportController::class, 'reply'])->whereNumber('ticket')->middleware('throttle:10,1')->name('support.reply');

    // The library (recordings, edited copies, clips): chunked uploads in, files out.
    Route::post('/media/upload/start', [MediaController::class, 'start'])->name('media.upload.start');
    Route::post('/media/upload/chunk', [MediaController::class, 'chunk'])->middleware('throttle:600,1')->name('media.upload.chunk');
    Route::post('/media/upload/finish', [MediaController::class, 'finish'])->name('media.upload.finish');
    Route::post('/media/upload/abort', [MediaController::class, 'abort'])->name('media.upload.abort');
    Route::get('/media/file', [MediaController::class, 'file'])->name('media.file');
    Route::post('/media/action', [MediaController::class, 'action'])->name('media.action');
});

// Pictures by unguessable path (brand logos, avatars) and signed public links: no login.
// The website's contact form (no login).
Route::post('/contact', [SupportController::class, 'contact'])->middleware('throttle:5,1')->name('contact.send');

Route::get('/media/asset', [MediaController::class, 'asset'])->name('media.asset');
Route::get('/media/public/{id}/{name}', [MediaController::class, 'publicFile'])->whereNumber('id')->middleware('signed')->name('media.public');
