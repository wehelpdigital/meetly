<?php

namespace App\Services\Admin;

use App\Jobs\SyncClientToAxis;
use App\Mail\PasswordChangedMail;
use App\Mail\SignInLinkMail;
use App\Models\User;
use App\Services\Account\AccountDeletion;
use App\Services\Account\TwoFactor;
use App\Services\Billing\Subscriptions;
use App\Services\Mother\MotherAdmin;
use App\Support\Plans;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

/**
 * What an admin can do to an account, from Meetly's /admin or from DS AXIS
 * (direct signed calls, AxisAccountController). Every action is audited
 * (admin_actions) and returns the sentence the admin reads; a refusal throws
 * AccountActionException. Passwords and sign-in links are never logged or
 * shown: links go to the account's own e-mail.
 *
 *   sendPasswordResetLink  Laravel's password broker (the usual reset e-mail)
 *   setPassword            a new password; optionally tells the customer it changed
 *   sendSignInLink         a one-time, 30-minute signed sign-in link by e-mail
 *   verifyEmail            marks the e-mail verified
 *   disableTwoFactor       turns two-step sign-in off, for someone who lost their phone and recovery codes
 *   setPlan / changeWebinarTime / setStatus   plan, webinar time, suspension (synced to DS AXIS)
 *   setAdmin               make / revoke admin (never yourself, never the last admin)
 *   delete                 the account (type its e-mail; never yourself, never the last admin)
 */
class AccountActions
{
    /** Reset and sign-in e-mails per account in SEND_WINDOW seconds. */
    public const SEND_LIMIT = 3;

    public const SEND_WINDOW = 600;

    public const SIGN_IN_MINUTES = 30;

    public function __construct(
        private AdminAudit $audit,
        private AccountDeletion $deletion,
        private Subscriptions $subscriptions,
        private MotherAdmin $mother,
    ) {}

    public function sendPasswordResetLink(User $target, AdminActor $by): string
    {
        $this->guardDeleted($target);
        $this->throttleSends('reset', $target);

        $status = Password::broker()->sendResetLink(['email' => $target->email]);
        if ($status === Password::RESET_THROTTLED) {
            throw new AccountActionException('A reset link was sent a moment ago. Please wait a minute before sending another.', 429);
        }
        if ($status !== Password::RESET_LINK_SENT) {
            throw new AccountActionException('The reset link could not be sent ('.__($status).').');
        }

        $this->audit->record($by, 'password.reset_link', $target);

        return 'A password reset link is on its way to '.$target->email.'.';
    }

    public function setPassword(User $target, string $password, bool $notify, AdminActor $by): string
    {
        $this->guardDeleted($target);
        if ($by->isUser($target)) {
            throw new AccountActionException('Change your own password in Settings.');
        }

        $target->forceFill(['password' => $password, 'remember_token' => Str::random(60)])->save();
        AccountDeletion::endSessions($target);
        if ($notify) {
            Mail::to($target)->queue(new PasswordChangedMail($target));
        }

        $this->audit->record($by, 'password.set', $target, ['notified' => $notify]);

        return 'The new password is set'.($notify ? ' and '.$target->firstName().' was told by e-mail' : '').'. They were signed out everywhere.';
    }

    public function sendSignInLink(User $target, AdminActor $by): string
    {
        $this->guardDeleted($target);
        $this->throttleSends('sign-in', $target);

        $nonce = Str::random(48);
        $expiresAt = now()->addMinutes(self::SIGN_IN_MINUTES);
        Cache::put(self::signInKey($nonce), $target->id, $expiresAt);
        $url = URL::temporarySignedRoute('login.link', $expiresAt, ['user' => $target->id, 'nonce' => $nonce]);

        Mail::to($target)->queue(new SignInLinkMail($target, $url, self::SIGN_IN_MINUTES));
        $this->audit->record($by, 'signin.link', $target);

        return 'A one-time sign-in link (good for '.self::SIGN_IN_MINUTES.' minutes) is on its way to '.$target->email.'.';
    }

