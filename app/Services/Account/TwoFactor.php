<?php

namespace App\Services\Account;

use App\Mail\TwoFactorCodeMail;
use App\Models\User;
use App\Support\QrCode;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Cookie as HttpCookie;

/**
 * Two-step sign-in: after the password (or Google) Meetly asks for a code.
 *
 *   app        an authenticator app (Google Authenticator, Microsoft Authenticator…): a 6-digit code that
 *              changes every 30 seconds (TOTP, RFC 6238), from a key kept encrypted; each code works once
 *   email      a 6-digit code sent to the account's e-mail, good for 10 minutes and 5 tries
 *   recovery   one of 8 one-time codes shown when two-step sign-in is turned on (only their hashes are kept)
 *
 * A device can be trusted for 30 days (a signed cookie): it stops counting when the password or the
 * two-step settings change. E-mail codes are offered only while Meetly can send e-mail (not the "log" mailer),
 * and are turned on only after a code sent by e-mail was typed back, so a mailbox that never gets them
 * can't lock anyone out.
 */
final class TwoFactor
{
    public const ISSUER = 'LemonJuice.io';

    public const STEP = 30;

    public const DIGITS = 6;

    public const RECOVERY_CODES = 8;

    public const EMAIL_MINUTES = 10;

    public const EMAIL_TRIES = 5;

    public const TRUST_DAYS = 30;

    public const TRUST_COOKIE = 'meetly_trusted_device';

    /** The sign-in waiting for its code, kept in the session for this long. */
    public const PENDING_MINUTES = 10;

    private const PENDING = 'two_factor.login';

    private const BASE32 = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    // ------------------------------------------------------------------
    // The authenticator app

    /** A new key: 20 random bytes, written in base32 (32 letters and digits). */
    public static function newSecret(): string
    {
        $bytes = random_bytes(20);
        $bits = '';
        foreach (str_split($bytes) as $byte) {
            $bits .= str_pad(decbin(ord($byte)), 8, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 5) as $chunk) {
            $out .= self::BASE32[bindec(str_pad($chunk, 5, '0'))];
        }

        return $out;
    }

    /** The code an app shows for $secret during 30-second step $step. */
    public static function codeAt(string $secret, int $step): string
    {
        $key = self::base32Decode($secret);
        $hash = hash_hmac('sha1', pack('N2', $step >> 32 & 0xFFFFFFFF, $step & 0xFFFFFFFF), $key, true);
        $offset = ord($hash[19]) & 0x0F;
        $value = ((ord($hash[$offset]) & 0x7F) << 24) | (ord($hash[$offset + 1]) << 16) | (ord($hash[$offset + 2]) << 8) | ord($hash[$offset + 3]);

        return str_pad((string) ($value % 10 ** self::DIGITS), self::DIGITS, '0', STR_PAD_LEFT);
    }

    public static function currentStep(): int
    {
        return intdiv(now()->getTimestamp(), self::STEP);
    }

    /**
     * The step $code belongs to (now, or one step either side for a slow clock), or null.
     * A step at or before $after is refused, so a code that was used can't be used again.
     */
    public static function matchStep(string $secret, string $code, ?int $after = null): ?int
    {
        $code = self::digits($code);
        if (strlen($code) !== self::DIGITS) {
            return null;
        }
        $now = self::currentStep();
        foreach ([$now, $now - 1, $now + 1] as $step) {
            if (($after === null || $step > $after) && hash_equals(self::codeAt($secret, $step), $code)) {
                return $step;
            }
        }

        return null;
    }

    /** Checks an authenticator code for the account's app (and uses it up). */
    public static function verifyApp(User $user, string $code): bool
    {
        if (! $user->two_factor_confirmed_at || ! $user->two_factor_secret) {
            return false;
        }
        $step = self::matchStep($user->two_factor_secret, $code, $user->two_factor_last_step);
        if ($step === null) {
            return false;
        }
        $user->forceFill(['two_factor_last_step' => $step])->save();

        return true;
    }

