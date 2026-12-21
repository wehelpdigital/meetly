<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\HourCredit;
use App\Models\MeetParticipant;
use App\Models\MeetRoom;
use App\Models\MeetSession;
use App\Models\Payment;
use App\Models\User;
use App\Services\Mother\MotherAdmin;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * Admin home: accounts, paying subscribers, revenue (Meetly's copies of paid
 * DS AXIS checkouts), webinar time sold and used, rooms live now, and what is
 * waiting in DS AXIS (payment reviews, open tickets).
 */
class DashboardController extends Controller
{
    public function index(MotherAdmin $mother): View
    {
        $now = CarbonImmutable::now();
        $monthStart = $now->startOfMonth();
        $lastMonthStart = $monthStart->subMonthNoOverflow();

        $people = User::query()->where('email', 'not like', '%@meetly.invalid');
        $paid = Payment::query()->where('status', 'paid');
        $time = HourCredit::query();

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
                'minutesSold' => (int) (clone $time)->where('source', 'payment')->where('created_at', '>=', $monthStart)->sum('minutes'),
                'minutesUsed' => (int) MeetSession::query()->where('startedAt', '>=', $monthStart)->sum('chargedMinutes'),
                'minutesLeft' => (int) (clone $time)->where('expires_at', '>', $now)->sum(DB::raw('minutes - used_minutes')),
            ],
            'liveRooms' => $liveRooms,
            'present' => $present,
            'axis' => $overview['ok'] ? $overview['data'] : null,
            'axisMessage' => $overview['ok'] ? null : $overview['message'],
        ]);
    }
}
