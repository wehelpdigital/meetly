<?php

use App\Http\Controllers\Api\AxisAccountController;
use App\Http\Controllers\Api\AxisController;
use App\Http\Controllers\Api\StreamerController;
use Illuminate\Support\Facades\Route;

/*
 * DS AXIS (the mother app) calling Meetly, signed with MOTHER_API_TOKEN
 * (App\Services\Mother\MotherSignature): payment and client events, a health
 * check, one client's details for the admin pages, and the account actions
 * DS AXIS staff can take (direct calls: reset link, password, sign-in link,
 * verify e-mail, admin, delete).
 */
Route::middleware(['axis.signed', 'throttle:240,1'])->prefix('axis/v1')->group(function () {
    Route::post('/events', [AxisController::class, 'events'])->name('axis.events');
    Route::get('/health', [AxisController::class, 'health'])->name('axis.health');
    Route::get('/clients/{ref}', [AxisController::class, 'client'])->name('axis.client');
    Route::post('/clients/{ref}/{action}', AxisAccountController::class)
        ->whereIn('action', AxisAccountController::ACTIONS)
        ->middleware('throttle:30,1')
        ->name('axis.client.action');
});

// Meetly Streamer, the Windows app that sends a meeting live to other platforms (signed in with a licence code).
Route::prefix('streamer/v1')->name('streamer.')->group(function () {
    Route::post('/activate', [StreamerController::class, 'activate'])->middleware('throttle:10,1')->name('activate');
    Route::middleware('throttle:120,1')->group(function () {
        Route::post('/ready', [StreamerController::class, 'ready'])->name('ready');
        Route::post('/claim', [StreamerController::class, 'claim'])->name('claim');
        Route::post('/report', [StreamerController::class, 'report'])->name('report');
        Route::post('/deactivate', [StreamerController::class, 'deactivate'])->name('deactivate');
    });
});

// The meeting room's live calls.
Route::prefix('meet/v1')->name('meet-api.')->group(__DIR__.'/meet-api.php');
