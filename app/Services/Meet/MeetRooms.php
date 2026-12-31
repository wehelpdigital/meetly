<?php

namespace App\Services\Meet;

use App\Models\MeetMessage;
use App\Models\MeetParticipant;
use App\Models\MeetRegistration;
use App\Models\MeetRoom;
use App\Models\User;
use App\Services\Crm\Crm;
use App\Services\Crm\CrmTracker;
use App\Services\Usage\WebinarMinutes;
use App\Support\Plans;
use App\Support\WebinarTime;
use Illuminate\Support\Facades\Crypt;
use Throwable;

/**
 * The rules a room lives by (port of DS AXIS's MeetRooms), shared by the
 * meeting API, the meetings page and meet:prune: who counts as present, how
 * many people may be in, who may talk in a webinar, when the stage clock
 * starts again, the owner's host ticket, settings cleaning, ending a meeting
 * and its system lines in the chat ("Ana joined").
 *
 * The host is the room's owner, signed in: their room page carries a ticket
 * (the live API has no session). Co-hosts are chosen by the host in the room.
 *
 * Size:
 *   - everyone in a meeting is connected to everyone else (peer-to-peer), so a
 *     meeting holds what its owner's plan says: 2 on Free, 10 on Starter;
 *   - a webinar holds up to its settings.maxPeople (200 at most) while its owner
 *     has webinar time (canGrow): the 10 people of its stage (WebinarStage) are
 *     connected peer-to-peer, and everyone else watches the broadcast
 *     (WebinarCast; engineFor() tells their page so). Without webinar time it
 *     holds what the plan says.
 *
 * The "Made with Meetly" mark (carriesMark) is on the stage of a Free plan's
 * rooms, but not on a webinar on bought webinar time (onWebinarTime).
 */
final class MeetRooms
{
    /** Nobody seen in this many seconds: the next person in starts a new stage clock. */
    public const EPOCH_AFTER = 60;

    /** How long the owner's room-page ticket makes them the host (hours). */
    public const TICKET_HOURS = 12;

    /** Settings only the webinars page sets (never the in-room settings switch). */
    public const OWNER_SETTINGS = ['maxPeople'];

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

