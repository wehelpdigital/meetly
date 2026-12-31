<?php

use App\Http\Controllers\Meet\MeetCertificatesController;
use App\Http\Controllers\Meet\MeetCommentsController;
use App\Http\Controllers\Meet\MeetingManageController;
use App\Http\Controllers\Meet\MeetingNotesController;
use App\Http\Controllers\Meet\MeetingPollsController;
use App\Http\Controllers\Meet\MeetingsController;
use App\Http\Controllers\Meet\MeetLiveController;
use App\Http\Controllers\Meet\MeetRecordController;
use App\Http\Controllers\Meet\MeetRegistrationController;
use App\Http\Controllers\Meet\MeetRoomController;
use App\Http\Controllers\Meet\MeetSceneTemplateController;
use App\Http\Controllers\Meet\MeetSlidesController;
use App\Http\Controllers\Meet\MeetStudioPresetController;
use App\Http\Controllers\Meet\WebinarsController;
use Illuminate\Support\Facades\Route;

/*
 * Meetings and webinars (owned by the meeting-room build). Route NAMES join,
 * room, meetings.index, meetings.instant, meetings.store and webinars.index
 * are fixed — the app layout, dashboard and marketing pages link to them:
 *
 *   join              GET  /join             enter a meeting code or paste a link
 *   room              GET  /m/{code}         the meeting room (guests by link, no login; never in search)
 *   meetings.index    GET  /meetings         the owner's meetings (upcoming, recent)
 *   meetings.instant  POST /meetings/instant start a meeting now -> room
 *   meetings.store    POST /meetings         schedule a meeting
 *   meetings.update   PUT  /meetings/{room}  edit it
 *   meetings.destroy  DELETE /meetings/{room} delete it (its link stops working)
 *   meetings.show     GET  /meetings/{room}  one meeting or webinar: people (registered, came in) + CSV, join form, e-mails and reminders,
 *                                           webhook, shared files (meetings.emails.preview|test: an e-mail filled in with made-up answers),
 *                                           a pre-recorded webinar's auto-pilot (meetings.autopilot: cues at moments of its video),
 *                                           a repeating one's dates (meetings.dates: skip one, or bring it back)
 *                                           and its certificates of attendance (meetings.certificates.*: who gets one, give one by
 *                                           hand or for a past session, print them all, send again, take one back),
 *                                           polls & Q&A (meetings.polls.*: drafts; meetings.export.polls|questions: CSV),
 *                                           AI notes (meetings.notes.*: made in steps by the owner's AI, downloaded, deleted)
 *   webinars.*        GET|POST /webinars, PUT|DELETE /webinars/{room}: the same for the owner's webinars
 *
 *   room.register     GET|POST /m/{code}/register   a meeting's join form, then the room or "registered"
 *   room.registered   GET  /m/{code}/r/{token}      "You're registered": personal link, add to calendar (+ /ics)
 *   room.embed        GET|POST /embed/m/{code}(/register)   the same on another website, in a frame (no session or
 *                                                       cookies there; the POST has no CSRF token to check)
 *
 * The room's owner (the host) records in the browser, saved only on their computer:
 * meet-rec.begin|update keep the recording's row (nothing is uploaded).
 * meet.live.* sends the stage live to other platforms through Meetly Streamer, the Windows app; meet.comments
 * brings its comments from Facebook and YouTube back to the host.
 * The Studio's scene templates (meet.templates.*) and presets (meet.presets.*) are the owner's, reused across rooms.
 * The room's live calls are /api/meet/v1 (routes/meet-api.php).
 */
