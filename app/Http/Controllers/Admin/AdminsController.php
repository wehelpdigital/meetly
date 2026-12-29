<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Admin\AccountActionException;
use App\Services\Admin\AccountActions;
use App\Services\Admin\AdminActor;
use App\Support\LiveList;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\View\View;

/**
 * Admin > Admins: who can open /admin, 20 a page (past 8 of them a search by name or e-mail, in place: LiveList,
 * fragment "admins"); grant by e-mail, revoke (never yourself, never the last one).
 */
class AdminsController extends Controller
{
    private const PER_PAGE = 20;

    /** More admins than this get a search. */
    private const SEARCH_PAST = 8;

    public function index(Request $request): View|Response
    {
        $search = LiveList::search($request);
        $all = User::query()->where('is_admin', true);
        $count = (clone $all)->count();

        return LiveList::respond($request, view('admin.admins', [
            'admins' => $all->tap(fn (Builder $query) => LiveList::whereWords($query, $search, ['name', 'email']))
                ->orderBy('name')->orderBy('id')->paginate(self::PER_PAGE)->withQueryString(),
            'adminCount' => $count,
            'search' => $search,
            'searchable' => $count > self::SEARCH_PAST || $search !== '',
        ]), 'admins');
    }

    public function store(Request $request, AccountActions $actions): RedirectResponse
    {
        $data = $request->validateWithBag('grant', ['email' => ['required', 'email', 'max:190']]);
        $user = User::query()->where('email', mb_strtolower(trim($data['email'])))->first();
        if (! $user) {
            return back()->withInput()->withErrors(['email' => 'No LemonJuice account uses that e-mail. They need to sign up first.'], 'grant');
        }

        try {
            return redirect()->route('admin.admins.index')->with('success', $actions->setAdmin($user, true, AdminActor::fromRequest($request)));
        } catch (AccountActionException $e) {
            return back()->withInput()->withErrors(['email' => $e->getMessage()], 'grant');
        }
    }
}
