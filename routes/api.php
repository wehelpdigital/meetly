<?php

use App\Http\Controllers\Api\AxisController;
use Illuminate\Support\Facades\Route;

/*
 * DS AXIS (the mother app) calling Meetly, signed with MOTHER_API_TOKEN
 * (App\Services\Mother\MotherSignature): payment and client events, a health
 * check and one client's details for the admin pages.
 */
Route::middleware(['axis.signed', 'throttle:240,1'])->prefix('axis/v1')->group(function () {
    Route::post('/events', [AxisController::class, 'events'])->name('axis.events');
    Route::get('/health', [AxisController::class, 'health'])->name('axis.health');
    Route::get('/clients/{ref}', [AxisController::class, 'client'])->name('axis.client');
});

// The meeting room's live calls.
Route::prefix('meet/v1')->name('meet-api.')->group(__DIR__.'/meet-api.php');