Route::get('/join', [MeetRoomController::class, 'join'])->name('join');
Route::get('/m/{code}', [MeetRoomController::class, 'show'])->where('code', '[A-Za-z0-9\-]{6,20}')->middleware('noindex')->name('room');
Route::middleware('noindex')->where(['code' => '[A-Za-z0-9\-]{6,20}', 'token' => '[A-Za-z0-9]{40}'])->group(function () {
    Route::get('/m/{code}/register', [MeetRegistrationController::class, 'show'])->name('room.register');
    Route::post('/m/{code}/register', [MeetRegistrationController::class, 'store'])->middleware('throttle:10,1')->name('room.register.store');
    Route::get('/m/{code}/r/{token}', [MeetRegistrationController::class, 'done'])->name('room.registered');
    Route::get('/m/{code}/r/{token}/ics', [MeetRegistrationController::class, 'ics'])->name('room.registered.ics');
    Route::get('/embed/m/{code}', [MeetRegistrationController::class, 'embed'])->name('room.embed');
    Route::post('/embed/m/{code}/register', [MeetRegistrationController::class, 'embedStore'])->middleware('throttle:10,1')->name('room.embed.register');
});

Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('/meetings', [MeetingsController::class, 'index'])->name('meetings.index');
    Route::post('/meetings/instant', [MeetingsController::class, 'instant'])->middleware('throttle:20,1')->name('meetings.instant');
    Route::post('/meetings', [MeetingsController::class, 'store'])->middleware('throttle:30,1')->name('meetings.store');
    Route::put('/meetings/{room}', [MeetingsController::class, 'update'])->whereNumber('room')->name('meetings.update');
    Route::delete('/meetings/{room}', [MeetingsController::class, 'destroy'])->whereNumber('room')->name('meetings.destroy');

    Route::get('/webinars', [WebinarsController::class, 'index'])->name('webinars.index');
    Route::post('/webinars', [WebinarsController::class, 'store'])->middleware('throttle:30,1')->name('webinars.store');
    Route::put('/webinars/{room}', [WebinarsController::class, 'update'])->whereNumber('room')->name('webinars.update');
    Route::delete('/webinars/{room}', [WebinarsController::class, 'destroy'])->whereNumber('room')->name('webinars.destroy');

    Route::whereNumber(['room', 'registration', 'media'])->group(function () {
        Route::get('/meetings/{room}', [MeetingManageController::class, 'show'])->name('meetings.show');
        Route::put('/meetings/{room}/join-form', [MeetingManageController::class, 'saveForm'])->name('meetings.join-form');
        Route::put('/meetings/{room}/dates', [MeetingManageController::class, 'skipDate'])->name('meetings.dates');
        Route::put('/meetings/{room}/emails', [MeetingManageController::class, 'saveEmails'])->name('meetings.emails');
        Route::post('/meetings/{room}/emails/preview', [MeetingManageController::class, 'previewEmail'])->middleware('throttle:60,1,meet-email-preview')->name('meetings.emails.preview');
        Route::post('/meetings/{room}/emails/test', [MeetingManageController::class, 'sendTestEmail'])->middleware('throttle:5,10,meet-email-test')->name('meetings.emails.test');
        Route::put('/meetings/{room}/webhook', [MeetingManageController::class, 'saveWebhook'])->name('meetings.webhook');
        Route::post('/meetings/{room}/webhook/test', [MeetingManageController::class, 'testWebhook'])->middleware('throttle:10,1')->name('meetings.webhook.test');
        Route::get('/meetings/{room}/registrations.csv', [MeetingManageController::class, 'exportRegistrations'])->name('meetings.export.registrations');
        Route::get('/meetings/{room}/attendance.csv', [MeetingManageController::class, 'exportAttendance'])->name('meetings.export.attendance');
        Route::delete('/meetings/{room}/registrations/{registration}', [MeetingManageController::class, 'cancelRegistration'])->name('meetings.registrations.cancel');
        Route::delete('/meetings/{room}/files/{media}', [MeetingManageController::class, 'deleteFile'])->name('meetings.files.destroy');
        Route::put('/meetings/{room}/autopilot', [MeetingManageController::class, 'saveAutopilot'])->middleware('throttle:60,1')->name('meetings.autopilot');
        Route::put('/meetings/{room}/certificates', [MeetCertificatesController::class, 'save'])->name('meetings.certificates');
        Route::post('/meetings/{room}/certificates', [MeetCertificatesController::class, 'give'])->middleware('throttle:60,1')->name('meetings.certificates.give');
        Route::post('/meetings/{room}/certificates/session', [MeetCertificatesController::class, 'session'])->middleware('throttle:20,1')->name('meetings.certificates.session');
        Route::get('/meetings/{room}/certificates/print', [MeetCertificatesController::class, 'print'])->middleware('noindex')->name('meetings.certificates.print');
        Route::post('/meetings/{room}/certificates/{certificate}/send', [MeetCertificatesController::class, 'send'])->whereNumber('certificate')->middleware('throttle:30,1')->name('meetings.certificates.send');
        Route::delete('/meetings/{room}/certificates/{certificate}', [MeetCertificatesController::class, 'revoke'])->whereNumber('certificate')->name('meetings.certificates.revoke');
        Route::post('/meetings/{room}/polls', [MeetingPollsController::class, 'store'])->name('meetings.polls.store');
        Route::put('/meetings/{room}/polls/{poll}', [MeetingPollsController::class, 'update'])->whereNumber('poll')->name('meetings.polls.update');
        Route::delete('/meetings/{room}/polls/{poll}', [MeetingPollsController::class, 'destroy'])->whereNumber('poll')->name('meetings.polls.destroy');
        Route::get('/meetings/{room}/polls.csv', [MeetingPollsController::class, 'exportPolls'])->name('meetings.export.polls');
        Route::get('/meetings/{room}/questions.csv', [MeetingPollsController::class, 'exportQuestions'])->name('meetings.export.questions');
        // AI notes: made in steps by the owner's AI, downloaded as text, deleted
        Route::post('/meetings/{room}/notes/{session}', [MeetingNotesController::class, 'make'])->whereNumber('session')->middleware('throttle:60,1')->name('meetings.notes.make');
        Route::get('/meetings/{room}/notes/{session}.txt', [MeetingNotesController::class, 'download'])->whereNumber('session')->name('meetings.notes.download');
        Route::delete('/meetings/{room}/notes/{session}', [MeetingNotesController::class, 'destroy'])->whereNumber('session')->name('meetings.notes.destroy');
    });
});

