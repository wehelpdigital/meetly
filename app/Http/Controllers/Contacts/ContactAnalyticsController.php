<?php

namespace App\Http\Controllers\Contacts;

use App\Http\Controllers\Controller;
use App\Models\CrmActivity;
use App\Models\CrmTag;
use App\Models\MeetRoom;
use App\Services\Crm\CustomerAnalytics;
use App\Services\Selling\Products;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Contacts › Analytics (App\Services\Crm\CustomerAnalytics): how the host's contacts behave across their meetings
 * and webinars, with their engagement scores. On the Starter plan, like Products › Reports: on the free plan the
 * page shows what it would show, locked, with the way to upgrade.
 *
 *   index   GET  /contacts/analytics   ?range=7|30|90|all, tag, meeting, source
 */
class ContactAnalyticsController extends Controller
{
    public function index(Request $request): View
    {
        $user = $request->user();
        $paid = Products::allowed($user);
        $filters = CustomerAnalytics::filters($request, $user);
        $roomIds = CrmActivity::where('user_id', $user->id)->whereNotNull('room_id')->select('room_id')->distinct();

        return view('contacts.analytics', [
            'paid' => $paid,
            'filters' => $filters,
            'report' => $paid ? CustomerAnalytics::for($user, $filters) : null,
            'tags' => CrmTag::where('user_id', $user->id)->orderBy('name')->get(['id', 'name', 'color']),
            'meetings' => MeetRoom::where('usersId', $user->id)->whereIn('id', $roomIds)->latest('id')->limit(300)->get(['id', 'title', 'mode', 'scheduledAt', 'delete_status']),
        ]);
    }
}
