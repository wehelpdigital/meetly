<?php

use App\Http\Controllers\Meet\MeetApiController;
use App\Http\Controllers\Meet\MeetBreakoutController;
use App\Http\Controllers\Meet\MeetCastController;
use App\Http\Controllers\Meet\MeetCollabController;
use App\Http\Controllers\Meet\MeetNotesController;
use App\Http\Controllers\Meet\MeetPollController;
use App\Http\Controllers\Meet\MeetQuestionController;
use Illuminate\Support\Facades\Route;

/*
 * The meeting room's live calls (owned by the meeting-room build), mounted
 * at /api/meet/v1 by api.php with the name prefix "meet-api.": join, poll,
 * signal, chat, scene, host, stage (webinars: hands, the line, who is up),
 * cast (webinars: the broadcast to the audience), profile, leave, ice, and working together:
 * board (the whiteboard), file (share a file in the chat; 25 MB), polls and
 * vote (polls and quizzes), ask and questions (Q&A), breakout (breakout rooms), notes (AI notes) and the
 * shared file's signed download link (file/{id}/{name}, no peer needed).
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
    Route::post('/cast', MeetCastController::class)->name('cast');
    Route::post('/profile', [MeetApiController::class, 'profile'])->name('profile');
    Route::post('/leave', [MeetApiController::class, 'leave'])->name('leave');
    Route::get('/ice', [MeetApiController::class, 'ice'])->name('ice');
    Route::post('/board', [MeetCollabController::class, 'board'])->name('board');
    Route::post('/file', [MeetCollabController::class, 'file'])->name('file-upload');
    // polls and quizzes (hosts run them, everyone answers once) and questions for the hosts (Q&A)
    Route::post('/polls', [MeetPollController::class, 'polls'])->name('polls');
    Route::post('/vote', [MeetPollController::class, 'vote'])->name('vote');
    Route::post('/ask', [MeetQuestionController::class, 'ask'])->name('ask');
    Route::post('/questions', [MeetQuestionController::class, 'questions'])->name('questions');
    // breakout rooms (a meeting split into small groups for a while)
    Route::post('/breakout', MeetBreakoutController::class)->name('breakout');
    // AI notes (every browser writes down its own person while a host has them on; hosts make the notes)
    Route::post('/notes', MeetNotesController::class)->name('notes');
    // a file shared in a meeting's chat: the signed link the chat hands out (a day), always a download
    Route::get('/file/{id}/{name}', [MeetCollabController::class, 'download'])
        ->whereNumber('id')->where('name', '[A-Za-z0-9._\-]{1,200}')->middleware('signed')->name('file');
});
