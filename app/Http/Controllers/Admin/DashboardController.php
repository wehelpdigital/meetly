<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\HourCredit;
use App\Models\MeetParticipant;
use App\Models\MeetRoom;
use App\Models\MeetSession;
use App\Models\Payment;
use App\Models\User;
use App\Services\Meet\MeetRooms;
use App\Services\Mother\MotherAdmin;
use App\Support\Credits;
use Carbon\CarbonImmutable;
use Illuminate\View\View;

/**
 * Admin home: accounts, paying subscribers, revenue (Meetly's copies of paid
 * DS AXIS checkouts), credits, LiveKit use and its estimated cost (while it
 * is switched on, or was used this month), rooms live now, and what is
 * waiting in DS AXIS (payment reviews, open tickets).
 */
class DashboardController extends Controller
{
    /** LiveKit Cloud's plan and per-minute price (Dec 2026) and a round exchange rate, for the cost estimate. */
    public const LIVEKIT_MONTHLY_USD = 50.0;

    public const LIVEKIT_USD_PER_MINUTE = 0.0005;

    public const USD_TO_PHP = 58.0;

    public function index(MotherAdmin $mother): View
    {
        $now = CarbonImmutable::now();
        $monthStart = $now->startOfMonth();
        $lastMonthStart = $monthStart->subMonthNoOverflow();

        $people = User::query()->where('email', 'not like', '%@meetly.invalid');
        $paid = Payment::query()->where('status', 'paid');
        // Everything credits pay for; a webinar's audience (a run of engine "watch") doesn't touch LiveKit.
        $credited = MeetParticipant::query()->where('joinedAt', '>=', $monthStart);
        $creditedSeconds = (int) (clone $credited)->sum('livekitSeconds');
        $watchedSeconds = (int) (clone $credited)->whereIn('sessionId', MeetSession::query()->where('engine', 'watch')->select('id'))->sum('livekitSeconds');
        $livekitMinutes = (int) round(($creditedSeconds - $watchedSeconds) / 60);

        $liveRooms = MeetRoom::active()->where('status', 'live')->with('owner:id,name,email')->latest('lastActiveAt')->limit(10)->get();
        $present = MeetParticipant::query()->present()->whereIn('roomId', $liveRooms->pluck('id'))
            ->selectRaw('roomId, COUNT(*) as people')->groupBy('roomId')->pluck('people', 'roomId');

        $overview = $mother->overview();

        return view('admin.dashboard', [
            'stats' => [
                'users' => (clone $people)->count(),
                'new7' => (clone $people)->where('created_at', '>=', $now->subDays(7))->count(),
                'new30' => (clone $people)->where('created_at', '>=', $now->subDays(30))->count(),
                'paying' => User::query()->where('plan', '!=', 'free')->where('plan_ends_at', '>', $now)->count(),
                'admins' => User::query()->where('is_admin', true)->count(),
                'revenueThisMonth' => (float) (clone $paid)->where('paid_at', '>=', $monthStart)->sum('amount'),
                'revenueLastMonth' => (float) (clone $paid)->whereBetween('paid_at', [$lastMonthStart, $monthStart])->sum('amount'),
                'creditsSold' => Credits::fromMinutes((int) HourCredit::query()->where('source', 'payment')->where('created_at', '>=', $monthStart)->sum('minutes')),
                'creditsUsed' => Credits::fromMinutes((int) round($creditedSeconds / 60)),
                'creditsOutstanding' => Credits::fromMinutes((int) HourCredit::query()->where('expires_at', '>', $now)->selectRaw('COALESCE(SUM(minutes - used_minutes), 0) as left_minutes')->value('left_minutes')),
                'livekitOn' => MeetRooms::growsWithCredits(false),
                'livekitMinutes' => $livekitMinutes,
                'livekitCost' => round((self::LIVEKIT_MONTHLY_USD + $livekitMinutes * self::LIVEKIT_USD_PER_MINUTE) * self::USD_TO_PHP, 2),
            ],
            'liveRooms' => $liveRooms,
            'present' => $present,
            'axis' => $overview['ok'] ? $overview['data'] : null,
            'axisMessage' => $overview['ok'] ? null : $overview['message'],
        ]);
    }
}