    /** The link an authenticator app reads (the QR code holds it). */
    public static function otpauthUrl(User $user, string $secret): string
    {
        $query = 'secret='.$secret.'&issuer='.rawurlencode(self::ISSUER).'&digits='.self::DIGITS.'&period='.self::STEP;
        $label = rawurlencode(self::ISSUER).':'.rawurlencode((string) $user->email);
        // the QR code holds up to 213 bytes: a very long e-mail is left out of the label
        if (strlen('otpauth://totp/'.$label.'?'.$query) > 200) {
            $label = rawurlencode(self::ISSUER);
        }

        return 'otpauth://totp/'.$label.'?'.$query;
    }

    public static function qrSvg(User $user, string $secret): string
    {
        return QrCode::svg(self::otpauthUrl($user, $secret), 4);
    }

    /** "ABCD EFGH …": the key in groups of four, for typing into an app by hand. */
    public static function spaced(string $secret): string
    {
        return trim(chunk_split($secret, 4, ' '));
    }

    // ------------------------------------------------------------------
    // Recovery codes

    /**
     * New recovery codes for the account (the old ones stop working). Returns them to show once.
     *
     * @return list<string>
     */
    public static function newRecoveryCodes(User $user): array
    {
        $codes = [];
        for ($i = 0; $i < self::RECOVERY_CODES; $i++) {
            $codes[] = Str::lower(Str::random(5).'-'.Str::random(5));
        }
        $user->forceFill(['two_factor_recovery_codes' => array_map(fn (string $code) => self::hashCode(self::plain($code)), $codes)])->save();

        return $codes;
    }

    public static function recoveryCodesLeft(User $user): int
    {
        return count((array) $user->two_factor_recovery_codes);
    }

    /** Uses up one recovery code; false when it is not one of them. */
    public static function useRecoveryCode(User $user, string $code): bool
    {
        $hash = self::hashCode(self::plain($code));
        $left = (array) $user->two_factor_recovery_codes;
        foreach ($left as $i => $kept) {
            if (hash_equals((string) $kept, $hash)) {
                unset($left[$i]);
                $user->forceFill(['two_factor_recovery_codes' => array_values($left)])->save();

                return true;
            }
        }

        return false;
    }

    // ------------------------------------------------------------------
    // Codes by e-mail

    /** Meetly can send e-mail (anything but the "log" mailer, which only writes it down). */
    public static function emailAvailable(): bool
    {
        return config('mail.default') !== 'log';
    }

    /** Sends a fresh code to the account's e-mail, for $purpose (sign-in | setup). */
    public static function sendEmailCode(User $user, string $purpose): void
    {
        $code = str_pad((string) random_int(0, 10 ** self::DIGITS - 1), self::DIGITS, '0', STR_PAD_LEFT);
        Cache::put(self::emailKey($user, $purpose), ['hash' => self::hashCode($code), 'tries' => 0], now()->addMinutes(self::EMAIL_MINUTES));
        Mail::to($user)->send(new TwoFactorCodeMail($user, $code, self::EMAIL_MINUTES, $purpose));
    }

    /** Checks (and uses up) the e-mailed code; after 5 wrong tries it stops working. */
    public static function verifyEmailCode(User $user, string $purpose, string $code): bool
    {
        $key = self::emailKey($user, $purpose);
        $sent = Cache::get($key);
        if (! is_array($sent)) {
            return false;
        }
        if (hash_equals((string) $sent['hash'], self::hashCode(self::digits($code)))) {
            Cache::forget($key);

            return true;
        }
        $sent['tries'] = (int) $sent['tries'] + 1;
        $sent['tries'] >= self::EMAIL_TRIES ? Cache::forget($key) : Cache::put($key, $sent, now()->addMinutes(self::EMAIL_MINUTES));

        return false;
    }

    public static function emailCodeWaiting(User $user, string $purpose): bool
    {
        return Cache::has(self::emailKey($user, $purpose));
    }

