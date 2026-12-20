<?php

namespace App\Services\Meet;

use App\Models\MeetMessage;
use App\Models\MeetParticipant;
use App\Models\MeetRegistration;
use App\Models\MeetRoom;
use App\Models\User;
use App\Support\Credits;
use Illuminate\Support\Facades\Crypt;
use Throwable;

/**
 * The rules a room lives by (port of DS AXIS's MeetRooms), shared by the
 * meeting API, the meetings page and meet:prune: who counts as present, how
 * many people may be in, which engine the room runs on, who may talk in a
 * webinar, when the stage clock starts again, the owner's host ticket,
 * settings cleaning, ending a meeting and its system lines in the chat
 * ("Ana joined").
 *
 * The host is the room's owner, signed in: their room page carries a ticket
 * (the live API has no session). Co-hosts are chosen by the host in the room.
 *
 * Size and engine (balanceEngine, called on every join and poll):
 *   - up to 10 people (plans.credits.freePeople; Free: the plan's 3) a room
 *     runs peer-to-peer and costs nothing;
 *   - a webinar holds more (up to its settings.maxPeople, 11–200) when it may
 *     use credits (canGrow: settings.useCredits, the owner on a paid plan
 *     with credits left): the 10 people of its stage (WebinarStage) are
 *     connected peer-to-peer, and everyone else watches the broadcast
 *     (WebinarCast; engineFor() tells their page so).
 *   - a meeting stays at 10 while LiveKit is switched off (it is, since Dec
 *     2026: config('meetly.livekit.enabled')). With it on, a meeting grows on
 *     credits to 100: the 11th person in moves it to LiveKit; with 10 or
 *     fewer for 120 seconds in a row it moves back. Every browser follows on
 *     its next poll, in place.
 */
final class MeetRooms
{
    /** Nobody seen in this many seconds: the next person in starts a new stage clock. */
    public const EPOCH_AFTER = 60;

    /** How long the owner's room-page ticket makes them the host (hours). */
    public const TICKET_HOURS = 12;

    /** Seconds in a row with 10 or fewer people before a room on LiveKit goes back to peer-to-peer. */
    public const DOWN_AFTER = 120;

    /** Settings only the meetings page sets (never the in-room settings switch). */
    public const OWNER_SETTINGS = ['maxPeople', 'useCredits'];

    /** @var array<int, User|null> owners read during this request */
    private static array $owners = [];

    public static function nowMs(): int
    {
        return (int) now()->getTimestampMs();
    }

    // ------------------------------------------------------------------
    // Tickets: the owner's room page carries one; it makes them the host.
    // ------------------------------------------------------------------

    public static function ticket(MeetRoom $room, int $userId): string
    {
        return Crypt::encryptString(json_encode([
            'r' => (int) $room->id,
            'u' => $userId,
            'exp' => now()->getTimestamp() + 3600 * self::TICKET_HOURS,
        ]));
    }

    /** The owner a ticket stands for, or null (no ticket, another room's, someone else's, expired, unreadable). */
    public static function ticketUser(mixed $ticket, MeetRoom $room): ?User
    {
        if (! is_string($ticket) || $ticket === '' || strlen($ticket) > 2000) {
            return null;
        }
        try {
            $t = json_decode(Crypt::decryptString($ticket), true);
        } catch (Throwable $e) {
            return null;
        }
        if (! is_array($t) || (int) ($t['r'] ?? 0) !== (int) $room->id || (int) ($t['exp'] ?? 0) < now()->getTimestamp()) {
            return null;
        }
        if ((int) ($t['u'] ?? 0) !== (int) $room->usersId) {
            return null;
        }

        return self::owner($room);
    }

    /** The room's owner (whose plan the room runs on). */
    public static function owner(MeetRoom $room): ?User
    {
        $id = (int) $room->usersId;
        if (! array_key_exists($id, self::$owners)) {
            self::$owners[$id] = User::find($id);
        }

        return self::$owners[$id];
    }

