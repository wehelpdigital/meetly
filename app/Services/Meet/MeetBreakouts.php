<?php

namespace App\Services\Meet;

use App\Models\MeetParticipant;
use App\Models\MeetRoom;

/**
 * Breakout rooms: a host splits a meeting into small groups for a while, then
 * brings everyone back (meet-breakout.js on the page).
 *
 * Kept as JSON in meet_rooms.breakout:
 *
 *   state      draft (set up, not open) | open | closing (everyone goes back at closesAt)
 *   rooms      [{id: r1.., name}] (1 to MAX_ROOMS)
 *   assign     {peerId: room id}: who is in which room; anyone not in it is in the main room
 *   choose     people pick a room themselves
 *   back       people may go back to the main room themselves
 *   minutes    the rooms close by themselves after this long (0: when a host closes them)
 *   countdown  seconds people get to finish when the rooms close (0: at once)
 *   openedAt, endsAt, closesAt   server ms
 *   help       [{peerId, name, room, at}]: who asked a host to come
 *
 * Nothing runs on a timer: current() reads the clock, so rooms whose time is up
 * are closing, and closed ones are a draft again (the same rooms and people,
 * ready to open once more). The pages connect only to the people in their own
 * room; a chat message written in a room is for that room (meet_messages.grp).
 */
final class MeetBreakouts
{
    public const MAX_ROOMS = 10;

    /** @var list<int> */
    public const MINUTES = [0, 5, 10, 15, 20, 30, 45, 60];

    /** @var list<int> */
    public const COUNTDOWNS = [0, 10, 30, 60, 120];

    /** A host's message to every room (meet_messages.grp). */
    public const EVERY_ROOM = '*';

    /**
     * The rooms as they are now (time read from the clock), or null when there are none.
     *
     * @return array<string, mixed>|null
     */
    public static function current(MeetRoom $room, ?int $nowMs = null): ?array
    {
        $b = is_string($room->breakout) && $room->breakout !== '' ? json_decode($room->breakout, true) : null;
        if (! is_array($b) || empty($b['rooms']) || $room->isWebinar()) {
            return null;
        }
        $now = $nowMs ?? MeetRooms::nowMs();
        if (($b['state'] ?? '') === 'open' && ! empty($b['endsAt']) && $now >= (int) $b['endsAt']) {
            $b['state'] = 'closing';
            $b['closesAt'] = (int) $b['endsAt'] + 1000 * (int) ($b['countdown'] ?? 0);
        }
        if (($b['state'] ?? '') === 'closing' && $now >= (int) ($b['closesAt'] ?? 0)) {
            $b = self::closed($b);
        }

        return $b;
    }

    /** Are the rooms open (or closing): people are in them. */
    public static function isOpen(?array $b): bool
    {
        return $b !== null && in_array($b['state'] ?? '', ['open', 'closing'], true);
    }

    /** The room someone is in now ('' : the main room). */
    public static function groupOf(?array $b, string $peerId): string
    {
        if (! self::isOpen($b)) {
            return '';
        }
        $id = (string) ($b['assign'][$peerId] ?? '');

        return self::hasRoom($b, $id) ? $id : '';
    }

    /** The room a chat message from $p goes to while the rooms are open (null: the main room). */
    public static function chatGroup(MeetRoom $room, MeetParticipant $p): ?string
    {
        $g = self::groupOf(self::current($room), (string) $p->peerId);

        return $g === '' ? null : $g;
    }

    /**
     * What a page is told (poll, join): the rooms and who is in which. A draft only for hosts; the
     * asks for help only for hosts.
     *
     * @return array<string, mixed>|null
     */
    public static function forClient(MeetRoom $room, ?MeetParticipant $for): ?array
    {
        $b = self::current($room);
        if ($b === null) {
            return null;
        }
        $host = $for !== null && $for->isHost();
        if (! $host && ! self::isOpen($b)) {
            return null;
        }
        $out = [
            'state' => (string) $b['state'],
            'rooms' => array_values($b['rooms']),
            'assign' => (object) ($b['assign'] ?? []),
            'choose' => (bool) ($b['choose'] ?? false),
            'back' => (bool) ($b['back'] ?? true),
            'minutes' => (int) ($b['minutes'] ?? 0),
            'countdown' => (int) ($b['countdown'] ?? 0),
            'openedAt' => $b['openedAt'] ?? null,
            'endsAt' => $b['endsAt'] ?? null,
            'closesAt' => $b['closesAt'] ?? null,
            'v' => (int) ($b['v'] ?? 0),
        ];
        if ($host) {
            $out['help'] = array_values((array) ($b['help'] ?? []));
        }

        return $out;
    }

