<?php

use App\Http\Controllers\Meet\MeetApiController;
use Illuminate\Support\Facades\Route;

/*
 * The meeting room's live calls (owned by the meeting-room build), mounted
 * at /api/meet/v1 by api.php with the name prefix "meet-api.": join, poll,
 * signal, chat, scene, host, stage (webinars: hands, invites, open floor),
 * caption, profile, leave, ice, livekit-token.
 * Guests have no login: after join the browser sends X-Meet-Peer +
 * X-Meet-Secret. Polled about once a second per person, so it has its own
 * generous counter ("meet", AppServiceProvider: 600 a minute per IP + peer).
 */
Route::middleware('throttle:meet')->group(function () {
    Route::post('/join', [MeetApiController::class, 'join'])->name('join');
    Route::post('/poll', [MeetApiController::class, 'poll'])->name('poll');
    Route::post('/signal', [MeetApiController::class, 'signal'])->name('signal');
    Route::post('/chat', [MeetApiController::class, 'chat'])->name('chat');
    Route::post('/scene', [MeetApiController::class, 'scene'])->name('scene');
    Route::post('/host', [MeetApiController::class, 'host'])->name('host');
    Route::post('/stage', [MeetApiController::class, 'stage'])->name('stage');
    Route::post('/caption', [MeetApiController::class, 'caption'])->name('caption');
    Route::post('/profile', [MeetApiController::class, 'profile'])->name('profile');
    Route::post('/leave', [MeetApiController::class, 'leave'])->name('leave');
    Route::get('/ice', [MeetApiController::class, 'ice'])->name('ice');
    Route::post('/livekit-token', [MeetApiController::class, 'liveKitToken'])->name('livekit-token');
});
