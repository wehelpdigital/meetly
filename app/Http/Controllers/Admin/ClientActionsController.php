<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Admin\AccountActionException;
use App\Services\Admin\AccountActions;
use App\Services\Admin\AdminActor;
use App\Support\Plans;
use App\Support\WebinarTime;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

/**
 * The actions on Admin > Clients > one client. Each one goes through
 * AccountActions (audited, refusals explained) and comes back to the client
 * page with a message; delete goes back to the list.
 */
class ClientActionsController extends Controller
{
    public function __construct(private AccountActions $actions) {}

    public function resetLink(Request $request, User $user): RedirectResponse
    {
        return $this->run($request, $user, fn (AdminActor $by) => $this->actions->sendPasswordResetLink($user, $by));
    }

    public function password(Request $request, User $user): RedirectResponse
    {
        $data = $request->validateWithBag('password', [
            'password' => ['required', 'confirmed', Password::min(8)],
            'notify' => ['nullable', 'boolean'],
        ]);

        return $this->run($request, $user, fn (AdminActor $by) => $this->actions->setPassword($user, $data['password'], $request->boolean('notify'), $by));
    }

    public function signInLink(Request $request, User $user): RedirectResponse
    {
        return $this->run($request, $user, fn (AdminActor $by) => $this->actions->sendSignInLink($user, $by));
    }

    public function verifyEmail(Request $request, User $user): RedirectResponse
    {
        return $this->run($request, $user, fn (AdminActor $by) => $this->actions->verifyEmail($user, $by));
    }

    public function twoFactorOff(Request $request, User $user): RedirectResponse
    {
        return $this->run($request, $user, fn (AdminActor $by) => $this->actions->disableTwoFactor($user, $by));
    }

    public function plan(Request $request, User $user): RedirectResponse
    {
        $data = $request->validateWithBag('plan', [
            'plan' => ['required', Rule::in(array_diff(Plans::ORDER, Plans::RETIRED))],
            'ends_at' => ['nullable', 'required_unless:plan,free', 'date', 'after:today'],
            'reason' => ['required', 'string', 'max:250'],
        ], [
            'plan.in' => 'Choose Free or '.Plans::get('starter')['name'].'. Webinar time can be added to any plan.',
            'ends_at.required_unless' => 'A paid plan needs an end date.',
            'ends_at.after' => 'The end date must be after today.',
        ]);

        return $this->run($request, $user, fn (AdminActor $by) => $this->actions->setPlan($user, $data['plan'], $data['ends_at'] ?? null, $data['reason'], $by));
    }

    public function webinarTime(Request $request, User $user): RedirectResponse
    {
        $data = $request->validateWithBag('time', [
            'hours' => ['required', 'numeric', 'between:-1000,1000', 'multiple_of:0.5', 'not_in:0'],
            'valid_days' => ['nullable', 'integer', 'min:1', 'max:3650'],
            'reason' => ['required', 'string', 'max:250'],
        ], [
            'hours.not_in' => 'Type how many hours to add, or a minus number to take off.',
            'hours.multiple_of' => 'Use whole or half hours.',
        ]);

        return $this->run($request, $user, fn (AdminActor $by) => $this->actions->changeWebinarTime(
            $user, (float) $data['hours'], (int) ($data['valid_days'] ?? WebinarTime::pricing()['validDays']), $data['reason'], $by));
    }

    public function status(Request $request, User $user): RedirectResponse
    {
        $data = $request->validateWithBag('status', [
            'status' => ['required', Rule::in(['active', 'suspended'])],
            'reason' => ['required', 'string', 'max:250'],
        ]);

        return $this->run($request, $user, fn (AdminActor $by) => $this->actions->setStatus($user, $data['status'], $data['reason'], $by));
    }

    public function admin(Request $request, User $user): RedirectResponse
    {
        $request->validate(['make' => ['required', 'boolean']]);

        return $this->run($request, $user, fn (AdminActor $by) => $this->actions->setAdmin($user, $request->boolean('make'), $by));
    }

    public function destroy(Request $request, User $user): RedirectResponse
    {
        $request->validateWithBag('delete', ['confirm_email' => ['required', 'string', 'max:190']]);

        try {
            $message = $this->actions->delete($user, (string) $request->input('confirm_email'), AdminActor::fromRequest($request));
        } catch (AccountActionException $e) {
            return back()->withErrors(['confirm_email' => $e->getMessage()], 'delete')->with('error', $e->getMessage());
        }

        return redirect()->route('admin.clients.index')->with('success', $message);
    }

    /** @param  Closure(AdminActor): string  $action */
    private function run(Request $request, User $user, Closure $action): RedirectResponse
    {
        $back = redirect()->to($request->input('back') === 'admins' ? route('admin.admins.index') : route('admin.clients.show', $user));

        try {
            return $back->with('success', $action(AdminActor::fromRequest($request)));
        } catch (AccountActionException $e) {
            return $back->with('error', $e->getMessage());
        }
    }
}
