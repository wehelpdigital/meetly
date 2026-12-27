<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Admin\AccountActionException;
use App\Services\Admin\AccountActions;
use App\Services\Admin\AdminActor;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** Admin > Admins: who can open /admin; grant by e-mail, revoke (never yourself, never the last one). */
class AdminsController extends Controller
{
    public function index(): View
    {
        return view('admin.admins', [
            'admins' => User::query()->where('is_admin', true)->orderBy('name')->get(),
        ]);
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
