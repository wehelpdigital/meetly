<?php

use App\Http\Controllers\Admin\AdminsController;
use App\Http\Controllers\Admin\AuditLogController;
use App\Http\Controllers\Admin\ClientActionsController;
use App\Http\Controllers\Admin\ClientsController;
use App\Http\Controllers\Admin\CloudAppsController;
use App\Http\Controllers\Admin\DashboardController;
use App\Http\Controllers\Admin\OrdersController;
use App\Http\Controllers\Admin\SalesController;
use App\Http\Controllers\Admin\SubscriptionsController;
use App\Http\Controllers\Admin\TicketsController;
use App\Http\Controllers\Auth\SignInLinkController;
use App\Services\Cloud\CloudSave;
use Illuminate\Support\Facades\Route;

/*
 * The admin area (/admin): Meetly admins only (auth + admin; forms carry the
 * CSRF token like every web form). Accounts live here; orders, tickets and
 * the sales report are read from and acted on in DS AXIS (MotherAdmin).
 * Never in search.
 */
Route::middleware(['auth', 'admin', 'noindex'])->prefix('admin')->name('admin.')->group(function () {
    Route::get('/', [DashboardController::class, 'index'])->name('dashboard');

    Route::get('/clients', [ClientsController::class, 'index'])->name('clients.index');
    Route::get('/clients/{user}', [ClientsController::class, 'show'])->whereNumber('user')->name('clients.show');

    Route::controller(ClientActionsController::class)->prefix('/clients/{user}')->whereNumber('user')->name('clients.')->group(function () {
        Route::post('/password-reset-link', 'resetLink')->middleware('throttle:10,1')->name('reset-link');
        Route::post('/password', 'password')->middleware('throttle:10,1')->name('password');
        Route::post('/sign-in-link', 'signInLink')->middleware('throttle:10,1')->name('sign-in-link');
        Route::post('/verify-email', 'verifyEmail')->name('verify-email');
        Route::post('/plan', 'plan')->name('plan');
        Route::post('/webinar-time', 'webinarTime')->name('webinar-time');
        Route::post('/status', 'status')->name('status');
        Route::post('/admin', 'admin')->name('admin');
        Route::post('/two-factor-off', 'twoFactorOff')->name('two-factor-off');
        Route::delete('/', 'destroy')->name('destroy');
    });

    Route::get('/subscriptions', [SubscriptionsController::class, 'index'])->name('subscriptions');

    Route::get('/orders', [OrdersController::class, 'index'])->name('orders.index');
    Route::controller(OrdersController::class)->prefix('/orders/{token}')->where(['token' => '[A-Za-z0-9]{20,64}'])->name('orders.')->group(function () {
        Route::get('/', 'show')->name('show');
        Route::get('/receipt', 'receipt')->middleware('throttle:60,1')->name('receipt');
        Route::post('/approve', 'approve')->name('approve');
        Route::post('/reject', 'reject')->name('reject');
        Route::post('/recheck', 'recheck')->middleware('throttle:10,1')->name('recheck');
    });

    Route::get('/sales', [SalesController::class, 'index'])->name('sales');
    Route::get('/sales/export', [SalesController::class, 'export'])->name('sales.export');

    Route::get('/tickets', [TicketsController::class, 'index'])->name('tickets.index');
    Route::controller(TicketsController::class)->prefix('/tickets/{ticket}')->whereNumber('ticket')->name('tickets.')->group(function () {
        Route::get('/', 'show')->name('show');
        Route::post('/reply', 'reply')->middleware('throttle:20,1')->name('reply');
        Route::post('/status', 'status')->name('status');
    });

    // Meetly's own Google project and Dropbox app, for recordings saved to customers' Drives
    Route::get('/cloud', [CloudAppsController::class, 'index'])->name('cloud.index');
    // The same Google project also signs people in ("Sign in with Google" on the log-in and sign-up pages).
    Route::put('/cloud/google/sign-in', [CloudAppsController::class, 'signIn'])->name('cloud.sign-in');
    Route::whereIn('provider', array_keys(CloudSave::PROVIDERS))->group(function () {
        Route::put('/cloud/{provider}', [CloudAppsController::class, 'update'])->name('cloud.update');
        Route::delete('/cloud/{provider}', [CloudAppsController::class, 'destroy'])->name('cloud.destroy');
    });

    Route::get('/admins', [AdminsController::class, 'index'])->name('admins.index');
    Route::post('/admins', [AdminsController::class, 'store'])->name('admins.store');

    Route::get('/audit', [AuditLogController::class, 'index'])->name('audit');
});

// The one-time sign-in link an admin e-mails to a customer (signed, 30 minutes, works once).
Route::get('/sign-in/{user}/{nonce}', SignInLinkController::class)
    ->whereNumber('user')
    ->where('nonce', '[A-Za-z0-9]{48}')
    ->middleware(['signed', 'throttle:10,1', 'noindex'])
    ->name('login.link');
