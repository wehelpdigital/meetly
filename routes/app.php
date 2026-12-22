<?php

use App\Http\Controllers\App\BillingController;
use App\Http\Controllers\App\CertificatesController;
use App\Http\Controllers\App\CloudSaveController;
use App\Http\Controllers\App\DashboardController;
use App\Http\Controllers\App\PayController;
use App\Http\Controllers\App\ProductsController;
use App\Http\Controllers\App\SettingsController;
use App\Http\Controllers\App\StreamingController;
use App\Http\Controllers\App\SupportController;
use App\Http\Controllers\Media\MediaController;
use App\Services\Cloud\CloudSave;
use App\Support\StreamPlatforms;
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

    // Live streaming (paid plans): Meetly Streamer's licence code, the account's own Facebook app and Google
    // project, the Pages and channels connected through them, and stream keys. streaming.callback is the redirect
    // address people paste into Facebook and Google: never change it.
    Route::prefix('settings/streaming')->name('streaming.')->group(function () {
        Route::get('/', [StreamingController::class, 'index'])->name('index');
        Route::post('/licence', [StreamingController::class, 'renewLicence'])->middleware('throttle:10,1')->name('licence.renew');
        Route::delete('/computer', [StreamingController::class, 'disconnectComputer'])->name('computer.destroy');
        Route::post('/keys', [StreamingController::class, 'storeKey'])->middleware('throttle:30,1')->name('keys.store');
        Route::delete('/destinations/{destination}', [StreamingController::class, 'destroyDestination'])->whereNumber('destination')->name('destinations.destroy');
        Route::whereIn('platform', StreamPlatforms::WITH_ACCOUNTS)->group(function () {
            Route::put('/apps/{platform}', [StreamingController::class, 'saveApp'])->name('apps.update');
            Route::delete('/apps/{platform}', [StreamingController::class, 'destroyApp'])->name('apps.destroy');
            Route::get('/connect/{platform}', [StreamingController::class, 'connect'])->middleware('throttle:20,1')->name('connect');
            Route::get('/callback/{platform}', [StreamingController::class, 'callback'])->middleware('throttle:20,1')->name('callback');
        });
    });

    // Recordings saved to the account's own Google Drive or Dropbox. cloud.callback is the redirect address an admin
    // pastes into Google and Dropbox (/admin/cloud): never change it.
    Route::prefix('settings/recordings')->name('cloud.')->group(function () {
        Route::get('/', [CloudSaveController::class, 'index'])->name('index');
        Route::put('/', [CloudSaveController::class, 'update'])->name('update');
        Route::delete('/', [CloudSaveController::class, 'destroy'])->name('destroy');
        Route::whereIn('provider', array_keys(CloudSave::PROVIDERS))->group(function () {
            Route::get('/connect/{provider}', [CloudSaveController::class, 'connect'])->middleware('throttle:20,1')->name('connect');
            Route::get('/callback/{provider}', [CloudSaveController::class, 'callback'])->middleware('throttle:20,1')->name('callback');
        });
    });

    // Products to show in meetings, webinars and live videos (paid plans); the meeting's Studio uses the JSON calls.
    Route::get('/products', [ProductsController::class, 'index'])->name('products.index');
    Route::get('/products/list', [ProductsController::class, 'list'])->name('products.list');
    Route::post('/products', [ProductsController::class, 'store'])->middleware('throttle:60,1')->name('products.store');
    Route::put('/products/{product}', [ProductsController::class, 'update'])->whereNumber('product')->middleware('throttle:60,1')->name('products.update');
    Route::delete('/products/{product}', [ProductsController::class, 'destroy'])->whereNumber('product')->name('products.destroy');

    // Certificates of attendance (every plan): the designs, made in the builder; a meeting's own are on its page.
    Route::prefix('certificates')->name('certificates.')->group(function () {
        Route::get('/', [CertificatesController::class, 'index'])->name('index');
        Route::post('/designs', [CertificatesController::class, 'store'])->middleware('throttle:30,1')->name('designs.store');
        Route::post('/pictures', [CertificatesController::class, 'picture'])->middleware('throttle:30,1')->name('pictures');
        Route::whereNumber('design')->group(function () {
            Route::get('/designs/{design}', [CertificatesController::class, 'edit'])->name('designs.edit');
            Route::put('/designs/{design}', [CertificatesController::class, 'update'])->middleware('throttle:120,1')->name('designs.update');
            Route::delete('/designs/{design}', [CertificatesController::class, 'destroy'])->name('designs.destroy');
            Route::post('/designs/{design}/copy', [CertificatesController::class, 'copy'])->middleware('throttle:30,1')->name('designs.copy');
            Route::get('/designs/{design}/preview', [CertificatesController::class, 'preview'])->middleware('noindex')->name('designs.preview');
        });
    });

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

// A certificate of attendance, by its code (no login, never in search): anyone can check it is genuine, and print it.
Route::middleware(['noindex', 'throttle:60,1'])->where(['code' => '[A-Za-z0-9\-]{12,20}'])->group(function () {
    Route::get('/c', [CertificatesController::class, 'find'])->name('certificates.find');
    Route::get('/c/{code}', [CertificatesController::class, 'show'])->name('certificates.show');
    Route::get('/c/{code}/print', [CertificatesController::class, 'print'])->name('certificates.print');
});

// A product's link from a meeting, webinar, live video or e-mail: the click is counted, then on to the shop.
Route::get('/go/{token}', [ProductsController::class, 'go'])->where('token', '[a-z0-9]{10}')->middleware('throttle:60,1')->name('go');
Route::get('/media/public/{id}/{name}', [MediaController::class, 'publicFile'])->whereNumber('id')->middleware('signed')->name('media.public');
