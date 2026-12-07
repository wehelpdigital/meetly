<?php

namespace App\Console\Commands;

use App\Models\MeetCaption;
use App\Models\MeetMedia;
use App\Models\MeetRecording;
use App\Models\MeetRoom;
use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Local QA only (refuses in production): turns a video already in a user's
 * library (uploaded through the real media upload routes) into a finished
 * meeting recording, as the room's recorder would, with a two-person speaker
 * track and live captions, so the recording page, the transcript (from the
 * captions when no AI key is set) and the editor can be tried without
 * holding a meeting.
 */
#[Signature('recordings:demo {email : The owner} {media : The library video (meet_media id)} {--title=Weekly team sync : The recording\'s title} {--transcribe : Make the transcript now (captions when there is no AI key)}')]
#[Description('QA: make a finished recording from a library video (not in production)')]
class RecordingDemo extends Command
{
    public function handle(): int
    {
        if (app()->isProduction()) {
            $this->error('recordings:demo does not run in production.');

            return self::FAILURE;
        }
        $user = User::where('email', (string) $this->argument('email'))->first();
        $media = $user ? MeetMedia::active()->forUser($user->id)->where('id', (int) $this->argument('media'))->where('status', 'ready')->first() : null;
        if (! $user || ! $media || $media->kind !== 'video') {
            $this->error('No such user, or that video is not ready in their library.');

            return self::FAILURE;
        }

        $room = MeetRoom::active()->forUser($user->id)->orderBy('id')->first() ?: MeetRoom::create([
            'usersId' => $user->id,
            'code' => MeetRoom::newCode(),
            'title' => 'Friday Team Sync',
            'mode' => 'meeting',
            'engine' => 'p2p',
            'settings' => MeetRoom::DEFAULT_SETTINGS,
            'status' => 'idle',
            'delete_status' => 'active',
        ]);

        $durationMs = (int) ($media->durationMs ?: 20000);
        $startMs = (int) round(microtime(true) * 1000) - $durationMs - 600000;
        $names = ['peer-a' => $user->firstName(), 'peer-b' => 'Paolo'];
        $track = [];
        for ($t = 0; $t < $durationMs; $t += 5000) {
            $track[] = [$t, intdiv($t, 5000) % 2 === 0 ? 'peer-a' : 'peer-b'];
        }

        $rec = MeetRecording::create([
            'roomId' => $room->id,
            'usersId' => $user->id,
            'title' => (string) $this->option('title'),
            'status' => 'ready',
            'startedAtMs' => $startMs,
            'durationMs' => $durationMs,
            'width' => $media->width,
            'height' => $media->height,
            'mediaId' => $media->id,
            'speakers' => json_encode(['names' => $names, 'track' => $track]),
            'layout' => json_encode([[0, ['peer-a' => [0, 0, 0.5, 1], 'peer-b' => [0.5, 0, 0.5, 1]]]]),
            'transcriptStatus' => 'none',
            'aiStatus' => 'none',
            'delete_status' => 'active',
        ]);
        $media->forceFill(['meta' => array_merge((array) $media->meta, ['recordingId' => $rec->id, 'roomId' => $room->id])])->save();

        $lines = [
            'Good morning everyone, thanks for joining the weekly sync.',
            'Thanks! Quick update from the design team: the new onboarding screens are ready for review.',
            'Great. Can we ship them to the beta group by Friday?',
            'Yes, as long as the copy is final. I will send the link right after this call.',
            'Perfect. Next item: the customer interviews. We booked eight calls for next week.',
            'Nice. Let us make sure we record them and share the highlights with the whole team.',
        ];
        $step = $durationMs / count($lines);
        foreach ($lines as $i => $text) {
            MeetCaption::create([
                'roomId' => $room->id,
                'peerId' => $i % 2 === 0 ? 'peer-a' : 'peer-b',
                'name' => $i % 2 === 0 ? $names['peer-a'] : $names['peer-b'],
                'text' => $text,
                'startMs' => $startMs + (int) ($i * $step) + 200,
                'endMs' => $startMs + (int) (($i + 1) * $step) - 200,
                'lang' => 'en-US',
            ]);
        }

        if ($this->option('transcribe')) {
            $rec->queueTranscript();
        }

        $this->info('Recording #'.$rec->id.' made: '.route('recordings.show', $rec->id));

        return self::SUCCESS;
    }
}
