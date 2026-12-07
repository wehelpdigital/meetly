<?php

namespace App\Services\Meet;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The ICE servers a meeting's browsers use to find each other (port of DS
 * AXIS's MeetIce): free STUN always (enough for most home and mobile
 * networks), plus Cloudflare Realtime TURN relays for strict office/school
 * firewalls when config('meetly.turn') has a key:
 *
 *   CLOUDFLARE_TURN_KEY_ID + CLOUDFLARE_TURN_API_TOKEN. Checked 2026-12-02 in
 *   Cloudflare's docs: POST
 *   https://rtc.live.cloudflare.com/v1/turn/keys/{keyId}/credentials/generate-ice-servers
 *   with "Authorization: Bearer {token}" and {"ttl": 86400} answers 201
 *   {"iceServers": [{"urls": [stun...]}, {"urls": [turn:..., turns:...], "username", "credential"}]}
 *   (the older .../credentials/generate gave one object, not a list; both are read).
 *   Kept for 6 hours, so most joins never call Cloudflare.
 *
 * Never throws: when Cloudflare cannot be reached the browsers get STUN only
 * (logged), and a failure is remembered for a minute so joins stay fast.
 */
final class MeetIce
{
    /** Always offered (free, no account). */
    public const STUN = [
        'stun:stun.cloudflare.com:3478',
        'stun:stun.l.google.com:19302',
    ];

    private const CLOUDFLARE_URL = 'https://rtc.live.cloudflare.com/v1/turn/keys/%s/credentials/generate-ice-servers';

    /** How long the credentials work (seconds). */
    private const TTL = 86400;

    /** How long they are reused (seconds). */
    private const CACHE = 6 * 3600;

    /** {iceServers: [...], ttl: seconds} for RTCPeerConnection. */
    public static function servers(): array
    {
        $servers = [self::stunOnly()];
        $ttl = self::TTL;
        try {
            $cf = self::cloudflare();
            if ($cf) {
                $servers = array_merge($servers, $cf['servers']);
                $ttl = max(60, $cf['ttl'] - (now()->getTimestamp() - $cf['at']));
            }
        } catch (Throwable $e) {
            report($e);
        }

        return ['iceServers' => $servers, 'ttl' => $ttl];
    }

    /** STUN only: what a browser that has not joined yet is told. */
    public static function stunOnly(): array
    {
        return ['urls' => self::STUN];
    }

    /** A TURN key is configured. */
    public static function hasTurn(): bool
    {
        return trim((string) config('meetly.turn.key_id')) !== '' && trim((string) config('meetly.turn.api_token')) !== '';
    }

    /** @return array{servers: array, ttl: int, at: int}|null */
    private static function cloudflare(bool $fresh = false): ?array
    {
        if (! self::hasTurn()) {
            return null;
        }
        $keyId = trim((string) config('meetly.turn.key_id'));
        $token = trim((string) config('meetly.turn.api_token'));
        $cacheKey = 'meet:ice:cf:'.sha1($keyId.'|'.$token);
        if (! $fresh) {
            $hit = Cache::get($cacheKey);
            if (is_array($hit)) {
                return empty($hit['failed']) ? $hit : null;
            }
        }

        $got = null;
        try {
            $res = Http::timeout(5)->connectTimeout(3)->acceptJson()->withToken($token)
                ->post(sprintf(self::CLOUDFLARE_URL, rawurlencode($keyId)), ['ttl' => self::TTL]);
            if ($res->successful()) {
                $servers = self::turnOnly($res->json('iceServers'));
                if ($servers) {
                    $got = ['servers' => $servers, 'ttl' => self::TTL, 'at' => now()->getTimestamp()];
                } else {
                    Log::warning('Meet: Cloudflare TURN answered without TURN servers.');
                }
            } else {
                Log::warning('Meet: Cloudflare TURN answered HTTP '.$res->status().'.');
            }
        } catch (Throwable $e) {
            Log::warning('Meet: Cloudflare TURN could not be reached: '.$e->getMessage());
        }

        try {
            $got
                ? Cache::put($cacheKey, $got, self::CACHE)
                : Cache::put($cacheKey, ['failed' => true], 60);
        } catch (Throwable $e) {
            report($e);
        }

        return $got;
    }

    /**
     * Cloudflare's entries that carry credentials, without its STUN addresses
     * (ours come first) and without port 53, which browsers block or time out on.
     */
    private static function turnOnly(mixed $ice): array
    {
        if (! is_array($ice)) {
            return [];
        }
        if (isset($ice['urls'])) {
            $ice = [$ice]; // the older answer: one object
        }
        $out = [];
        foreach ($ice as $entry) {
            if (! is_array($entry) || empty($entry['username']) || empty($entry['credential'])) {
                continue;
            }
            $urls = array_values(array_filter((array) ($entry['urls'] ?? []), fn ($u) => is_string($u)
                && preg_match('/^turns?:/i', $u)
                && ! preg_match('/:53(\?|$)/', $u)));
            if ($urls) {
                $out[] = ['urls' => $urls, 'username' => (string) $entry['username'], 'credential' => (string) $entry['credential']];
            }
        }

        return $out;
    }
}
