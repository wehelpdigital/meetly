<?php

namespace Tests\Feature\Meet;

use App\Models\HourCredit;
use App\Models\MeetParticipant;
use App\Models\MeetRoom;
use App\Models\User;
use App\Services\Meet\MeetRooms;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/**
 * Rooms and people for the meeting tests (the meet tables have no
 * factories): a room of a given owner, joining it through the live API as a
 * guest or as the host (with the owner's ticket), polling, credits for the
 * owner (credit lots) and rooms that may use them, and LiveKit switched on
 * or off with config() overrides (never real keys).
 */
trait MakesMeetings
{
    /** A test-only LiveKit secret (HS256 needs 32+ bytes; never a real key). */
    protected string $liveKitSecret = 'meetly-tests-livekit-secret-0123456789abcdef';

    protected function withLiveKit(): void
    {
        config([
            'meetly.livekit.enabled' => true,
            'meetly.livekit.url' => 'wss://lk.meetly.test',
            'meetly.livekit.api_key' => 'APItestkey',
            'meetly.livekit.api_secret' => $this->liveKitSecret,
        ]);
    }

    protected function withoutLiveKit(): void
    {
        config(['meetly.livekit.enabled' => false, 'meetly.livekit.url' => null, 'meetly.livekit.api_key' => null, 'meetly.livekit.api_secret' => null]);
    }

    /**
     * @param  array<string, mixed>  $attributes  columns; 'settings' are merged over the defaults
     */
    protected function meetRoom(User $owner, array $attributes = []): MeetRoom
    {
        $settings = MeetRooms::cleanSettings($attributes['settings'] ?? []);
        unset($attributes['settings']);

        return MeetRoom::create(array_merge([
            'usersId' => $owner->id,
            'code' => MeetRoom::newCode(),
            'title' => 'Weekly team sync',
            'mode' => 'meeting',
            'engine' => 'p2p',
            'settings' => $settings,
            'status' => 'idle',
            'delete_status' => 'active',
        ], $attributes));
    }

    /**
     * @param  array<string, mixed>  $extra  more of the join body (passcode, ticket, rejoin...)
     */
    protected function join(MeetRoom $room, string $name = 'Ana', array $extra = []): TestResponse
    {
        return $this->postJson(route('meet-api.join'), array_merge(['code' => $room->code, 'name' => $name], $extra));
    }

    /**
     * A guest joined (asserting it worked): {peerId, secret, role, status, ...}.
     *
     * @return array<string, mixed>
     */
    protected function joinAsGuest(MeetRoom $room, string $name = 'Ana', array $extra = []): array
    {
        return $this->join($room, $name, $extra)->assertOk()->assertJsonPath('success', true)->json('data');
    }

    /**
     * The owner joined with their ticket, so as the host.
     *
     * @return array<string, mixed>
     */
    protected function joinAsHost(MeetRoom $room): array
    {
        $ticket = MeetRooms::ticket($room, (int) $room->usersId);

        return $this->join($room, 'Host', ['ticket' => $ticket])->assertOk()->assertJsonPath('data.role', 'host')->json('data');
    }

    /**
     * @param  array<string, mixed>  $joined  a join answer
     * @return array<string, string>
     */
    protected function peerHeaders(array $joined): array
    {
        return ['X-Meet-Peer' => $joined['peerId'], 'X-Meet-Secret' => $joined['secret']];
    }

    /**
     * @param  array<string, mixed>  $joined
     * @param  array<string, mixed>  $body
     */
    protected function poll(array $joined, array $body = []): TestResponse
    {
        return $this->postJson(route('meet-api.poll'), $body, $this->peerHeaders($joined));
    }

    /**
     * @param  array<string, mixed>  $joined
     * @param  array<string, mixed>  $body  {action, peerId?, ...}
     */
    protected function hostAction(array $joined, array $body): TestResponse
    {
        return $this->postJson(route('meet-api.host'), $body, $this->peerHeaders($joined));
    }

    /** Attendee time already spent on LiveKit in the owner's rooms this cycle (to use their credits up). */
    protected function spendLargeRoomMinutes(MeetRoom $room, int $minutes): void
    {
        MeetParticipant::create([
            'roomId' => $room->id,
            'engine' => 'livekit',
            'peerId' => (string) Str::uuid(),
            'secretHash' => hash('sha256', Str::random(40)),
            'name' => 'Earlier guest',
            'role' => 'guest',
            'status' => 'left',
            'joinedAt' => now(),
            'lastSeenAt' => now()->subMinutes(5),
            'leftAt' => now()->subMinutes(5),
            'seconds' => $minutes * 60,
            'livekitSeconds' => $minutes * 60,
        ]);
    }

    /** A bought credit lot for $owner (1 credit = 60 attendee-minutes on LiveKit). */
    protected function giveCredits(User $owner, float $credits): HourCredit
    {
        return HourCredit::create([
            'user_id' => $owner->id,
            'minutes' => (int) round($credits * 60),
            'expires_at' => now()->addYear(),
            'source' => 'payment',
            'note' => 'Test credits',
        ]);
    }

    /**
     * A room that may grow past 10 people on credits ("Let more than 10 people in"), of a Starter
     * owner with $credits credits unless an owner is given.
     *
     * @param  array<string, mixed>  $attributes  columns, as for meetRoom()
     */
    protected function creditRoom(?User $owner = null, array $attributes = [], int $maxPeople = 30, float $credits = 50): MeetRoom
    {
        $owner ??= User::factory()->onPlan('starter')->create();
        if ($credits > 0) {
            $this->giveCredits($owner, $credits);
        }
        $room = $this->meetRoom($owner, $attributes);
        $room->forceFill(['settings' => array_merge((array) $room->settings, ['useCredits' => true, 'maxPeople' => $maxPeople])])->save();

        return $room;
    }

    /**
     * $count guests joined (asserting each worked), named Guest 1, Guest 2...
     *
     * @return list<array<string, mixed>>
     */
    protected function fillWithGuests(MeetRoom $room, int $count, int $from = 1): array
    {
        $joined = [];
        foreach (range($from, $from + $count - 1) as $n) {
            $joined[] = $this->joinAsGuest($room, 'Guest '.$n);
        }

        return $joined;
    }

    /**
     * The JWT's claims, after checking its HS256 signature with the test secret.
     *
     * @return array<string, mixed>
     */
    protected function jwtClaims(string $jwt): array
    {
        $parts = explode('.', $jwt);
        $this->assertCount(3, $parts, 'A JWT has three parts.');
        [$head, $body, $signature] = $parts;
        $decode = fn (string $part) => json_decode((string) base64_decode(strtr($part, '-_', '+/')), true);

        $this->assertSame(['alg' => 'HS256', 'typ' => 'JWT'], $decode($head));
        $expected = rtrim(strtr(base64_encode(hash_hmac('sha256', $head.'.'.$body, $this->liveKitSecret, true)), '+/', '-_'), '=');
        $this->assertTrue(hash_equals($expected, $signature), 'The token is signed with the API secret.');

        return $decode($body);
    }
}
