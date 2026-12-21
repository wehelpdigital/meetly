<?php

use App\Http\Controllers\Recordings\RecordingCloudController;
use App\Http\Controllers\Recordings\RecordingController;
use App\Http\Controllers\Recordings\VideoEditorController;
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
 *   recordings.cloud   POST /recordings/{id}/cloud   the browser sends it to the host's Google Drive or Dropbox (step)
 *
 * The video editor: works on videos on the person's own computer, in the browser.
 *
 *   recordings.edit    GET  /recordings/{id}/edit    the editor, for one recording (its file is opened on the computer)
 *   editor             GET  /editor                  the editor, for any video
 *   editor.cloud       POST /editor/cloud            the browser sends a finished video to the person's Google Drive or Dropbox (step)
 */
Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('/recordings', [RecordingController::class, 'index'])->name('recordings.index');
    Route::get('/recordings/data', [RecordingController::class, 'list'])->name('recordings.list');
    Route::get('/recordings/{id}', [RecordingController::class, 'show'])->whereNumber('id')->name('recordings.show');
    Route::get('/recordings/{id}/data', [RecordingController::class, 'data'])->whereNumber('id')->name('recordings.data');
    Route::post('/recordings/{id}/action', [RecordingController::class, 'action'])->whereNumber('id')->name('recordings.action');
    Route::post('/recordings/{id}/cloud', RecordingCloudController::class)->whereNumber('id')->middleware('throttle:60,1')->name('recordings.cloud');
    Route::get('/recordings/{id}/edit', [VideoEditorController::class, 'show'])->whereNumber('id')->name('recordings.edit');
    Route::get('/editor', [VideoEditorController::class, 'show'])->name('editor');
    Route::post('/editor/cloud', [VideoEditorController::class, 'cloud'])->middleware('throttle:60,1')->name('editor.cloud');
});
