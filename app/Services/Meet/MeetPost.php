<?php

namespace App\Services\Meet;

use App\Jobs\SummarizeRecording;
use App\Models\MeetRecording;
use App\Models\User;
use App\Services\Usage\UsageMeter;
use App\Support\SafeErrors;
use App\Support\Text;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

/**
 * After a recording (ported from DS AXIS's Meet module): its transcript, its
 * AI highlight clips and notes, and its AI summary, with the plan's limits:
 *
 *   transcription  AI (OpenAI / Gemini) only while the plan's monthly minutes
 *                  cover the whole recording (UsageMeter::transcriptionMinutesLeft);
 *                  captions saved in older meetings (meet_captions) are used
 *                  quietly when there is no AI. A finished AI transcript records
 *                  its audio length (transcribedSeconds) and when (transcribedAt):
 *                  that is what the meter counts.
 *   AI clips, notes and the summary: only on plans with aiClips (Starter and up).
 *
 * Nothing starts by itself: only when the owner asks (the recording page's
 * Transcribe / Find clips / Summarize, or "Make an AI summary after it
 * uploads" in the room). The work runs in queued jobs
 * (App\Jobs\TranscribeRecording, FindClips, SummarizeRecording); a summary
 * of a recording with no transcript makes the transcript first, in the same
 * job. recordings:run (every minute) takes whatever no worker picked up, one
 * transcript, one AI pass and one summary per run. A job is claimed with one
 * conditional update, so two runners never do the same one; a job left
 * "running" for 30 minutes (a run that died) is queued again.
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
        $n += MeetRecording::active()->where('summaryStatus', 'running')->where('updated_at', '<', $stuck)->update(['summaryStatus' => 'queued', 'updated_at' => now()->subMinutes(5)]);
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

        $rec = self::claim('summaryStatus', null, $before);
        if ($rec) {
            $say('Recordings: summarizing #'.$rec->id.'…');
            self::summarize($rec);
            $say('Recordings: summary #'.$rec->id.' '.$rec->summaryStatus.($rec->summaryError ? ': '.$rec->summaryError : '').'.');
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

    /**
     * Makes the transcript of a claimed recording (transcriptStatus running) and
     * saves the outcome on it. Nothing else starts by itself, except a summary
     * the owner asked for that was waiting for this transcript.
     */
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
            $error = mb_substr(SafeErrors::say($e, 'The transcript could not be made. Try again in a few minutes.'), 0, 2000);
            $rec->forceFill(['transcriptStatus' => 'failed', 'transcriptError' => $error])->save();
            if ($rec->fresh()?->summaryStatus === 'queued') {
                // the summary waiting for it cannot be written either
                $rec->forceFill(['summaryStatus' => 'failed', 'summaryError' => mb_substr('The transcript could not be made: '.$error, 0, 2000)])->save();
            }

            return;
        }

        if ($rec->fresh()?->summaryStatus === 'queued') {
            SummarizeRecording::dispatch($rec->id);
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
            if ($rec->fresh()?->summaryStatus !== 'running') {
                // the notes are the summary: a queued one is written now
                $rec->forceFill(['summaryStatus' => 'done', 'summaryError' => null]);
            }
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

    /**
     * Writes the AI summary of a claimed recording (summaryStatus running): its
     * transcript first when there is none yet (made here, in the same job),
     * then MeetClipFinder::notes (overview, key points, decisions, action items,
     * chapters, quotes, tags) into `notes`. Plans with aiClips only.
     */
    public static function summarize(MeetRecording $rec): void
    {
        $fail = function (string $message) use ($rec): void {
            $rec->forceFill(['summaryStatus' => 'failed', 'summaryError' => mb_substr($message, 0, 2000)])->save();
        };
        $owner = $rec->owner;
        if (! $owner || ! self::aiClipsAllowed($owner)) {
            $fail('AI summaries come with the Starter plan and up.');

            return;
        }
        if (! Text::available()) {
            $fail('AI summaries are not set up on Meetly yet.');

            return;
        }
        if (! $rec->hasTranscript()) {
            if ($rec->transcriptStatus !== 'running') {
                if ($rec->transcriptStatus !== 'queued') {
                    $rec->forceFill(['transcriptStatus' => 'queued', 'transcriptError' => null])->save();
                }
                if ($claimed = self::claim('transcriptStatus', $rec->id)) {
                    self::transcribe($claimed);
                }
                $rec->refresh();
            }
            if ($rec->transcriptStatus === 'running') {
                // another runner is making it: this waits, and transcribe() queues it again when it is done
                $rec->forceFill(['summaryStatus' => 'queued', 'updated_at' => now()])->save();

                return;
            }
            if (! $rec->hasTranscript()) {
                $fail('The transcript could not be made'.($rec->transcriptError ? ': '.$rec->transcriptError : '.'));

                return;
            }
        }
        try {
            $notes = MeetClipFinder::notes($rec);
        } catch (\Throwable $e) {
            $fail(SafeErrors::say($e, 'The summary could not be written. Try again.'));

            return;
        }
        $rec->forceFill([
            'notes' => json_encode($notes, JSON_UNESCAPED_UNICODE),
            'summaryStatus' => 'done',
            'summaryError' => null,
        ])->save();
    }

    /**
     * Why the transcript of this recording cannot be made now (the file, the
     * keys, the plan's minutes), or null when it can.
     *
     * @return array{message: string, upgrade: bool}|null
     */
    public static function transcriptRefusal(MeetRecording $rec, User $owner): ?array
    {
        if ($rec->isSaving()) {
            return ['message' => 'The recording is still being saved from the host’s browser. Try again once it is uploaded.', 'upgrade' => false];
        }
        $hasFile = (bool) MeetTranscriber::sourceMedia($rec);
        $hasCaptions = MeetTranscriber::captions($rec)->isNotEmpty();
        if (! $hasFile && ! $hasCaptions) {
            return ['message' => $rec->isLocal()
                ? 'This recording is not uploaded yet: it is still on the computer that recorded it. Open the meeting room on that computer to upload it first.'
                : 'There is no file to transcribe yet.', 'upgrade' => false];
        }
        $plan = self::transcription($rec, $owner);
        if (! $plan['ai'] && ! $hasCaptions) {
            return ['message' => 'AI transcripts need setup: no transcription key is configured on Meetly yet.', 'upgrade' => false];
        }
        if ($plan['ai'] && ! $plan['enough'] && ! $hasCaptions) {
            return ['message' => self::minutesMessage($plan).' Upgrade for more minutes.', 'upgrade' => true];
        }

        return null;
    }

    /**
     * Why an AI summary of this recording cannot be queued now (the plan, the
     * keys, and the transcript it needs first), or null when it can.
     *
     * @return array{message: string, upgrade: bool}|null
     */
    public static function summaryRefusal(MeetRecording $rec, User $owner): ?array
    {
        if (! self::aiClipsAllowed($owner)) {
            return ['message' => 'AI summaries come with the Starter plan and up. Upgrade to get a summary, key points, decisions and action items of every recording.', 'upgrade' => true];
        }
        if (! Text::available()) {
            return ['message' => 'AI summaries need setup: no AI key is configured on Meetly yet.', 'upgrade' => false];
        }
        if ($rec->hasTranscript() || in_array($rec->transcriptStatus, ['queued', 'running'], true)) {
            return null;
        }

        return self::transcriptRefusal($rec, $owner);
    }

    /** @param  array{needed: int, left: int}  $plan */
    public static function minutesMessage(array $plan): string
    {
        $needed = (int) $plan['needed'];

        return 'This recording needs '.$needed.' AI transcription minute'.($needed === 1 ? '' : 's').', and your plan has '
            .($plan['left'] > 0 ? $plan['left'] : 'none').' left this month.';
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