    /** The account a one-time sign-in link opens (used up by this call), or null. */
    public static function redeemSignInLink(int $userId, string $nonce): ?User
    {
        $owner = Cache::pull(self::signInKey($nonce));

        return (int) $owner === $userId ? User::find($userId) : null;
    }

    public function verifyEmail(User $target, AdminActor $by): string
    {
        $this->guardDeleted($target);
        if ($target->hasVerifiedEmail()) {
            return $target->email.' was already verified.';
        }

        $target->markEmailAsVerified();
        $this->audit->record($by, 'email.verified', $target);

        return $target->email.' is now verified.';
    }

    public function disableTwoFactor(User $target, AdminActor $by): string
    {
        $this->guardDeleted($target);
        if (! $target->hasTwoFactor()) {
            return 'Two-step sign-in was already off for '.$target->email.'.';
        }

        TwoFactor::disable($target);
        $this->audit->record($by, 'two-factor.off', $target);

        return 'Two-step sign-in is off for '.$target->email.'. Their password alone signs them in now; they can turn it on again in Settings › Security.';
    }

    /** A plan by hand: free ends a paid plan now; a paid plan runs to $endsAt (a date, end of that day). */
    public function setPlan(User $target, string $plan, ?string $endsAt, string $reason, AdminActor $by): string
    {
        $this->guardDeleted($target);
        if (! Plans::exists($plan)) {
            throw new AccountActionException('Choose a plan.');
        }
        if (Plans::isRetired($plan)) {
            throw new AccountActionException(Plans::get($plan)['name'].' is no longer offered. Choose Free or '.Plans::get('starter')['name'].'. Webinar time can be added to any plan.');
        }

        $before = ['plan' => $target->planKey(), 'endsAt' => $target->planEndsAt()?->toDateString()];
        $ends = $plan === 'free' || ! $endsAt ? null : Carbon::parse($endsAt)->endOfDay()->toIso8601String();
        $this->subscriptions->setPlan($target, $plan, $ends, $reason);
        $target->refresh();

        $this->audit->record($by, 'plan.set', $target, [
            'before' => $before,
            'after' => ['plan' => $target->planKey(), 'endsAt' => $target->planEndsAt()?->toDateString()],
            'reason' => $reason,
        ]);
        SyncClientToAxis::dispatch($target->id);

        return $plan === 'free'
            ? $target->firstName().' is on Free now.'
            : $target->firstName().' is on '.Plans::get($plan)['name'].' until '.$target->planEndsAt()?->format('M j, Y').'.';
    }

    /** Webinar time added (positive hours) or taken off the unused part (negative). */
    public function changeWebinarTime(User $target, float $hours, int $validDays, string $reason, AdminActor $by): string
    {
        $this->guardDeleted($target);
        $minutes = (int) round($hours * 60);
        if ($minutes === 0) {
            throw new AccountActionException('Type how many hours to add (or a minus number to take off).');
        }

        $changed = $this->subscriptions->grantHours($target, $hours, $validDays, $reason);
        $this->audit->record($by, 'webinar-time.changed', $target, [
            'askedMinutes' => $minutes,
            'changedMinutes' => $changed,
            'validDays' => $minutes > 0 ? $validDays : null,
            'reason' => $reason,
        ]);
        SyncClientToAxis::dispatch($target->id);

        if ($changed > 0) {
            return 'Added '.Plans::minutesLabel($changed).' of webinar time (valid for '.$validDays.' days).';
        }
        if ($changed < 0) {
            return 'Took off '.Plans::minutesLabel(abs($changed)).'.'.(abs($changed) < abs($minutes) ? ' That was all the unused time left.' : '');
        }

        return 'There was no unused webinar time to take off.';
    }