    /** Forgets the owners read so far (tests, long-running commands). */
    public static function flush(): void
    {
        self::$owners = [];
    }

    // ------------------------------------------------------------------
    // Text and settings
    // ------------------------------------------------------------------

    /** Plain text: no tags, no control characters, single spaces, at most $max characters. */
    public static function clean(mixed $value, int $max, bool $multiline = false): string
    {
        if (! is_scalar($value)) {
            return '';
        }
        $s = strip_tags((string) $value);
        $s = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $s) ?? '';
        $s = $multiline ? preg_replace("/[ \t]+/u", ' ', str_replace("\r", '', $s)) : preg_replace('/\s+/u', ' ', $s);

        return trim(mb_substr(trim((string) $s), 0, $max));
    }

    /**
     * $input merged over $current: only the keys of MeetRoom::DEFAULT_SETTINGS,
     * each cast to its default's type (captionLang a language tag). maxPeople
     * and useCredits are never taken from $input: the meetings page sets them
     * after its own checks (the estimate gate), see MeetingsController.
     */
    public static function cleanSettings(mixed $input, array $current = []): array
    {
        $out = array_merge(MeetRoom::DEFAULT_SETTINGS, array_intersect_key($current, MeetRoom::DEFAULT_SETTINGS));
        if (! is_array($input)) {
            return $out;
        }
        foreach (MeetRoom::DEFAULT_SETTINGS as $key => $default) {
            if (! array_key_exists($key, $input) || in_array($key, self::OWNER_SETTINGS, true)) {
                continue;
            }
            $v = $input[$key];
            if (is_bool($default)) {
                $b = filter_var($v, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
                if ($b !== null) {
                    $out[$key] = $b;
                }
            } elseif ($key === 'captionLang') {
                if (is_string($v) && preg_match('/^[a-z]{2,3}(-[A-Za-z0-9]{2,4})?$/', $v)) {
                    $out[$key] = $v;
                }
            } elseif (is_int($default)) {
                if (is_numeric($v)) {
                    $out[$key] = (int) $v;
                }
            } elseif (is_string($default)) {
                $out[$key] = self::clean($v, 40);
            }
        }

        return $out;
    }

    /** A meeting code as typed or pasted (abc-defg-hjk, ABCDEFGHJK, a /m/... link) → the stored code, or null. */
    public static function normalizeCode(mixed $input): ?string
    {
        if (! is_string($input)) {
            return null;
        }
        $s = trim($input);
        if (preg_match('#/m/([A-Za-z0-9\-]+)#', $s, $m)) {
            $s = $m[1];
        }
        $s = strtolower(preg_replace('/[^A-Za-z0-9]/', '', $s) ?? '');

        return preg_match('/^[a-z0-9]{6,16}$/', $s) ? $s : null;
    }

    // ------------------------------------------------------------------
    // Presence, size and engine
    // ------------------------------------------------------------------

    /** People a room holds peer-to-peer, for free (more need credits and LiveKit). */
    public static function freePeople(): int
    {
        return max(1, (int) Credits::pricing()['freePeople']);
    }

    /** May a room of this kind hold more than the free size at all: a webinar, or a meeting while LiveKit is on. */
    public static function growsWithCredits(bool $webinar): bool
    {
        return $webinar || app(LiveKit::class)->configured();
    }

    /**
     * Is this room set to grow on credits: settings.useCredits, in a room that can. (A meeting saved while
     * LiveKit was on keeps its setting but holds the free size now.)
     */
    public static function usesCredits(MeetRoom $room): bool
    {
        return (bool) $room->settingsArray()['useCredits'] && self::growsWithCredits($room->isWebinar());
    }

    /**
     * May this room grow past the free size right now: it uses credits
     * (usesCredits) and its owner may use them (paid plan, credits left,
     * credits on sale).
     */
    public static function canGrow(MeetRoom $room): bool
    {
        if (! self::usesCredits($room)) {
            return false;
        }
        $owner = self::owner($room);
        if (! $owner || $owner->isSuspended()) {
            return false;
        }

        return MeetSessions::credits($room)['can'];
    }

    /**
     * The most people the room may hold: the owner's plan, at most 10
     * (Free: 3); a room that may grow, its host's maxPeople (11–100, a
     * webinar up to 200).
     */
    public static function maxPeople(MeetRoom $room): int
    {
        $owner = self::owner($room);
        if (! $owner) {
            return 2;
        }
        $free = self::freePeople();
        $planCap = max(1, min((int) $owner->currentPlan()['maxParticipants'], $free));
        if (! self::canGrow($room)) {
            return $planCap;
        }
        $wanted = (int) $room->settingsArray()['maxPeople'];

        return max($planCap, min(self::largest($room->isWebinar()), max($free + 1, $wanted)));
    }

    /** The most people any room of that kind may hold with credits. */
    public static function largest(bool $webinar): int
    {
        return (int) Credits::pricing()[$webinar ? 'maxWebinarPeople' : 'maxPeople'];
    }

    /**
     * May $p use a microphone, camera and screen share: everyone in a meeting
     * or talk; in a webinar hosts, co-hosts and people on the stage.
     */
    public static function canPublish(MeetRoom $room, MeetParticipant $p): bool
    {
        return ! $room->isWebinar() || $p->isHost() || $p->stage === 'on';
    }

    /** How $p is connected: the room's engine, or "watch" for a webinar's audience (their page plays the broadcast). */
    public static function engineFor(MeetRoom $room, MeetParticipant $p): string
    {
        return self::canPublish($room, $p) ? (string) $room->engine : 'watch';
    }

    /** Is $p's coming and going worth a line in the chat: not for a webinar's audience of hundreds. */
    public static function announces(MeetRoom $room, MeetParticipant $p): bool
    {
        return self::canPublish($room, $p);
    }

    /**
     * Picks the room's engine for $present people in it now (see the class
     * comment) and switches when the rules say so. Returns the engine.
     */
    public static function balanceEngine(MeetRoom $room, int $present): string
    {
        $free = self::freePeople();
        if ($room->isWebinar()) {
            if ($room->isLarge()) {
                self::switchEngine($room, 'p2p'); // started before webinars were broadcast
            }
            if ($present > $free && ($session = MeetSessions::current($room)) && $session->engine !== 'watch' && self::canGrow($room)) {
                MeetSessions::grew($room, $session, 'watch');
            }

            return (string) $room->engine;
        }
        if ($room->engine !== 'livekit') {
            if ($present > $free && self::canGrow($room)) {
                self::switchEngine($room, 'livekit');
            }

            return (string) $room->engine;
        }
        if (! app(LiveKit::class)->configured()) {
            self::switchEngine($room, 'p2p');

            return (string) $room->engine;
        }
        $now = now();
        if ($present > $free) {
            if ($room->smallSince) {
                MeetRoom::whereKey($room->id)->update(['smallSince' => null]);
                self::remember($room, ['smallSince' => null]);
            }

            return 'livekit';
        }
        if (! $room->smallSince) {
            MeetRoom::whereKey($room->id)->whereNull('smallSince')->update(['smallSince' => $now]);
            self::remember($room, ['smallSince' => $now]);

            return 'livekit';
        }
        if ($room->smallSince->lte($now->copy()->subSeconds(self::DOWN_AFTER))) {
            self::switchEngine($room, 'p2p');
        }

        return (string) $room->engine;
    }

    /**
     * Moves the room to $to (once, even when several polls race): everyone in
     * or waiting is marked on the new engine, a run that grows may last as
     * long as a credit room, and going back to peer-to-peer disconnects
     * whoever is still on LiveKit. Every browser follows on its next poll.
     */
    public static function switchEngine(MeetRoom $room, string $to): bool
    {
        if ($to === 'p2p') {
            self::keepOldBigRoom($room);
        }
        $now = now();
        $won = MeetRoom::whereKey($room->id)->where('engine', '!=', $to)
            ->update(['engine' => $to, 'engineAt' => $now, 'smallSince' => null, 'updated_at' => $now]) > 0;
        $wasLarge = $room->isLarge();
        self::remember($room, ['engine' => $to, 'engineAt' => $now, 'smallSince' => null]);
        if (! $won) {
            return false;
        }
        MeetParticipant::inRoom((int) $room->id)->whereIn('status', ['in', 'waiting'])->update(['engine' => $to]);
        if ($room->isWebinar()) {
            MeetParticipant::inRoom((int) $room->id)->whereIn('status', ['in', 'waiting'])
                ->where('role', 'guest')->where('stage', '!=', 'on')->update(['engine' => 'watch']);
        }
        $session = MeetSessions::current($room);
        if ($to === 'livekit' && $session) {
            MeetSessions::grew($room, $session);
        }
        if ($to === 'p2p' && $wasLarge) {
            LiveKitRooms::end($room);
        }

        return true;
    }

    /**
     * A room saved before useCredits existed counts as using credits while
     * its engine says "livekit" (MeetRoom::settingsArray): before that
     * engine changes, the setting is written down so the room keeps growing.
     */
    private static function keepOldBigRoom(MeetRoom $room): void
    {
        if (! array_key_exists('useCredits', (array) $room->settings)) {
            $room->forceFill(['settings' => $room->settingsArray()])->save();
        }
    }

    /** Sets fields on the in-memory room as saved (a later save() does not write them again). */
    private static function remember(MeetRoom $room, array $fields): void
    {
        $room->forceFill($fields)->syncOriginalAttributes(array_keys($fields));
    }

    public static function presentCount(int $roomId, ?int $exceptId = null): int
    {
        return MeetParticipant::inRoom($roomId)->present()
            ->when($exceptId, fn ($q) => $q->where('id', '!=', $exceptId))
            ->count();
    }

    /**
     * No seat left for someone new. The host's own seat is kept for them while
     * they are away: the plan's "3 people" means the host and two guests.
     */
    public static function isFull(MeetRoom $room, ?int $exceptId = null): bool
    {
        $max = self::maxPeople($room);
        $present = self::presentCount((int) $room->id, $exceptId);
        $hostIn = MeetParticipant::inRoom((int) $room->id)->present()->where('role', 'host')
            ->when($exceptId, fn ($q) => $q->where('id', '!=', $exceptId))->exists();

        return $present >= ($hostIn ? $max : max(1, $max - 1));
    }

    /**
     * $p is now in the room (just joined, let in from the lobby, or back after
     * a reload). Nobody else seen in the last minute: the stage clock starts
     * again and the room is live; a room that was idle or ended also starts
     * unlocked. The live run (meet_sessions) is opened (peer-to-peer), or
     * carried on, and the engine is balanced for the people now in.
     */
    public static function enter(MeetRoom $room, MeetParticipant $p, bool $wasIn = false): void
    {
        $now = now();
        $othersSeen = MeetParticipant::inRoom($room->id)
            ->where('id', '!=', $p->id)
            ->where('status', 'in')
            ->where('lastSeenAt', '>=', $now->copy()->subSeconds(self::EPOCH_AFTER))
            ->exists();

        if ($room->engine !== 'p2p' && ! MeetSessions::resumable($room)) {
            self::keepOldBigRoom($room);
            // every live run starts peer-to-peer
            MeetRoom::whereKey($room->id)->update(['engine' => 'p2p', 'engineAt' => null, 'smallSince' => null]);
            self::remember($room, ['engine' => 'p2p', 'engineAt' => null, 'smallSince' => null]);
        }
        $session = MeetSessions::ensure($room);

        $fields = ['lastActiveAt' => $now, 'sessionId' => $session->id];
        if (! $othersSeen) {
            $fields['epochMs'] = self::nowMs();
        }
        if ($room->status !== 'live') {
            $fields['status'] = 'live';
            $fields['lockedAt'] = null;
        }
        $room->forceFill($fields)->save();

        $p->forceFill([
            'status' => 'in', 'joinedAt' => $now, 'lastSeenAt' => $now, 'leftAt' => null,
            'sessionId' => $session->id, 'engine' => self::engineFor($room, $p),
        ])->save();
        $present = self::presentCount((int) $room->id);
        MeetSessions::countPeak($session, $present);
        self::balanceEngine($room, $present);
        if (! $wasIn) {
            if (self::announces($room, $p)) {
                self::system($room->id, $p->name.' joined');
            }
            if ($p->registrationId) {
                MeetRegistration::whereKey($p->registrationId)->whereNull('joinedAt')->update(['joinedAt' => $now]);
            }
            MeetWebhooks::joined($room, $p);
        }
    }

    /**
     * The meeting ends for everyone in it or waiting (a host pressed "End for
     * everyone", or the plan's time / the owner's credits ran out). The next
     * join starts a new session.
     *
     * @param  string  $reason  host | time | credits
     */
    public static function end(MeetRoom $room, string $reason = 'host'): int
    {
        $wasLarge = $room->isLarge();
        $n = MeetParticipant::inRoom($room->id)->whereIn('status', ['in', 'waiting'])
            ->update(['status' => 'left', 'leftAt' => now(), 'updated_at' => now()]);
        $room->forceFill(['status' => 'ended', 'lockedAt' => null, 'lastActiveAt' => now()])->save();
        if ($session = MeetSessions::current($room)) {
            MeetSessions::close($session, $reason);
        }
        self::system($room->id, $reason === 'host' ? 'The meeting ended' : 'The meeting ended: '.MeetSessions::endMessage($room, $reason));
        if ($wasLarge) {
            LiveKitRooms::end($room);
        }

        return $n;
    }

    /** Someone left (or timed out): when nobody is left, the session closes. */
    public static function left(MeetRoom $room): void
    {
        if (self::presentCount((int) $room->id) > 0) {
            return;
        }
        if ($session = MeetSessions::current($room)) {
            MeetSessions::close($session, 'empty');
        }
        if ($room->status === 'live') {
            $room->forceFill(['status' => 'idle'])->save();
        }
    }

    /** A short line in the chat from nobody ("Ana joined"). */
    public static function system(int $roomId, string $text): MeetMessage
    {
        return MeetMessage::create([
            'roomId' => $roomId,
            'name' => '',
            'body' => mb_substr($text, 0, 300),
            'kind' => 'system',
            'delete_status' => 'active',
        ]);
    }

    /**
     * What every browser in the room is told about it: the engine to be on
     * (each browser moves over in place when it changes; $for: the one whose
     * page it is, since a webinar's audience is on "watch"), the mode and the
     * settings with the real cap (maxPeople), and the whiteboard (on the stage or not, and its newest
     * op: a page behind it asks the poll for the ops it misses).
     *
     * @return array{title: string, mode: string, settings: array<string, mixed>, locked: bool, status: string, engine: string, board: array{on: bool, last: int}}
     */
    public static function state(MeetRoom $room, ?MeetParticipant $for = null): array
    {
        return [
            'title' => $room->title,
            'mode' => (string) ($room->mode ?: 'meeting'),
            'settings' => array_merge($room->settingsArray(), ['maxPeople' => self::maxPeople($room)]),
            'locked' => $room->lockedAt !== null,
            'status' => $room->status,
            'engine' => $for ? self::engineFor($room, $for) : (string) $room->engine,
            'board' => ['on' => (bool) $room->boardOn, 'last' => (int) $room->boardOpId],
        ];
    }
}
