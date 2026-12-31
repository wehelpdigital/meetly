<?php

namespace App\Services\Calendar;

use App\Models\CalendarLink;
use App\Models\CloudApp;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Google Calendar, through LemonJuice's Google project (the one that saves recordings to Drive: CloudApp google).
 * Two permissions are asked:
 *
 *   calendar.events.freebusy  when the person's calendars are busy (never what the events are): booking pages skip
 *                             those times
 *   calendar.events.owned     events on the calendars they own: each booking is added to their main calendar, and
 *                             taken off when it is cancelled (Google lets people untick it: then nothing is added)
 *
 * plus openid and email, to show which Google account is connected.
 */
final class GoogleCalendar
{
    public const FREEBUSY = 'https://www.googleapis.com/auth/calendar.events.freebusy';

    public const EVENTS = 'https://www.googleapis.com/auth/calendar.events.owned';

    private const API = 'https://www.googleapis.com/calendar/v3/';

    /** The longest stretch one free/busy question covers (Google limits it). */
    public const MAX_DAYS = 60;

    public function connectUrl(CloudApp $app, string $redirect, string $state): string
    {
        return 'https://accounts.google.com/o/oauth2/v2/auth?'.http_build_query([
            'client_id' => $app->client_id,
            'redirect_uri' => $redirect,
            'response_type' => 'code',
            'scope' => implode(' ', ['openid', 'email', self::FREEBUSY, self::EVENTS]),
            'access_type' => 'offline',   // a refresh token, so it keeps working
            'include_granted_scopes' => 'false',
            'prompt' => 'select_account consent',
            'state' => $state,
        ]);
    }

