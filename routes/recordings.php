<?php

use App\Http\Controllers\Recordings\RecordingController;
use Illuminate\Support\Facades\Route;

/*
 * Recordings: the list of a host's meeting recordings. The recordings
 * themselves are saved on the host's computer and never uploaded. Route NAMES
 * recordings.index and recordings.show are fixed (the app nav and the room
 * link to them).
 *
 *   recordings.index   GET  /recordings              the list (grid / list, search, sort)
 *   recordings.list    GET  /recordings/data         JSON rows (the list refreshes statuses)
 *   recordings.show    GET  /recordings/{id}         one recording: what and where it is, rename, delete
 *   recordings.data    GET  /recordings/{id}/data    JSON: what the recording page shows
 *   recordings.action  POST /recordings/{id}/action  rename | delete
 */
Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('/recordings', [RecordingController::class, 'index'])->name('recordings.index');
    Route::get('/recordings/data', [RecordingController::class, 'list'])->name('recordings.list');
    Route::get('/recordings/{id}', [RecordingController::class, 'show'])->whereNumber('id')->name('recordings.show');
    Route::get('/recordings/{id}/data', [RecordingController::class, 'data'])->whereNumber('id')->name('recordings.data');
    Route::post('/recordings/{id}/action', [RecordingController::class, 'action'])->whereNumber('id')->name('recordings.action');
});
