<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Recordings\RecordingController;
use App\Models\MeetRecording;
use App\Models\MeetRoom;
use App\Models\MeetSession;
use App\Models\Payment;
use App\Services\Meet\RecordedWebinars;
use App\Services\Streaming\LiveStreams;
use App\Services\Usage\UsageMeter;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Home after login: start/join/schedule, what's next, recent meetings and
 * recordings, plan usage. A recent recording saved on a computer is looked for
 * on this one in the browser (public/meet-app/js/meet-rec-files.js): its
 * picture when its file is here, a warning when it is not. A meeting live on
 * Facebook or YouTube shows its newest comments as they come (read from
 * meet.comments, as the meeting's Comments tab does) and opens them in a
 * window of their own.
 */
class DashboardController extends Controller
{
    public function index(Request $request, UsageMeter $usage): View
    {
        $user = $request->user();

        $upcoming = MeetRoom::active()->forUser($user->id)
            ->whereNotNull('scheduledAt')
            ->where('scheduledAt', '>=', now()->subHours(2))
            ->orderBy('scheduledAt')
            ->limit(6)
            ->get()
            // a pre-recorded webinar whose video has played is over, however recent
            ->reject(fn (MeetRoom $room) => RecordedWebinars::isOver($room))
            ->take(5)
            ->values();

        $live = MeetRoom::active()->forUser($user->id)->where('status', 'live')->latest('lastActiveAt')->limit(3)->get();
        // the ones live on other platforms too: where
        $onAir = $live->mapWithKeys(fn (MeetRoom $room) => [$room->id => LiveStreams::onAir((int) $room->id)])->filter();

        $recentSessions = MeetSession::query()
            ->with('room:id,title,code,mode,delete_status')
            ->where('usersId', $user->id)
            ->whereNotNull('endedAt')
            ->latest('startedAt')
            ->limit(5)
            ->get();

        $recordings = MeetRecording::active()->forUser($user->id)
            ->with('media:id,thumbPath,status')
            ->latest()
            ->limit(8) // the page shows 4, 6 or 8 of them, as many as fit in two rows
            ->get();

        // what the browser finds each file by: its title, when it started and how long it is
        $recordingFiles = $recordings->map(fn (MeetRecording $r) => [
            'id' => $r->id,
            'title' => $r->title ?: 'Untitled recording',
            'status' => RecordingController::statusOf($r),
            'ts' => $r->startedAt()?->getTimestamp() ?? 0,
            'durationMs' => (int) $r->durationMs,
        ])->values()->all();

        $openPayment = Payment::query()->where('user_id', $user->id)->whereIn('status', Payment::OPEN)->latest()->first();

        $stats = [
            'meetings' => MeetSession::query()->where('usersId', $user->id)->count(),
            'recordings' => MeetRecording::active()->forUser($user->id)->count(),
            'rooms' => MeetRoom::active()->forUser($user->id)->count(),
        ];

        return view('app.dashboard', [
            'user' => $user,
            'summary' => $usage->summary($user),
            'upcoming' => $upcoming,
            'live' => $live,
            'onAir' => $onAir,
            'recentSessions' => $recentSessions,
            'recordings' => $recordings,
            'recordingFiles' => $recordingFiles,
            'openPayment' => $openPayment,
            'stats' => $stats,
        ]);
    }
}
