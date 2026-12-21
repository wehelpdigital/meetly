<?php

namespace Tests\Feature\Meet;

use App\Models\HourCredit;
use App\Models\MeetRoom;
use App\Models\User;
use App\Services\Meet\MeetRooms;
use App\Services\Usage\WebinarMinutes;
use Illuminate\Testing\TestResponse;

/**
 * Rooms and people for the meeting tests (the meet tables have no
 * factories): a room of a given owner, joining it through the live API as a
 * guest or as the host (with the owner's ticket), polling, webinar time for
 * the owner, and webinars that may use it.
 */
trait MakesMeetings
{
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

    /** Webinar time for $owner: one lot, valid for a year. */
    protected function giveWebinarTime(User $owner, int $minutes): HourCredit
    {
        WebinarMinutes::forget($owner);

        return HourCredit::create([
            'user_id' => $owner->id,
            'minutes' => $minutes,
            'expires_at' => now()->addYear(),
            'source' => 'payment',
            'note' => 'Test webinar time',
        ]);
    }

    /**
     * A webinar for $maxPeople people, of a Starter owner with $minutes of webinar time unless an owner is given.
     *
     * @param  array<string, mixed>  $attributes  columns, as for meetRoom()
     */
    protected function webinarRoom(?User $owner = null, array $attributes = [], int $maxPeople = 200, int $minutes = 600): MeetRoom
    {
        $owner ??= User::factory()->onPlan('starter')->create();
        if ($minutes > 0) {
            $this->giveWebinarTime($owner, $minutes);
        }
        $room = $this->meetRoom($owner, ['mode' => 'webinar'] + $attributes);
        $room->forceFill(['settings' => ['maxPeople' => $maxPeople] + (array) $room->settings])->save();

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
}
