<?php

use App\Http\Controllers\Teams\TeamController;
use App\Http\Controllers\Teams\WorkspaceController;
use Illuminate\Support\Facades\Route;

/*
 * Team accounts (App\Services\Teams\Teams). The owner's side, in their own account (never open to members):
 *
 *   team.index            GET    /team                         the upgrade, the team's name, its members and invitations
 *   team.update           PUT    /team                         the name members see
 *   team.members.store    POST   /team/members                 invite by e-mail, with what they may open
 *   team.members.update   PUT    /team/members/{member}        what they may open
 *   team.members.destroy  DELETE /team/members/{member}        remove them (their access ends at once)
 *   team.members.link     POST   /team/members/{member}/link   a new invitation link
 *
 * The member's side:
 *
 *   workspaces.index   GET    /workspaces            their own account and every team they may work in (also right after signing in)
 *   workspaces.switch  POST   /workspaces/switch     work in a team, or in their own account
 *   workspaces.accept  POST   /workspaces/invites/{member}   join a team that invited their e-mail
 *   workspaces.leave   DELETE /workspaces/{member}   leave a team
 *   team.join          GET    /team/join/{token}     the invitation link (no login needed to read it)
 *   team.accept        POST   /team/join/{token}
 */
Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('/team', [TeamController::class, 'index'])->name('team.index');
    Route::put('/team', [TeamController::class, 'update'])->name('team.update');
    Route::post('/team/members', [TeamController::class, 'storeMember'])->middleware('throttle:30,1')->name('team.members.store');
    Route::whereNumber('member')->group(function () {
        Route::put('/team/members/{member}', [TeamController::class, 'updateMember'])->name('team.members.update');
        Route::delete('/team/members/{member}', [TeamController::class, 'destroyMember'])->name('team.members.destroy');
        Route::post('/team/members/{member}/link', [TeamController::class, 'newLink'])->middleware('throttle:30,1')->name('team.members.link');
    });

    Route::get('/workspaces', [WorkspaceController::class, 'index'])->name('workspaces.index');
    Route::post('/workspaces/switch', [WorkspaceController::class, 'switch'])->middleware('throttle:60,1')->name('workspaces.switch');
    Route::post('/workspaces/invites/{member}', [WorkspaceController::class, 'acceptByEmail'])->whereNumber('member')->middleware('throttle:20,1')->name('workspaces.accept');
    Route::delete('/workspaces/{member}', [WorkspaceController::class, 'leave'])->whereNumber('member')->name('workspaces.leave');
    Route::post('/team/join/{token}', [WorkspaceController::class, 'accept'])->where('token', '[A-Za-z0-9]{40}')->middleware('throttle:20,1')->name('team.accept');
});

Route::get('/team/join/{token}', [WorkspaceController::class, 'join'])->where('token', '[A-Za-z0-9]{40}')->middleware(['noindex', 'throttle:30,1'])->name('team.join');