    // ------------------------------------------------------------------
    // The sign-in waiting for its code

    /** Remembers who typed the right password (or came back from Google), until the code is typed. */
    public static function begin(Request $request, User $user, bool $remember, string $via): void
    {
        $request->session()->put(self::PENDING, ['id' => $user->id, 'remember' => $remember, 'via' => $via, 'at' => now()->getTimestamp()]);
    }

    /** @return array{id: int, remember: bool, via: string, at: int}|null */
    public static function pending(Request $request): ?array
    {
        $pending = $request->session()->get(self::PENDING);
        if (! is_array($pending) || now()->getTimestamp() - (int) ($pending['at'] ?? 0) > self::PENDING_MINUTES * 60) {
            return null;
        }

        return $pending;
    }

    public static function pendingUser(Request $request): ?User
    {
        $pending = self::pending($request);
        $user = $pending ? User::find((int) $pending['id']) : null;

        return $user && $user->hasTwoFactor() ? $user : null;
    }

    public static function finish(Request $request): void
    {
        $request->session()->forget(self::PENDING);
    }

    // ------------------------------------------------------------------
    // Trusted devices

    /** Does this browser skip the code for $user (trusted in the last 30 days, nothing changed since)? */
    public static function trusted(Request $request, User $user): bool
    {
        $value = (string) $request->cookie(self::TRUST_COOKIE, '');
        $parts = explode('|', $value);
        if (count($parts) !== 3 || (int) $parts[0] !== $user->id || (int) $parts[1] < now()->getTimestamp()) {
            return false;
        }

        return hash_equals(self::trustSignature($user, (int) $parts[1]), $parts[2]);
    }

    public static function trustCookie(User $user): HttpCookie
    {
        $until = now()->addDays(self::TRUST_DAYS)->getTimestamp();

        return Cookie::make(self::TRUST_COOKIE, $user->id.'|'.$until.'|'.self::trustSignature($user, $until), self::TRUST_DAYS * 24 * 60, null, null, null, true, false, 'lax');
    }

    /** Needs the code (two-step sign-in is on, and this browser isn't trusted). */
    public static function required(Request $request, User $user): bool
    {
        return $user->hasTwoFactor() && ! self::trusted($request, $user);
    }

    /** Turns two-step sign-in off completely (the app, e-mail codes and the recovery codes). */
    public static function disable(User $user): void
    {
        $user->forceFill([
            'two_factor_secret' => null,
            'two_factor_confirmed_at' => null,
            'two_factor_email_at' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_last_step' => null,
        ])->save();
    }

    private static function trustSignature(User $user, int $until): string
    {
        $state = implode('|', [$user->id, $until, (string) $user->password, (string) $user->two_factor_confirmed_at?->getTimestamp(), (string) $user->two_factor_email_at?->getTimestamp()]);

        return hash_hmac('sha256', $state, (string) config('app.key'));
    }

    private static function emailKey(User $user, string $purpose): string
    {
        return 'two-factor:email:'.$purpose.':'.$user->id;
    }

    private static function hashCode(string $code): string
    {
        return hash_hmac('sha256', $code, (string) config('app.key'));
    }

    /** A recovery code as it is kept: small letters and digits only ("ABCDE-12345" is "abcde12345"). */
    private static function plain(string $code): string
    {
        return Str::lower((string) preg_replace('/[^A-Za-z0-9]/', '', $code));
    }

    private static function digits(string $code): string
    {
        return (string) preg_replace('/\D/', '', $code);
    }

    private static function base32Decode(string $secret): string
    {
        $bits = '';
        foreach (str_split(strtoupper(preg_replace('/[^A-Za-z2-7]/', '', $secret) ?? '')) as $char) {
            $bits .= str_pad(decbin((int) strpos(self::BASE32, $char)), 5, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 8) as $byte) {
            if (strlen($byte) === 8) {
                $out .= chr((int) bindec($byte));
            }
        }

        return $out;
    }
}
