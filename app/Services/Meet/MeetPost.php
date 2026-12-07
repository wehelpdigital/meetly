<?php

namespace App\Services\Meet;

use App\Models\MeetRecording;
use App\Models\User;
use App\Services\Usage\UsageMeter;
use App\Support\SafeErrors;
use App\Support\Text;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

/**
 * After a recording (ported from DS AXIS's Meet module): its transcript, then
 * its AI highlight clips and notes, with the plan's limits:
 *
 *   transcription  AI (OpenAI / Gemini) only while the plan's monthly minutes
 *                  cover the whole recording (UsageMeter::transcriptionMinutesLeft);
 *                  otherwise the live captions are used, free. A finished AI
 *                  transcript records its audio length (transcribedSeconds) and
 *                  when (transcribedAt): that is what the meter counts.
 *   AI clips/notes only on plans with aiClips (Starter and up).
 *
 * The work runs in queued jobs (App\Jobs\TranscribeRecording, App\Jobs\FindClips)
 * started by the recording page or by the recorder once the video is in; and
 * recordings:run (every minute) takes whatever no worker picked up, one
 * transcript and one AI pass per run. A job is claimed with one conditional
 * update, so two runners never do the same one; a job left "running" for 30
 * minutes (a run that died) is queued again.
 */
class MeetPost
{
    public const STUCK_MINUTES = 30;

    /** Queued this long without a worker taking it: recordings:run does it itself. */
    public const GRACE_SECONDS = 90;

    public static function run(?Command $cmd = null): void
    {
        if (! Schema::hasTable('meet_recordings')) {
            return;
        }
        $say = function (string $line) use ($cmd) {
            $cmd?->line($line);
        };
        @set_time_limit(0);

        $stuck = now()->subMinutes(self::STUCK_MINUTES);
        $n = MeetRecording::active()->where('transcriptStatus', 'running')->where('updated_at', '<', $stuck)->update(['transcriptStatus' => 'queued', 'updated_at' => now()->subMinutes(5)]);
        $n += MeetRecording::active()->where('aiStatus', 'running')->where('updated_at', '<', $stuck)->update(['aiStatus' => 'queued', 'updated_at' => now()->subMinutes(5)]);
        if ($n) {
            $say('Recordings: queued '.$n.' stuck job(s) again.');
        }

        $before = now()->subSeconds(self::GRACE_SECONDS);

        $rec = self::claim('transcriptStatus', null, $before);
        if ($rec) {
            $say('Recordings: transcribing #'.$rec->id.'…');
            self::transcribe($rec);
            $say('Recordings: transcript #'.$rec->id.' '.$rec->transcriptStatus.($rec->transcriptError ? ': '.$rec->transcriptError : '').'.');
        }

        $rec = self::claim('aiStatus', null, $before);
        if ($rec) {
            $say('Recordings: finding highlights for #'.$rec->id.'…');
            self::findClips($rec);
            $say('Recordings: AI #'.$rec->id.' '.$rec->aiStatus.($rec->aiError ? ': '.$rec->aiError : '').'.');
        }
    }

    /**
     * The recording queued for $column, now marked running (or null): the one
     * with $id, or else the oldest queued before $before.
     */
    public static function claim(string $column, ?int $id = null, mixed $before = null): ?MeetRecording
    {
        $ids = $id ? [$id] : MeetRecording::active()->where($column, 'queued')
            ->when($before, fn ($q) => $q->where('updated_at', '<', $before))
            ->orderBy('updated_at')->orderBy('id')->limit(5)->pluck('id')->all();
        foreach ($ids as $candidate) {
            $won = MeetRecording::active()->where('id', $candidate)->where($column, 'queued')
                ->update([$column => 'running', 'updated_at' => now()]);
            if ($won) {
                return MeetRecording::find($candidate);
            }
        }

        return null;
    }

