<?php

namespace App\Console\Commands;

use App\Models\MeetParticipant;
use App\Models\MeetRecording;
use App\Models\MeetRoom;
use App\Models\MeetSession;
use App\Models\MeetSignal;
use App\Services\Crm\CrmTracker;
use App\Services\Media\MediaUploads;
use App\Services\Meet\MeetRooms;
use App\Services\Meet\MeetSessions;
use App\Services\Meet\WebinarCast;
use App\Services\Streaming\LiveStreams;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * The meetings' housekeeping, every minute (routes/console.php):
 *   - WebRTC signals older than 10 minutes are pruned (they are only needed
 *     while two browsers connect);
 *   - people in a room or its lobby who stopped polling 2 minutes ago are
 *     marked gone ("Ana left"); when that empties a room its session closes;
 *   - live rooms with nobody seen for 10 minutes go idle, their open session
 *     closes at the last time anyone was seen (so a closed tab never bills
 *     minutes), and a recording still marked "recording" there is marked
 *     unfinished (local): no browser can still be recording it, but what was
 *     recorded is usually still on the host's computer;
 *   - a recording stuck in recording / saving / uploading for 3 hours (its
 *     tab closed or crashed half-way) is marked unfinished (local) too, with a
 *     note: it never shows as "saving" forever;
 *   - sessions past their plan's end (nobody polled to end them) are closed;
 *   - a whiteboard left on the stage of a room that is no longer live comes
 *     off it (its drawing stays for next time);
 *   - chunked uploads nobody finished are aborted (MediaUploads::abortExpired);
 *   - live videos Meetly Streamer stopped reporting on are ended on their
 *     platforms (LiveStreams::endAbandoned);
 *   - the video pieces of finished webinars are deleted from the storage
 *     (WebinarCast::sweep, which opening a webinar does as well);
 *   - contacts' visits whose person is gone are closed (CrmTracker::settleAll).
 */
#[Signature('meet:prune')]
#[Description('Meetings: prune old signals, mark people who left, close stale sessions, idle empty rooms, mark stuck recordings unfinished, abort expired uploads, end abandoned live videos, delete finished webinars\' video pieces')]
class MeetPrune extends Command
{
    /** Signals live this long (minutes). */
    public const SIGNAL_MINUTES = 10;

    /** Someone who has not polled for this long has left (minutes). */
    public const GONE_MINUTES = 2;

    /** A live room nobody was seen in for this long goes idle (minutes). */
    public const IDLE_MINUTES = 10;

    /** A recording left recording, saving or uploading this long is marked unfinished (hours). */
    public const STALE_RECORDING_HOURS = 3;

    /** What a recording marked unfinished here says (the host can still save or download it from the room). */
    public const NOT_UPLOADED = 'It was not finished saving. What was recorded may still be on the computer that recorded it: open the meeting room there (Studio › Record) to save it to a folder or download it.';

    public const CLOSED_WHILE_RECORDING = 'The meeting page closed while recording. What was recorded may still be on the host’s computer: open the meeting room there (Studio › Record) to save it to a folder or download it.';

    public function handle(LiveStreams $streams): int
    {
        try {
            $this->housekeeping();
        } catch (\Throwable $e) {
            report($e);
            $this->error('Housekeeping failed: '.$e->getMessage());
        }

        try {
            $closed = CrmTracker::settleAll();
            if ($closed) {
                $this->info('Closed '.$closed.' contact visit(s).');
            }
        } catch (\Throwable $e) {
            report($e);
            $this->error('Contact visits failed: '.$e->getMessage());
        }

        try {
            $aborted = (int) MediaUploads::abortExpired();
            if ($aborted) {
                $this->info('Aborted '.$aborted.' expired upload(s).');
            }
        } catch (\Throwable $e) {
            report($e);
            $this->error('Expired uploads failed: '.$e->getMessage());
        }

        try {
            $ended = $streams->endAbandoned();
            if ($ended) {
                $this->info('Ended '.$ended.' live video(s) nobody reports on.');
            }
        } catch (\Throwable $e) {
            report($e);
            $this->error('Live videos failed: '.$e->getMessage());
        }

        try {
            $swept = WebinarCast::sweep();
            if ($swept) {
                $this->info('Deleted the video pieces of '.$swept.' finished webinar(s).');
            }
        } catch (\Throwable $e) {
            report($e);
            $this->error('Webinar pieces failed: '.$e->getMessage());
        }

        return self::SUCCESS;
    }

