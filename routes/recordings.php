<?php

use App\Http\Controllers\Recordings\AiClipsController;
use App\Http\Controllers\Recordings\AxisStudioController;
use App\Http\Controllers\Recordings\OnlineVideoController;
use App\Http\Controllers\Recordings\RecordingCloudController;
use App\Http\Controllers\Recordings\RecordingController;
use App\Http\Controllers\Recordings\SoundEditorController;
use App\Http\Controllers\Recordings\VideoConverterController;
use App\Http\Controllers\Recordings\VideoEditorController;
use App\Http\Controllers\Recordings\VideoPageController;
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
 * The video editor: works on videos on the person's own computer, in the browser. Both addresses show it in
 * the app's page (side menu, top bar); ?frame=1 is the editor itself, for that page's frame.
 *
 *   recordings.edit    GET  /recordings/{id}/edit    the editor, for one recording (its file is opened on the computer)
 *   editor             GET  /editor                  the editor, for any video
 *   editor.cloud       POST /editor/cloud            the browser sends a finished video to the person's Google Drive or Dropbox (step)
 *   editor.youtube     POST /editor/youtube          the same to one of their YouTube channels (step)
 *   editor.facebook    POST /editor/facebook         the same to one of their Facebook Pages (step; the pieces pass through Meetly)
 *   editor.ai-clips    POST /editor/ai-clips         AI clips: the AI reads the words said in the video (heard on the computer) and picks clips (step)
 *   editor.axis        POST /editor/axis             LemonJuice admins: the finished video into DS AXIS Studio and scheduled there (step; the pieces pass through)
 *
 * The video converter: makes videos and sound files smaller or changes their format, in the browser (nothing is uploaded).
 *
 *   converter          GET  /converter               the converter (?recording={id}: that recording, found on this computer, first)
 *
 * The sound editor: sounds opened from the computer, recorded from the microphone or made from scratch, edited in
 * the browser and saved back to the computer (the same frame pattern). "Save to My sounds" uploads the finished
 * sound into the library (media.upload.*, source "sound"), and the meeting room's Studio plays it on the sound board.
 *
 *   sounds.editor      GET  /sound-editor            the editor
 *   sounds.list        GET  /sound-editor/sounds     JSON: the account's own sounds saved from it
 *
 * Videos put online (a recording or an edited video uploaded into the library, counted toward the storage):
 *
 *   videos.store       POST   /videos                {media}: the uploaded video goes online and gets its link
 *   videos.destroy     DELETE /videos/{id}           deleted: its links stop working and its space is free again
 *   video.show         GET    /v/{token}             its page, for anyone with the link (never in search)
 *   video.file         GET    /v/{token}/video       the file (on the bucket: a redirect to an address of it there)
 *   video.embed        GET    /embed/v/{token}       the player alone, for an <iframe> on any website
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
    Route::post('/editor/youtube', [VideoEditorController::class, 'youtube'])->middleware('throttle:60,1')->name('editor.youtube');
    Route::post('/editor/facebook', [VideoEditorController::class, 'facebook'])->middleware('throttle:600,1')->name('editor.facebook');
    Route::post('/editor/ai-clips', AiClipsController::class)->middleware('throttle:120,1')->name('editor.ai-clips');
    Route::post('/editor/axis', AxisStudioController::class)->middleware(['admin', 'throttle:600,1'])->name('editor.axis');
    Route::get('/converter', VideoConverterController::class)->name('converter');
    Route::get('/sound-editor', [SoundEditorController::class, 'show'])->name('sounds.editor');
    Route::get('/sound-editor/sounds', [SoundEditorController::class, 'sounds'])->name('sounds.list');
    Route::post('/videos', [OnlineVideoController::class, 'store'])->name('videos.store');
    Route::delete('/videos/{id}', [OnlineVideoController::class, 'destroy'])->whereNumber('id')->name('videos.destroy');
});

Route::middleware('noindex')->where(['token' => '[A-Za-z0-9]{32}'])->group(function () {
    Route::get('/v/{token}', [VideoPageController::class, 'show'])->middleware('throttle:120,1')->name('video.show');
    Route::get('/v/{token}/video', [VideoPageController::class, 'file'])->middleware('throttle:600,1')->name('video.file');
    Route::get('/embed/v/{token}', [VideoPageController::class, 'embed'])->middleware('throttle:120,1')->name('video.embed');
});
