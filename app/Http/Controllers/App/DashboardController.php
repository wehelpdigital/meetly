<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Models\MeetRecording;
use App\Models\MeetRoom;
use App\Models\MeetSession;
use App\Models\Payment;
use App\Services\Usage\UsageMeter;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** Home after login: start/join/schedule, what's next, recent meetings and recordings, plan usage. */
class DashboardController extends Controller
{
    public function index(Request $request, UsageMeter $usage): View
    {
        $user = $request->user();

        $upcoming = MeetRoom::active()->forUser($user->id)
            ->whereNotNull('scheduledAt')
            ->where('scheduledAt', '>=', now()->subHours(2))
            ->orderBy('scheduledAt')
            ->limit(5)
            ->get();

        $live = MeetRoom::active()->forUser($user->id)->where('status', 'live')->latest('lastActiveAt')->limit(3)->get();

        $recentSessions = MeetSession::query()
            ->with('room:id,title,code,engine,delete_status')
            ->where('usersId', $user->id)
            ->whereNotNull('endedAt')
            ->latest('startedAt')
            ->limit(5)
            ->get();

        $recordings = MeetRecording::active()->forUser($user->id)
            ->with('media:id,thumbPath,status')
            ->latest()
            ->limit(4)
            ->get();

        $openPayment = Payment::query()->where('user_id', $user->id)->whereIn('status', Payment::OPEN)->latest()->first();

        $stats = [
            'meetings' => MeetSession::query()->where('usersId', $user->id)->count(),
            'recordings' => MeetRecording::active()->forUser($user->id)->count(),
            'rooms' => MeetRoom::active()->forUser($user->id)->count(),
        ];

        return view('app.dashboard', [
            'user' => $user,
            'summary' => $usage->summary($user),
            'canUseLargeRooms' => $usage->canUseLargeRooms($user),
            'upcoming' => $upcoming,
            'live' => $live,
            'recentSessions' => $recentSessions,
            'recordings' => $recordings,
            'openPayment' => $openPayment,
            'stats' => $stats,
        ]);
    }
}