    /**
     * A host's set-up from the page: the rooms' names, who goes where and the choices, checked.
     *
     * @param  array<string, mixed>  $in
     * @param  array<string, mixed>|null  $was
     * @return array<string, mixed>
     */
    public static function draft(array $in, ?array $was): array
    {
        // a name left empty comes as null (ConvertEmptyStringsToNull): it is "Room N"
        $names = array_slice(array_values(array_filter((array) ($in['rooms'] ?? []), fn ($n) => $n === null || is_string($n) || is_numeric($n))), 0, self::MAX_ROOMS);
        if ($names === []) {
            $names = ['', ''];
        }
        $rooms = [];
        foreach ($names as $i => $name) {
            $clean = MeetRooms::clean((string) $name, 40);
            $rooms[] = ['id' => 'r'.($i + 1), 'name' => $clean !== '' ? $clean : 'Room '.($i + 1)];
        }
        $minutes = (int) ($in['minutes'] ?? 0);
        $countdown = (int) ($in['countdown'] ?? 60);
        $b = [
            'state' => 'draft',
            'rooms' => $rooms,
            'assign' => self::cleanAssign((array) ($in['assign'] ?? []), $rooms),
            'choose' => filter_var($in['choose'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'back' => filter_var($in['back'] ?? true, FILTER_VALIDATE_BOOLEAN),
            'minutes' => in_array($minutes, self::MINUTES, true) ? $minutes : 0,
            'countdown' => in_array($countdown, self::COUNTDOWNS, true) ? $countdown : 60,
            'help' => [],
        ];

        return self::bump($b, $was);
    }

    /**
     * Opens the rooms of a draft: everyone given a room goes to it now.
     *
     * @param  array<string, mixed>  $b
     * @return array<string, mixed>
     */
    public static function open(array $b, int $nowMs): array
    {
        $b['state'] = 'open';
        $b['openedAt'] = $nowMs;
        $b['endsAt'] = (int) ($b['minutes'] ?? 0) > 0 ? $nowMs + 60000 * (int) $b['minutes'] : null;
        $b['closesAt'] = null;
        $b['help'] = [];

        return self::bump($b, $b);
    }

    /**
     * Closes the rooms: with a countdown people get its seconds to finish; closing ones close at once.
     *
     * @param  array<string, mixed>  $b
     * @return array<string, mixed>
     */
    public static function close(array $b, int $nowMs): array
    {
        if (($b['state'] ?? '') === 'open' && (int) ($b['countdown'] ?? 0) > 0) {
            $b['state'] = 'closing';
            $b['closesAt'] = $nowMs + 1000 * (int) $b['countdown'];

            return self::bump($b, $b);
        }

        return self::closed($b);
    }

    /**
     * Puts someone in a room ('' : the main room).
     *
     * @param  array<string, mixed>  $b
     * @return array<string, mixed>
     */
    public static function move(array $b, string $peerId, string $roomId): array
    {
        $assign = (array) ($b['assign'] ?? []);
        if ($roomId === '' || ! self::hasRoom($b, $roomId)) {
            unset($assign[$peerId]);
        } else {
            $assign[$peerId] = $roomId;
        }
        $b['assign'] = $assign;
        // a host who comes to a room answers its asks for help
        $b['help'] = array_values(array_filter((array) ($b['help'] ?? []), fn ($h) => ($h['peerId'] ?? '') !== $peerId));

        return self::bump($b, $b);
    }

    /**
     * Someone in a room asks a host to come (once; asking again moves it up).
     *
     * @param  array<string, mixed>  $b
     * @return array<string, mixed>
     */
    public static function askHelp(array $b, MeetParticipant $p, int $nowMs): array
    {
        $help = array_values(array_filter((array) ($b['help'] ?? []), fn ($h) => ($h['peerId'] ?? '') !== $p->peerId));
        $help[] = ['peerId' => (string) $p->peerId, 'name' => (string) $p->name, 'room' => self::groupOf($b, (string) $p->peerId), 'at' => $nowMs];
        $b['help'] = array_slice($help, -20);

        return self::bump($b, $b);
    }

    /**
     * A host answered (or waved off) an ask for help.
     *
     * @param  array<string, mixed>  $b
     * @return array<string, mixed>
     */
    public static function helped(array $b, string $peerId): array
    {
        $b['help'] = array_values(array_filter((array) ($b['help'] ?? []), fn ($h) => ($h['peerId'] ?? '') !== $peerId));

        return self::bump($b, $b);
    }

    /** @param  array<string, mixed>  $b */
    public static function hasRoom(array $b, string $id): bool
    {
        foreach ((array) ($b['rooms'] ?? []) as $r) {
            if (($r['id'] ?? null) === $id) {
                return true;
            }
        }

        return false;
    }

    /** @param  array<string, mixed>|null  $b */
    public static function save(MeetRoom $room, ?array $b): void
    {
        $room->forceFill(['breakout' => $b === null ? null : json_encode($b, JSON_UNESCAPED_UNICODE)])->save();
    }

    /**
     * Closed rooms become a draft again: the same rooms and people, to open once more.
     *
     * @param  array<string, mixed>  $b
     * @return array<string, mixed>
     */
    private static function closed(array $b): array
    {
        $b['state'] = 'draft';
        $b['openedAt'] = null;
        $b['endsAt'] = null;
        $b['closesAt'] = null;
        $b['help'] = [];

        return self::bump($b, $b);
    }

    /**
     * Only real rooms, people by their peer id.
     *
     * @param  array<mixed>  $assign
     * @param  list<array{id: string, name: string}>  $rooms
     * @return array<string, string>
     */
    private static function cleanAssign(array $assign, array $rooms): array
    {
        $ids = array_column($rooms, 'id');
        $out = [];
        foreach ($assign as $peerId => $roomId) {
            if (is_string($peerId) && strlen($peerId) <= 36 && is_string($roomId) && in_array($roomId, $ids, true)) {
                $out[$peerId] = $roomId;
            }
        }

        return $out;
    }

    /**
     * Every change counts up v, so the pages know what is newer.
     *
     * @param  array<string, mixed>  $b
     * @param  array<string, mixed>|null  $was
     * @return array<string, mixed>
     */
    private static function bump(array $b, ?array $was): array
    {
        $b['v'] = (int) ($was['v'] ?? 0) + 1;

        return $b;
    }
}
