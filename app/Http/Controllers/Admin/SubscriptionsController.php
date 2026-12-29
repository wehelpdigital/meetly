<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Subscription;
use App\Models\User;
use App\Support\LiveList;
use App\Support\Plans;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\View\View;

/**
 * Admin > Subscriptions: paid plans running now, ending in the next 7 days,
 * and lapsed (ended, not renewed), plus the history of every plan period
 * (the subscriptions table: payments and admin changes), 30 a page. The
 * tabs, the search and the plan load only the list, in place (LiveList,
 * fragment "subscriptions").
 */
class SubscriptionsController extends Controller
{
    public const VIEWS = ['active' => 'Active', 'expiring' => 'Ending in 7 days', 'lapsed' => 'Lapsed', 'history' => 'History'];

    public function index(Request $request): View|Response
    {
        $view = array_key_exists((string) $request->query('view'), self::VIEWS) ? (string) $request->query('view') : 'active';
        $plan = (string) $request->query('plan', '');
        // only the history has free periods (a tab picked with Free still chosen shows every plan)
        if ($plan === 'free' && $view !== 'history') {
            $plan = '';
        }
        $q = LiveList::search($request);
        $now = now();

        $paid = fn () => User::query()->where('plan', '!=', 'free')->whereNotNull('plan_ends_at')->where('email', 'not like', '%@meetly.invalid');
        $counts = [
            'active' => $paid()->where('plan_ends_at', '>', $now)->count(),
            'expiring' => $paid()->whereBetween('plan_ends_at', [$now, $now->copy()->addDays(7)])->count(),
            'lapsed' => $paid()->where('plan_ends_at', '<=', $now)->count(),
            'history' => Subscription::query()->count(),
        ];

        $search = fn (Builder $query) => $query->where(fn (Builder $query) => $query->where('name', 'like', '%'.$q.'%')->orWhere('email', 'like', '%'.$q.'%'));

        if ($view === 'history') {
            $rows = Subscription::query()
                ->with('user:id,name,email')
                ->when(Plans::exists($plan), fn (Builder $query) => $query->where('plan', $plan))
                ->when($q !== '', fn (Builder $query) => $query->whereHas('user', $search))
                ->latest('id')
                ->paginate(30)
                ->withQueryString();
        } else {
            $rows = $paid()
                ->when($view === 'active', fn (Builder $query) => $query->where('plan_ends_at', '>', $now)->orderBy('plan_ends_at'))
                ->when($view === 'expiring', fn (Builder $query) => $query->whereBetween('plan_ends_at', [$now, $now->copy()->addDays(7)])->orderBy('plan_ends_at'))
                ->when($view === 'lapsed', fn (Builder $query) => $query->where('plan_ends_at', '<=', $now)->orderByDesc('plan_ends_at'))
                ->when(Plans::exists($plan), fn (Builder $query) => $query->where('plan', $plan))
                ->when($q !== '', $search)
                ->paginate(30)
                ->withQueryString();
        }

        return LiveList::respond($request, view('admin.subscriptions', [
            'view' => $view,
            'rows' => $rows,
            'counts' => $counts,
            'filters' => ['plan' => $plan, 'q' => $q],
            'plans' => Plans::all(),
        ]), 'subscriptions');
    }
}