    /** Has the room an owner whose account is not on hold? */
    public static function ownerActive(MeetRoom $room): bool
    {
        $owner = self::owner($room);

        return $owner !== null && ! $owner->isSuspended();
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
     * is never taken from $input: the webinars page sets it after its own check.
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
    // Presence and size
    // ------------------------------------------------------------------

    /** The people the owner's plan holds in one room: 2 on Free, 10 on Starter. */
    public static function planSize(MeetRoom $room): int
    {
        $owner = self::owner($room);

        return max(1, min((int) ($owner ? $owner->currentPlan() : Plans::get('free'))['maxParticipants'], Plans::largestMeeting()));
    }

    /** Is this a webinar for more people than the owner's plan holds (so it needs webinar time)? */
    public static function wantsAudience(MeetRoom $room): bool
    {
        return $room->isWebinar() && (int) $room->settingsArray()['maxPeople'] > self::planSize($room);
    }

    /** May this webinar hold more people than the plan right now: its owner has webinar time left. */
    public static function canGrow(MeetRoom $room): bool
    {
        return self::ownerActive($room) && self::wantsAudience($room) && WebinarMinutes::leftCached(self::owner($room)) > 0;
    }

    /**
     * Is this a webinar on bought webinar time: for more people than the plan holds, with time
     * left, or in the minutes it is given to finish after the time ran out.
     */
    public static function onWebinarTime(MeetRoom $room): bool
    {
        if (self::canGrow($room)) {
            return true;
        }

        return self::ownerActive($room) && self::wantsAudience($room) && MeetSessions::current($room)?->graceAt !== null;
    }

    /**
     * Does the stage show the "Made with Meetly" mark: when the owner's plan puts it on (Free),
     * except in a webinar on webinar time.
     */
    public static function carriesMark(MeetRoom $room): bool
    {
        $owner = self::owner($room);

        return (bool) ($owner ? $owner->currentPlan() : Plans::get('free'))['watermark'] && ! self::onWebinarTime($room);
    }

    /** The most people the room may hold now: what the plan holds, or the webinar's own number. */
    public static function maxPeople(MeetRoom $room): int
    {
        return self::canGrow($room)
            ? min(WebinarTime::pricing()['maxPeople'], (int) $room->settingsArray()['maxPeople'])
            : self::planSize($room);
    }

    /**
     * May $p use a microphone, camera and screen share: everyone in a meeting
     * or talk; in a webinar hosts, co-hosts and people on the stage.
     */
    public static function canPublish(MeetRoom $room, MeetParticipant $p): bool
    {
        return ! $room->isWebinar() || $p->isHost() || $p->stage === 'on';
    }

    /** How $p is connected: "p2p" to everyone else, or "watch" for a webinar's audience (their page plays the broadcast). */
    public static function engineFor(MeetRoom $room, MeetParticipant $p): string
    {
        return self::canPublish($room, $p) ? 'p2p' : 'watch';
    }

    /** Is $p's coming and going worth a line in the chat: not for a webinar's audience of hundreds. */
    public static function announces(MeetRoom $room, MeetParticipant $p): bool
    {
        return self::canPublish($room, $p);
    }

    public static function presentCount(int $roomId, ?int $exceptId = null): int
    {
        return MeetParticipant::inRoom($roomId)->present()
            ->when($exceptId, fn ($q) => $q->where('id', '!=', $exceptId))
            ->count();
    }

    /**
     * No seat left for someone new. The host's own seat is kept for them while
     * they are away: the plan's "2 people" means the host and one guest.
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
     * unlocked. The live run (meet_sessions) is opened, or carried on.
     */
    public static function enter(MeetRoom $room, MeetParticipant $p, bool $wasIn = false): void
    {
        $now = now();
        $othersSeen = MeetParticipant::inRoom($room->id)
            ->where('id', '!=', $p->id)
            ->where('status', 'in')
            ->where('lastSeenAt', '>=', $now->copy()->subSeconds(self::EPOCH_AFTER))
            ->exists();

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
        MeetSessions::countPeak($session, self::presentCount((int) $room->id));
        if (! $wasIn) {
            if (self::announces($room, $p)) {
                self::system($room->id, $p->name.' joined');
            }
            if ($p->registrationId) {
                MeetRegistration::whereKey($p->registrationId)->whereNull('joinedAt')->update(['joinedAt' => $now]);
            }
            MeetWebhooks::joined($room, $p);
            Crm::later(fn () => CrmTracker::entered($room, $p));
        }
        if (RecordedWebinars::isRecorded($room)) {
            RecordedWebinars::entered($room, $session);
        }
    }

    /**
     * The meeting ends for everyone in it or waiting (a host pressed "End for
     * everyone", or its time / the owner's webinar time ran out). The next
     * join starts a new session.
     *
     * @param  string  $reason  host | time | webinarTime | finished (a pre-recorded webinar's video ended)
     */
    public static function end(MeetRoom $room, string $reason = 'host'): int
    {
        $n = MeetParticipant::inRoom($room->id)->whereIn('status', ['in', 'waiting'])
            ->update(['status' => 'left', 'leftAt' => now(), 'updated_at' => now()]);
        $room->forceFill(['status' => 'ended', 'lockedAt' => null, 'breakout' => null, 'notesAt' => null, 'lastActiveAt' => now()])->save();
        if ($session = MeetSessions::current($room)) {
            MeetSessions::close($session, $reason);
        }
        Crm::later(fn () => CrmTracker::settle($room));
        self::system($room->id, match ($reason) {
            'host' => 'The meeting ended',
            'finished' => 'The video came to its end',
            default => 'The meeting ended: '.MeetSessions::endMessage($room, $reason),
        });

        return $n;
    }

    /** Someone left (or timed out): when nobody is left, the session closes. */
    public static function left(MeetRoom $room): void
    {
        Crm::later(fn () => CrmTracker::settle($room));
        if (self::presentCount((int) $room->id) > 0) {
            if (RecordedWebinars::isRecorded($room) && ($session = MeetSessions::current($room))) {
                RecordedWebinars::left($room, $session);
            }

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
     * What every browser in the room is told about it: how it is connected
     * ($for: the one whose page it is, since a webinar's audience is on
     * "watch"; it moves over in place when it comes to the stage), the mode,
     * the settings with the real cap (maxPeople), and the whiteboard (on the
     * stage or not, and its newest op: a page behind it asks the poll for the
     * ops it misses).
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
            'engine' => $for ? self::engineFor($room, $for) : 'p2p',
            'board' => ['on' => (bool) $room->boardOn, 'last' => (int) $room->boardOpId],
            // breakout rooms: open ones for everyone, a draft for hosts (MeetBreakouts)
            'breakout' => $room->isWebinar() ? null : MeetBreakouts::forClient($room, $for),
            // AI notes: on (each page writes down its own person) and the language spoken (MeetNotes)
            'notes' => MeetNotes::forClient($room),
        ];
    }
}