// The host's room page (signed in, the room's owner): recording, the library pickers, a fresh CSRF token.
Route::middleware('auth')->prefix('meet')->group(function () {
    Route::post('/rec/begin', [MeetRecordController::class, 'begin'])->name('meet-rec.begin');
    Route::post('/rec/update', [MeetRecordController::class, 'update'])->name('meet-rec.update');
    Route::get('/library', [MeetRecordController::class, 'library'])->name('meet.library');
    Route::get('/media-link', [MeetRecordController::class, 'mediaLink'])->name('meet.media-link');
    Route::get('/csrf', [MeetRoomController::class, 'csrf'])->name('meet.csrf');
    // A Google Slides deck (shared "Anyone with the link") → a PDF in the library, for the stage's presentations.
    Route::post('/slides/google', [MeetSlidesController::class, 'google'])->middleware('throttle:20,1')->name('meet.slides.google');

    // Going live on Facebook, YouTube, TikTok and others through Meetly Streamer, the Windows app.
    Route::get('/live', [MeetLiveController::class, 'setup'])->name('meet.live.setup');
    Route::post('/live', [MeetLiveController::class, 'begin'])->middleware('throttle:20,1')->name('meet.live.begin');
    Route::get('/live/{stream}', [MeetLiveController::class, 'show'])->whereNumber('stream')->name('meet.live.show');
    Route::post('/live/{stream}/stop', [MeetLiveController::class, 'stop'])->whereNumber('stream')->name('meet.live.stop');
    // The live video's comments on Facebook and YouTube, for the host (in the meeting, and in a window of their own).
    Route::get('/comments/{code}', [MeetCommentsController::class, 'index'])->where('code', '[A-Za-z0-9\-]{6,20}')->middleware('throttle:120,1')->name('meet.comments');
    Route::get('/comments/{code}/window', [MeetCommentsController::class, 'window'])->where('code', '[A-Za-z0-9\-]{6,20}')->middleware('noindex')->name('meet.comments.window');

    // The Studio's scene templates: scenes saved to reuse in any of the account's rooms.
    Route::get('/scene-templates', [MeetSceneTemplateController::class, 'index'])->name('meet.templates.index');
    Route::post('/scene-templates', [MeetSceneTemplateController::class, 'store'])->middleware('throttle:60,1')->name('meet.templates.store');
    Route::put('/scene-templates/{template}', [MeetSceneTemplateController::class, 'update'])->whereNumber('template')->middleware('throttle:60,1')->name('meet.templates.update');
    Route::delete('/scene-templates/{template}', [MeetSceneTemplateController::class, 'destroy'])->whereNumber('template')->name('meet.templates.destroy');
    // The Studio's presets: a whole Studio setup (every scene and its look) to load into any of the account's rooms.
    Route::get('/studio-presets', [MeetStudioPresetController::class, 'index'])->name('meet.presets.index');
    Route::post('/studio-presets', [MeetStudioPresetController::class, 'store'])->middleware('throttle:30,1')->name('meet.presets.store');
    Route::delete('/studio-presets/{preset}', [MeetStudioPresetController::class, 'destroy'])->whereNumber('preset')->name('meet.presets.destroy');
});