    /**
     * The code from Google's sign-in → the tokens, which account, and what Google allowed.
     *
     * @return array{access_token: string, refresh_token: string, expires_in: int, email: string|null, can_add_events: bool}
     */
    public function connect(CloudApp $app, string $code, string $redirect): array
    {
        $tokens = $this->token($app, ['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => $redirect]);
        if (empty($tokens['refresh_token'])) {
            throw new RuntimeException('Google did not give lasting access. Connect again and allow what it asks.');
        }
        $granted = explode(' ', (string) ($tokens['scope'] ?? ''));
        if (! in_array(self::FREEBUSY, $granted, true)) {
            throw new RuntimeException('LemonJuice needs to see when your calendar is busy. Connect again and tick that box.');
        }

        return [
            'access_token' => (string) $tokens['access_token'],
            'refresh_token' => (string) $tokens['refresh_token'],
            'expires_in' => (int) ($tokens['expires_in'] ?? 3600),
            'email' => self::emailOf((string) ($tokens['id_token'] ?? '')),
            'can_add_events' => in_array(self::EVENTS, $granted, true),
        ];
    }

    /**
     * When the main calendar is busy between two instants.
     *
     * @return list<array{0: int, 1: int}> unix [from, until)
     */
    public function busy(CalendarLink $link, CloudApp $app, CarbonImmutable $from, CarbonImmutable $until): array
    {
        $token = $this->accessToken($link, $app);
        $busy = [];
        for ($start = $from->utc(); $start->lt($until); $start = $start->addDays(self::MAX_DAYS)) {
            $end = $start->addDays(self::MAX_DAYS)->min($until->utc());
            $answer = (array) $this->call($token, 'POST', 'freeBusy', [
                'timeMin' => $start->toRfc3339String(),
                'timeMax' => $end->toRfc3339String(),
                'items' => [['id' => 'primary']],
            ])->json('calendars.primary');
            if (! empty($answer['errors'])) {
                throw new RuntimeException('Google Calendar did not say when you are busy ('.($answer['errors'][0]['reason'] ?? 'error').').');
            }
            foreach ((array) ($answer['busy'] ?? []) as $b) {
                $a = strtotime((string) ($b['start'] ?? ''));
                $z = strtotime((string) ($b['end'] ?? ''));
                if ($a !== false && $z !== false && $z > $a) {
                    $busy[] = [$a, $z];
                }
            }
        }

        return $busy;
    }

    /**
     * Adds an event to the main calendar (no invitation is sent to anyone). Returns its id.
     *
     * @param  array{summary: string, description: string, location: string, start: CarbonImmutable, end: CarbonImmutable, zone: string}  $event
     */
    public function addEvent(CalendarLink $link, CloudApp $app, array $event): string
    {
        $id = (string) $this->call($this->accessToken($link, $app), 'POST', 'calendars/primary/events?sendUpdates=none', [
            'summary' => mb_substr($event['summary'], 0, 250),
            'description' => mb_substr($event['description'], 0, 4000),
            'location' => mb_substr($event['location'], 0, 500),
            'start' => ['dateTime' => $event['start']->timezone($event['zone'])->toRfc3339String(), 'timeZone' => $event['zone']],
            'end' => ['dateTime' => $event['end']->timezone($event['zone'])->toRfc3339String(), 'timeZone' => $event['zone']],
            'source' => ['title' => 'LemonJuice.io', 'url' => $event['location']],
        ])->json('id');
        if ($id === '') {
            throw new RuntimeException('Google Calendar did not add the booking.');
        }

        return $id;
    }

    /** Takes an event off the main calendar (one already gone is fine). */
    public function removeEvent(CalendarLink $link, CloudApp $app, string $eventId): void
    {
        $response = $this->request($this->accessToken($link, $app), 'DELETE', 'calendars/primary/events/'.rawurlencode($eventId).'?sendUpdates=none');
        if (! in_array($response->status(), [404, 410], true)) {
            $this->checked($response);
        }
    }

    public function revoke(CalendarLink $link): void
    {
        try {
            $this->http()->asForm()->post('https://oauth2.googleapis.com/revoke', ['token' => (string) $link->refresh_token]);
        } catch (ConnectionException) {
            // only cleaning up: the person can also remove LemonJuice at myaccount.google.com
        }
    }

    // ------------------------------------------------------------------

    /** The e-mail in the id token Google just handed over (straight from Google over TLS, so read, not verified). */
    private static function emailOf(string $idToken): ?string
    {
        $parts = explode('.', $idToken);
        if (count($parts) !== 3) {
            return null;
        }
        $claims = json_decode((string) base64_decode(strtr($parts[1], '-_', '+/'), true), true);
        $email = is_array($claims) ? ($claims['email'] ?? null) : null;

        return is_string($email) && filter_var($email, FILTER_VALIDATE_EMAIL) ? mb_substr($email, 0, 190) : null;
    }

    /** The access token, renewed when it has (nearly) run out. */
    private function accessToken(CalendarLink $link, CloudApp $app): string
    {
        if ($link->access_token && $link->token_expires_at?->gt(now()->addMinutes(2))) {
            return (string) $link->access_token;
        }
        $tokens = $this->token($app, ['grant_type' => 'refresh_token', 'refresh_token' => (string) $link->refresh_token]);
        $link->forceFill([
            'access_token' => (string) $tokens['access_token'],
            'token_expires_at' => now()->addSeconds((int) ($tokens['expires_in'] ?? 3600)),
        ])->save();

        return (string) $tokens['access_token'];
    }

    /**
     * @param  array<string, string>  $grant
     * @return array<string, mixed>
     */
    private function token(CloudApp $app, array $grant): array
    {
        $response = $this->ask(fn () => $this->http()->asForm()->post('https://oauth2.googleapis.com/token', [
            'client_id' => $app->client_id,
            'client_secret' => $app->client_secret,
        ] + $grant));
        if ($response->successful() && is_string($response->json('access_token'))) {
            return (array) $response->json();
        }

        throw new RuntimeException(match ($response->json('error')) {
            'invalid_grant' => 'Google’s sign-in for your calendar has ended. Press Connect again.',
            'invalid_client', 'unauthorized_client', 'redirect_uri_mismatch' => 'Google Calendar is not set up correctly at LemonJuice. Please tell us through Help & support.',
            default => 'Google did not finish the sign-in. Try again in a moment.',
        });
    }

    /** @param  array<string, mixed>|null  $body */
    private function call(string $token, string $method, string $path, ?array $body = null): Response
    {
        return $this->checked($this->request($token, $method, $path, $body));
    }

    /** @param  array<string, mixed>|null  $body */
    private function request(string $token, string $method, string $path, ?array $body = null): Response
    {
        return $this->ask(fn () => $this->http()->withToken($token)->send($method, self::API.$path, $body === null ? [] : ['json' => $body]));
    }

    /** The answer, or Google's reason as a message for people. */
    private function checked(Response $response): Response
    {
        if ($response->successful()) {
            return $response;
        }
        $reason = (string) $response->json('error.errors.0.reason');

        throw new RuntimeException(match (true) {
            $response->status() === 401 => 'Google signed LemonJuice out of your calendar. Press Connect again.',
            in_array($reason, ['accessNotConfigured', 'SERVICE_DISABLED'], true) => 'Google Calendar is not switched on at LemonJuice yet. Please tell us through Help & support.',
            in_array($reason, ['insufficientPermissions', 'forbidden'], true) || $response->status() === 403 => 'Google did not give LemonJuice that permission for your calendar. Press Connect again and allow it.',
            in_array($reason, ['rateLimitExceeded', 'userRateLimitExceeded', 'quotaExceeded'], true) || $response->status() === 429 => 'Google Calendar is busy. Try again in a few minutes.',
            default => 'Google Calendar had a problem ('.$response->status().'). Try again in a moment.',
        });
    }

    private function http(): PendingRequest
    {
        return Http::acceptJson()->connectTimeout(3)->timeout(8);
    }

    /** @param  callable(): Response  $call */
    private function ask(callable $call): Response
    {
        try {
            return $call();
        } catch (ConnectionException) {
            throw new RuntimeException('Google Calendar did not answer. Try again in a moment.');
        }
    }
}