    /** Makes the transcript of a claimed recording (transcriptStatus running) and saves the outcome on it. */
    public static function transcribe(MeetRecording $rec): void
    {
        try {
            $owner = $rec->owner;
            $aiAllowed = $owner ? self::transcription($rec, $owner)['enough'] : false;
            $result = MeetTranscriber::transcribe($rec, $aiAllowed);
            $fields = [
                'transcript' => json_encode($result['segments'], JSON_UNESCAPED_UNICODE),
                'transcriptSource' => $result['source'],
                'transcriptStatus' => 'done',
                'transcriptError' => null,
            ];
            if ($result['source'] !== 'captions') {
                $fields += self::metered($rec, $owner, (float) $result['seconds']);
            }
            $rec->forceFill($fields)->save();
        } catch (\Throwable $e) {
            $rec->forceFill([
                'transcriptStatus' => 'failed',
                'transcriptError' => mb_substr(SafeErrors::say($e, 'The transcript could not be made. Try again in a few minutes.'), 0, 2000),
            ])->save();

            return;
        }

        if (self::autoClips($rec)) {
            $rec->queueAi();
        }
    }

    /** Finds the AI highlight clips and writes the notes of a claimed recording (aiStatus running). */
    public static function findClips(MeetRecording $rec): void
    {
        $owner = $rec->owner;
        if (! $owner || ! self::aiClipsAllowed($owner)) {
            $rec->forceFill(['aiStatus' => 'failed', 'aiError' => 'AI highlights and notes come with the Starter plan and up.'])->save();

            return;
        }
        if (! Text::available()) {
            $rec->forceFill(['aiStatus' => 'failed', 'aiError' => 'AI highlights are not set up on Meetly yet.'])->save();

            return;
        }
        $errors = [];
        try {
            MeetClipFinder::clips($rec);
        } catch (\Throwable $e) {
            $errors[] = 'Highlights: '.SafeErrors::say($e, 'the highlight clips could not be found.');
        }
        try {
            $rec->forceFill(['notes' => json_encode(MeetClipFinder::notes($rec), JSON_UNESCAPED_UNICODE)]);
        } catch (\Throwable $e) {
            $errors[] = 'Notes: '.SafeErrors::say($e, 'the notes could not be written.');
        }
        $rec->forceFill([
            'aiStatus' => $errors ? 'failed' : 'done',
            'aiError' => $errors ? mb_substr(implode(' ', $errors), 0, 2000) : null,
        ])->save();
    }

    /**
     * The plan's AI transcription for this recording:
     * {needed, left, cap, enough, ai (a key is set)} (minutes).
     */
    public static function transcription(MeetRecording $rec, User $owner): array
    {
        $meter = app(UsageMeter::class);
        $needed = MeetTranscriber::minutesNeeded($rec);
        $left = $meter->transcriptionMinutesLeft($owner);

        return [
            'needed' => $needed,
            'left' => $left,
            'cap' => (int) $owner->currentPlan()['transcriptionMinutes'],
            'enough' => $left >= $needed,
            'ai' => MeetTranscriber::aiConfigured(),
        ];
    }

    public static function aiClipsAllowed(User $owner): bool
    {
        return (bool) $owner->currentPlan()['aiClips'];
    }

    /** Should a new transcript go on to AI highlights by itself? (the room's autoClips, the plan, a key) */
    public static function autoClips(MeetRecording $rec): bool
    {
        if ($rec->transcriptStatus !== 'done' || in_array($rec->aiStatus, ['queued', 'running'], true) || ! Text::available()) {
            return false;
        }
        $owner = $rec->owner;
        if (! $owner || ! self::aiClipsAllowed($owner)) {
            return false;
        }
        $room = $rec->room;

        return $room ? (bool) ($room->settingsArray()['autoClips'] ?? true) : true;
    }

    /**
     * The meter fields for an AI transcript of $seconds of audio. A second AI
     * transcript in the same usage cycle adds to the first (both were paid
     * for); one from an earlier cycle is replaced (that cycle is over).
     */
    private static function metered(MeetRecording $rec, ?User $owner, float $seconds): array
    {
        $seconds = (int) ceil(max($seconds, 1.0));
        if ($owner && $rec->transcribedAt && (int) $rec->transcribedSeconds > 0) {
            [$start, $end] = app(UsageMeter::class)->cycle($owner);
            if ($rec->transcribedAt->greaterThanOrEqualTo($start) && $rec->transcribedAt->lessThan($end)) {
                $seconds += (int) $rec->transcribedSeconds;
            }
        }

        return ['transcribedSeconds' => $seconds, 'transcribedAt' => now()];
    }
}