    private function housekeeping(): void
    {
        $now = now();

        $signals = MeetSignal::where(fn ($q) => $q->where('createdAt', '<', $now->copy()->subMinutes(self::SIGNAL_MINUTES))->orWhereNull('createdAt'))->delete();

        $stale = MeetParticipant::whereIn('status', ['in', 'waiting'])
            ->where(fn ($q) => $q->where('lastSeenAt', '<', $now->copy()->subMinutes(self::GONE_MINUTES))->orWhereNull('lastSeenAt'))
            ->get(['id', 'roomId', 'name', 'role', 'stage', 'status']);
        $touched = [];
        $rooms = [];
        foreach ($stale as $p) {
            $wasIn = $p->status === 'in';
            $p->forceFill(['status' => 'left', 'leftAt' => $now])->save();
            if ($wasIn) {
                $touched[(int) $p->roomId] = true;
                $room = $rooms[(int) $p->roomId] ??= MeetRoom::find($p->roomId);
                if ($room && MeetRooms::announces($room, $p)) {
                    MeetRooms::system((int) $p->roomId, $p->name.' left');
                }
            }
        }
        foreach (array_keys($touched) as $roomId) {
            if ($rooms[$roomId]) {
                MeetRooms::left($rooms[$roomId]);
            }
        }

        [$idled, $failed] = $this->idleRooms($now);
        $failed += $this->staleRecordings($now);
        $expired = $this->closeExpired($now);
        $boards = MeetRoom::where('boardOn', true)->where('status', '!=', 'live')->update(['boardOn' => false, 'updated_at' => $now]);

        $this->info('Pruned '.$signals.' signal(s), marked '.$stale->count().' person(s) gone, idled '.$idled.' room(s)'
            .($expired ? ', closed '.$expired.' session(s) past their limit' : '')
            .($boards ? ', took '.$boards.' whiteboard(s) off empty stages' : '')
            .($failed ? ', marked '.$failed.' unsaved recording(s) unfinished' : '').'.');
    }

    /**
     * Live rooms nobody was seen in for 10 minutes go idle; their session
     * closes when the last person was seen.
     *
     * @return array{0: int, 1: int} rooms idled, recordings marked unfinished
     */
    private function idleRooms(Carbon $now): array
    {
        $live = MeetRoom::where('status', 'live')->pluck('id')->all();
        if (! $live) {
            return [0, 0];
        }
        $seen = MeetParticipant::whereIn('roomId', $live)->selectRaw('roomId, max(lastSeenAt) as seen')->groupBy('roomId')->pluck('seen', 'roomId')->all();
        $cut = $now->copy()->subMinutes(self::IDLE_MINUTES);
        $idle = array_values(array_filter($live, fn ($id) => empty($seen[$id]) || Carbon::parse($seen[$id], config('app.timezone'))->lt($cut)));
        if (! $idle) {
            return [0, 0];
        }

        foreach (MeetSession::whereIn('roomId', $idle)->whereNull('endedAt')->get() as $s) {
            $last = empty($seen[$s->roomId]) ? $s->startedAt : Carbon::parse($seen[$s->roomId], config('app.timezone'));
            MeetSessions::close($s, 'empty', $last->max($s->startedAt));
        }
        $idled = MeetRoom::whereIn('id', $idle)->where('status', 'live')->update(['status' => 'idle', 'updated_at' => $now]);
        $failed = MeetRecording::whereIn('roomId', $idle)->where('status', 'recording')->update([
            'status' => 'local',
            'error' => self::CLOSED_WHILE_RECORDING,
            'updated_at' => $now,
        ]);

        return [$idled, $failed];
    }

    /**
     * Recordings stuck for hours in saving or uploading (the host's tab closed
     * or crashed half-way; a running upload keeps its row fresh), or in
     * recording in a room that is no longer live, are marked unfinished
     * (local): the library stops showing them as saving, and the host can
     * still save or download them from the room on that computer.
     */
    private function staleRecordings(Carbon $now): int
    {
        $live = MeetRoom::where('status', 'live')->pluck('id')->all();

        return MeetRecording::active()
            ->where('updated_at', '<', $now->copy()->subHours(self::STALE_RECORDING_HOURS))
            ->where(fn ($q) => $q->whereIn('status', ['saving', 'uploading'])
                ->orWhere(fn ($q) => $q->where('status', 'recording')->whereNotIn('roomId', $live)))
            ->update(['status' => 'local', 'error' => self::NOT_UPLOADED, 'updated_at' => $now]);
    }

    /**
     * Sessions still open after their end time (nobody polled to end them)
     * are closed at that end time.
     */
    private function closeExpired(Carbon $now): int
    {
        $n = 0;
        $overdue = MeetSession::whereNull('endedAt')->whereNotNull('endsAt')->where('endsAt', '<', $now->copy()->subMinute())->get();
        foreach ($overdue as $s) {
            $room = MeetRoom::find($s->roomId);
            if ($room && (int) $room->sessionId === (int) $s->id && MeetRooms::presentCount((int) $room->id) > 0) {
                MeetRooms::end($room, 'time');
            } else {
                MeetSessions::close($s, 'time', $s->endsAt);
            }
            $n++;
        }

        return $n;
    }
}
