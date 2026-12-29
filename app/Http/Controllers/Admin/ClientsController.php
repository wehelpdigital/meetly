<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AdminAction;
use App\Models\HourCredit;
use App\Models\MeetSession;
use App\Models\User;
use App\Services\Usage\UsageMeter;
use App\Support\LiveList;
use App\Support\Plans;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\View\View;

/**
 * Admin > Clients: every account with search and filters (plan, status,
 * admin, has webinar time), 25 a page, followed in place (LiveList, fragment
 * "clients"), and one account's page with everything an admin can see and do
 * (ClientActionsController).
 */
class ClientsController extends Controller
{
    public function index(Request $request): View|Response
    {
        $filters = [
            'q' => LiveList::search($request),
            'plan' => (string) $request->query('plan', ''),
            'status' => (string) $request->query('status', ''),
            'admin' => $request->boolean('admin'),
            'time' => $request->boolean('time'),
        ];
        $now = now();

        $clients = User::query()
            ->select('users.*')
            ->addSelect(['webinar_minutes' => HourCredit::query()
                ->selectRaw('COALESCE(SUM(minutes - used_minutes), 0)')
                ->whereColumn('hour_credits.user_id', 'users.id')
                ->where('expires_at', '>', $now)])
            ->when($filters['q'] !== '', function (Builder $query) use ($filters) {
                $q = $filters['q'];
                $id = preg_match('/^(?:u_)?(\d+)$/', $q, $m) ? (int) $m[1] : null;
                $query->where(fn (Builder $query) => $query->where('name', 'like', '%'.$q.'%')
                    ->orWhere('email', 'like', '%'.$q.'%')
                    ->orWhere('phone', 'like', '%'.$q.'%')
                    ->when($id, fn (Builder $query) => $query->orWhere('id', $id)));
            })
            ->when($filters['plan'] === 'paying', fn (Builder $query) => $query->where('plan', '!=', 'free')->where('plan_ends_at', '>', $now))
            ->when($filters['plan'] === 'free', fn (Builder $query) => $query->where(fn (Builder $query) => $query->where('plan', 'free')->orWhere('plan_ends_at', '<=', $now)->orWhereNull('plan_ends_at')))
            ->when(Plans::exists($filters['plan']) && $filters['plan'] !== 'free', fn (Builder $query) => $query->where('plan', $filters['plan'])->where('plan_ends_at', '>', $now))
            ->when(in_array($filters['status'], ['active', 'suspended'], true), fn (Builder $query) => $query->where('status', $filters['status']))
            ->when($filters['status'] === 'deleted', fn (Builder $query) => $query->where('email', 'like', '%@meetly.invalid'), fn (Builder $query) => $query->where('email', 'not like', '%@meetly.invalid'))
            ->when($filters['admin'], fn (Builder $query) => $query->where('is_admin', true))
            ->when($filters['time'], fn (Builder $query) => $query->whereHas('hourCredits', fn (Builder $query) => $query->where('expires_at', '>', $now)->whereColumn('used_minutes', '<', 'minutes')))
            ->latest('id')
            ->paginate(25)
            ->withQueryString();

        return LiveList::respond($request, view('admin.clients.index', [
            'clients' => $clients,
            'filters' => $filters,
            'plans' => Plans::all(),
        ]), 'clients');
    }

    public function show(User $user, UsageMeter $usage): View
    {
        return view('admin.clients.show', [
            'client' => $user,
            'summary' => $usage->summary($user),
            'plans' => Plans::all(),
            'meetings' => MeetSession::query()->with('room:id,title,code')->where('usersId', $user->id)->latest('startedAt')->limit(10)->get(),
            'payments' => $user->payments()->latest()->limit(20)->get(),
            'subscriptions' => $user->subscriptions()->latest('starts_at')->limit(10)->get(),
            'tickets' => $user->supportTickets()->latest()->limit(10)->get(),
            'audit' => AdminAction::query()->with('admin:id,name')->where('target_user_id', $user->id)->latest('id')->limit(15)->get(),
            'isDeleted' => str_ends_with((string) $user->email, '@meetly.invalid'),
        ]);
    }
}