    /** Suspend or reactivate. DS AXIS decides status, so it hears first (when Meetly is linked to it). */
    public function setStatus(User $target, string $status, string $reason, AdminActor $by): string
    {
        $this->guardDeleted($target);
        if (! in_array($status, ['active', 'suspended'], true)) {
            throw new AccountActionException('Choose suspend or reactivate.');
        }
        if ($status === 'suspended' && $by->isUser($target)) {
            throw new AccountActionException('You can\'t suspend your own account.');
        }

        if ($by->via !== 'axis' && $this->mother->configured()) {
            $answer = $this->mother->clientStatus($target->axisRef(), $status, $reason, $by);
            if (! $answer['ok']) {
                throw new AccountActionException('DS AXIS did not take the change, so nothing was changed: '.($answer['message'] ?: 'no answer').'.', 502);
            }
        }

        $this->subscriptions->setStatus($target, $status, $reason);
        $this->audit->record($by, 'status.'.$status, $target, ['reason' => $reason]);

        return $status === 'suspended' ? $target->firstName().'\'s account is on hold.' : $target->firstName().'\'s account is active again.';
    }

    public function setAdmin(User $target, bool $makeAdmin, AdminActor $by): string
    {
        $this->guardDeleted($target);
        if ($makeAdmin) {
            if ($target->is_admin) {
                return $target->name.' is already an admin.';
            }
            $target->forceFill(['is_admin' => true])->save();
            $this->audit->record($by, 'admin.granted', $target);

            return $target->name.' is now an admin.';
        }

        if (! $target->is_admin) {
            return $target->name.' is not an admin.';
        }
        if ($by->isUser($target)) {
            throw new AccountActionException('You can\'t revoke your own admin rights. Ask another admin.');
        }
        $this->guardLastAdmin($target, 'revoked');

        $target->forceFill(['is_admin' => false])->save();
        $this->audit->record($by, 'admin.revoked', $target);

        return $target->name.' is no longer an admin.';
    }

    public function delete(User $target, string $typedEmail, AdminActor $by): string
    {
        $this->guardDeleted($target);
        if (mb_strtolower(trim($typedEmail)) !== mb_strtolower($target->email)) {
            throw new AccountActionException('Type the account\'s e-mail exactly to confirm.');
        }
        if ($by->isUser($target)) {
            throw new AccountActionException('You can\'t delete your own account from here.');
        }
        if ($target->is_admin) {
            $this->guardLastAdmin($target, 'deleted');
        }

        $email = $target->email;
        $this->audit->record($by, 'account.deleted', $target, ['email' => $email, 'name' => $target->name]);
        $this->deletion->delete($target, 'Deleted by '.($by->via === 'axis' ? 'DS AXIS' : 'a LemonJuice admin').' on '.now()->toDateString());

        if ($by->via !== 'axis' && $this->mother->configured()) {
            $this->mother->clientStatus($target->axisRef(), 'suspended', 'Account deleted in LemonJuice admin', $by);
        }

        return 'The account '.$email.' was deleted.';
    }

    public static function signInKey(string $nonce): string
    {
        return 'meetly:signin-link:'.hash('sha256', $nonce);
    }

    private function throttleSends(string $kind, User $target): void
    {
        $key = 'admin-send:'.$kind.':'.$target->id;
        if (RateLimiter::tooManyAttempts($key, self::SEND_LIMIT)) {
            $minutes = (int) ceil(RateLimiter::availableIn($key) / 60);

            throw new AccountActionException('Enough e-mails were sent to this account for now. Try again in '.$minutes.' minute'.($minutes === 1 ? '' : 's').'.', 429);
        }
        RateLimiter::hit($key, self::SEND_WINDOW);
    }

    private function guardLastAdmin(User $target, string $what): void
    {
        if (User::query()->where('is_admin', true)->whereKeyNot($target->id)->doesntExist()) {
            throw new AccountActionException('This is the last admin, so it can\'t be '.$what.'. Make someone else an admin first.');
        }
    }

    private function guardDeleted(User $target): void
    {
        if (str_ends_with((string) $target->email, '@meetly.invalid')) {
            throw new AccountActionException('This account was deleted.', 410);
        }
    }
}
