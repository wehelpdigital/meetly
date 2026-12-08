<?php

use App\Http\Controllers\Meet\MeetingsController;
use App\Http\Controllers\Meet\MeetRecordController;
use App\Http\Controllers\Meet\MeetRoomController;
use App\Http\Controllers\Meet\MeetSceneTemplateController;
use Illuminate\Support\Facades\Route;

/*
 * Meetings (owned by the meeting-room build). Route NAMES join, room,
 * meetings.index, meetings.instant and meetings.store are fixed — the app
 * layout, dashboard and marketing pages link to them:
 *
 *   join              GET  /join             enter a meeting code or paste a link
 *   room              GET  /m/{code}         the meeting room (guests by link, no login; never in search)
 *   meetings.index    GET  /meetings         the owner's meetings (upcoming, recent)
 *   meetings.instant  POST /meetings/instant start a meeting now -> room
 *   meetings.store    POST /meetings         schedule a meeting
 *   meetings.update   PUT  /meetings/{room}  edit it
 *   meetings.destroy  DELETE /meetings/{room} delete it (its link stops working)
 *
 * The room's owner (the host) records in the browser: meet-rec.begin|update|attach
 * keep the recording's row; the files go into the library through media.upload.*.
 * The Studio's scene templates (meet.templates.*) are the owner's, reused across rooms.
 * The room's live calls are /api/meet/v1 (routes/meet-api.php).
 */
Route::get('/join', [MeetRoomController::class, 'join'])->name('join');
Route::get('/m/{code}', [MeetRoomController::class, 'show'])->where('code', '[A-Za-z0-9\-]{6,20}')->middleware('noindex')->name('room');

Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('/meetings', [MeetingsController::class, 'index'])->name('meetings.index');
    Route::post('/meetings/instant', [MeetingsController::class, 'instant'])->middleware('throttle:20,1')->name('meetings.instant');
    Route::post('/meetings', [MeetingsController::class, 'store'])->middleware('throttle:30,1')->name('meetings.store');
    Route::put('/meetings/{room}', [MeetingsController::class, 'update'])->whereNumber('room')->name('meetings.update');
    Route::delete('/meetings/{room}', [MeetingsController::class, 'destroy'])->whereNumber('room')->name('meetings.destroy');
});

// The host's room page (signed in, the room's owner): recording, the library pickers, a fresh CSRF token.
Route::middleware('auth')->prefix('meet')->group(function () {
    Route::post('/rec/begin', [MeetRecordController::class, 'begin'])->name('meet-rec.begin');
    Route::post('/rec/update', [MeetRecordController::class, 'update'])->name('meet-rec.update');
    Route::post('/rec/attach', [MeetRecordController::class, 'attach'])->name('meet-rec.attach');
    Route::get('/library', [MeetRecordController::class, 'library'])->name('meet.library');
    Route::get('/media-link', [MeetRecordController::class, 'mediaLink'])->name('meet.media-link');
    Route::get('/csrf', [MeetRoomController::class, 'csrf'])->name('meet.csrf');

    // The Studio's scene templates: scenes saved to reuse in any of the account's rooms.
    Route::get('/scene-templates', [MeetSceneTemplateController::class, 'index'])->name('meet.templates.index');
    Route::post('/scene-templates', [MeetSceneTemplateController::class, 'store'])->middleware('throttle:60,1')->name('meet.templates.store');
    Route::put('/scene-templates/{template}', [MeetSceneTemplateController::class, 'update'])->whereNumber('template')->middleware('throttle:60,1')->name('meet.templates.update');
    Route::delete('/scene-templates/{template}', [MeetSceneTemplateController::class, 'destroy'])->whereNumber('template')->name('meet.templates.destroy');
});
