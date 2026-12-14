<?php

use App\Http\Controllers\Recordings\RecordingController;
use App\Http\Controllers\Recordings\SharedRecordingController;
use Illuminate\Support\Facades\Route;

/*
 * Recordings (owned by the recordings build): what happens to a meeting's
 * recording after the meeting. Route NAMES recordings.index and
 * recordings.show are fixed (the app nav and the room link to them).
 *
 *   recordings.index        GET  /recordings                  the library (grid / list, search, sort, storage meter)
 *   recordings.list         GET  /recordings/data             JSON rows (the library refreshes statuses)
 *   recordings.show         GET  /recordings/{id}             one recording: player, transcript, AI summary, clips, share
 *   recordings.data         GET  /recordings/{id}/data        JSON: everything the recording page / editor needs
 *   recordings.action       POST /recordings/{id}/action      transcribe | summarize | findClips | notes | rename | share
 *                                                             | unshare | indexable | delete | edited | useEdit | dropEdit
 *   recordings.clips.save   POST /recordings/{id}/clips       add or change a clip (times, title, hook, caption)
 *   recordings.clips.action POST /recordings/{id}/clips/{clip}/action   delete | made (the clip's own file)
 *   recordings.edit         GET  /recordings/{id}/edit        "Edit a copy" (split, cut, move, mute, blur)
 *   recordings.edit.save    POST /recordings/{id}/edit        the editor's autosaved draft (also sendBeacon)
 *
 * Public (no login): the share page of a recording its owner shared.
 *
 *   recordings.public       GET  /r/{token}                   the share page (?embed=1: just the player)
 *   recordings.public.media GET  /r/{token}/video             the video (302 to a signed link; ?part=thumb the poster)
 */
Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('/recordings', [RecordingController::class, 'index'])->name('recordings.index');
    Route::get('/recordings/data', [RecordingController::class, 'list'])->name('recordings.list');
    Route::get('/recordings/{id}', [RecordingController::class, 'show'])->whereNumber('id')->name('recordings.show');
    Route::get('/recordings/{id}/data', [RecordingController::class, 'data'])->whereNumber('id')->name('recordings.data');
    Route::post('/recordings/{id}/action', [RecordingController::class, 'action'])->whereNumber('id')->name('recordings.action');
    Route::post('/recordings/{id}/clips', [RecordingController::class, 'clipSave'])->whereNumber('id')->name('recordings.clips.save');
    Route::post('/recordings/{id}/clips/{clip}/action', [RecordingController::class, 'clipAction'])->whereNumber(['id', 'clip'])->name('recordings.clips.action');
    Route::get('/recordings/{id}/edit', [RecordingController::class, 'editor'])->whereNumber('id')->name('recordings.edit');
    Route::post('/recordings/{id}/edit', [RecordingController::class, 'editSave'])->whereNumber('id')->name('recordings.edit.save');
});

Route::get('/r/{token}', [SharedRecordingController::class, 'show'])->where('token', '[A-Za-z0-9]{16,40}')->name('recordings.public');
Route::get('/r/{token}/video', [SharedRecordingController::class, 'media'])->where('token', '[A-Za-z0-9]{16,40}')->name('recordings.public.media');
