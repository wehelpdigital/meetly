<?php

namespace App\Services\Meet;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * LiveKit (the SFU behind large rooms of 11-100 people), without an SDK:
 *
 *   token()       a participant access token (JWT, HS256, signed with the API secret)
 *   roomService() a call to LiveKit's server API (Twirp over HTTP), e.g.
 *                 roomService('DeleteRoom', ['room' => $name]) to end a room for everyone
 *   verifyWebhook() checks a LiveKit webhook's Authorization JWT and body hash
 *
 * Switched off unless config('meetly.livekit.enabled'): configured() is then
 * false, meetings stay at 10 people and nothing here is called.
 *
 * Docs: https://docs.livekit.io/home/get-started/authentication/ (claims: iss = API key,
 * sub = identity, nbf/exp, name, metadata, video grant {room, roomJoin, canPublish,
 * canSubscribe, canPublishData, roomAdmin, ...}).
 */
class LiveKit
{
    public function configured(): bool
    {
        return (bool) config('meetly.livekit.enabled')
            && trim((string) config('meetly.livekit.url')) !== ''
            && trim((string) config('meetly.livekit.api_key')) !== ''
            && trim((string) config('meetly.livekit.api_secret')) !== '';
    }

    /** The wss:// URL browsers connect to. */
    public function url(): string
    {
        return (string) config('meetly.livekit.url');
    }

    /**
     * @param  array<string, mixed>  $grant  extra video-grant fields (e.g. ['roomAdmin' => true])
     */
    public function token(string $room, string $identity, string $name, array $grant = [], ?array $metadata = null, ?int $ttl = null): string
    {
        $now = time();
        $claims = [
            'iss' => (string) config('meetly.livekit.api_key'),
            'sub' => $identity,
            'nbf' => $now - 10,
            'exp' => $now + ($ttl ?? (int) config('meetly.livekit.token_ttl', 21600)),
            'jti' => $identity.'-'.$now,
            'name' => $name,
            'video' => array_merge([
                'room' => $room,
                'roomJoin' => true,
                'canPublish' => true,
                'canSubscribe' => true,
                'canPublishData' => true,
            ], $grant),
        ];
        if ($metadata !== null) {
            $claims['metadata'] = json_encode($metadata, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }

        return $this->jwt($claims);
    }

    /**
     * Calls LiveKit's RoomService (POST {host}/twirp/livekit.RoomService/{method}).
     *
     * @return array<string, mixed>|null the JSON answer, or null when LiveKit could not be reached / refused
     */
    public function roomService(string $method, array $body, ?string $room = null): ?array
    {
        if (! $this->configured()) {
            return null;
        }

        $now = time();
        $token = $this->jwt([
            'iss' => (string) config('meetly.livekit.api_key'),
            'nbf' => $now - 10,
            'exp' => $now + 600,
            'video' => array_filter([
                'roomCreate' => true,
                'roomList' => true,
                'roomAdmin' => true,
                'room' => $room ?? ($body['room'] ?? null),
            ], fn ($v) => $v !== null),
        ]);

        $host = preg_replace('#^ws(s?)://#i', 'http$1://', rtrim($this->url(), '/'));

        try {
            $response = Http::withToken($token)->acceptJson()->asJson()->timeout(10)
                ->post($host.'/twirp/livekit.RoomService/'.$method, (object) $body);
        } catch (ConnectionException $e) {
            report($e);

            return null;
        }

        return $response->successful() ? (array) $response->json() : null;
    }

    /** A LiveKit webhook is genuine: its Authorization JWT is ours and carries the body's sha256. */
    public function verifyWebhook(string $body, ?string $authorization): bool
    {
        if (! $this->configured() || ! $authorization) {
            return false;
        }
        $jwt = trim(preg_replace('/^Bearer\s+/i', '', $authorization));
        $parts = explode('.', $jwt);
        if (count($parts) !== 3) {
            return false;
        }
        [$head, $payload, $signature] = $parts;
        $expected = $this->b64(hash_hmac('sha256', $head.'.'.$payload, (string) config('meetly.livekit.api_secret'), true));
        if (! hash_equals($expected, $signature)) {
            return false;
        }
        $claims = json_decode((string) base64_decode(strtr($payload, '-_', '+/')), true);
        if (! is_array($claims) || ($claims['iss'] ?? null) !== config('meetly.livekit.api_key')) {
            return false;
        }
        if (isset($claims['exp']) && (int) $claims['exp'] < time() - 60) {
            return false;
        }

        return hash_equals((string) ($claims['sha256'] ?? ''), base64_encode(hash('sha256', $body, true)));
    }

    private function jwt(array $claims): string
    {
        $head = $this->b64((string) json_encode(['alg' => 'HS256', 'typ' => 'JWT']));
        $body = $this->b64((string) json_encode($claims, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        $signature = $this->b64(hash_hmac('sha256', $head.'.'.$body, (string) config('meetly.livekit.api_secret'), true));

        return $head.'.'.$body.'.'.$signature;
    }

    private function b64(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }
}
