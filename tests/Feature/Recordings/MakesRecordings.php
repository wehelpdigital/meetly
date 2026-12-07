<?php

namespace Tests\Feature\Recordings;

use App\Models\MeetCaption;
use App\Models\MeetClip;
use App\Models\MeetMedia;
use App\Models\MeetRecording;
use App\Models\MeetRoom;
use App\Models\User;
use App\Services\Media\MediaStorage;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Rows for the recordings tests (the meet tables have no factories): a room,
 * library files with real bytes on a faked media disk, a ready recording,
 * clips and live captions.
 */
trait MakesRecordings
{
    protected function fakeMediaDisk(): void
    {
        Storage::fake(MediaStorage::diskName());
    }

    /** No AI keys at all (each test turns on what it needs). */
    protected function withoutAiKeys(): void
    {
        config(['meetly.ai.openai_key' => null, 'meetly.ai.gemini_key' => null]);
    }

    protected function withOpenAi(): void
    {
        config(['meetly.ai.openai_key' => 'test-openai-key', 'meetly.ai.gemini_key' => null]);
    }

    protected function makeRoom(User $user, array $settings = []): MeetRoom
    {
        return MeetRoom::create([
            'usersId' => $user->id,
            'code' => strtolower(Str::random(10)),
            'title' => 'Weekly team sync',
            'mode' => 'meeting',
            'engine' => 'p2p',
            'settings' => $settings,
            'status' => 'idle',
            'delete_status' => 'active',
        ]);
    }

    /** A ready library file whose bytes are on the (faked) media disk. */
    protected function makeMedia(User $user, array $attributes = [], string $bytes = 'not really a video, but bytes'): MeetMedia
    {
        $kind = $attributes['kind'] ?? 'video';
        $ext = $kind === 'audio' ? 'webm' : 'mp4';
        $path = 'media/'.$user->id.'/'.Str::random(32).'.'.$ext;
        MediaStorage::disk()->put($path, $bytes);
        $thumb = null;
        if (($attributes['withThumb'] ?? false) === true) {
            $thumb = 'media/'.$user->id.'/thumbs/'.Str::random(32).'.jpg';
            MediaStorage::disk()->put($thumb, 'jpeg bytes');
        }
        unset($attributes['withThumb']);

        return MeetMedia::create(array_merge([
            'usersId' => $user->id,
            'kind' => $kind,
            'source' => 'record',
            'name' => 'Weekly team sync.'.$ext,
            'path' => $path,
            'mime' => $kind === 'audio' ? 'audio/webm' : 'video/mp4',
            'sizeBytes' => strlen($bytes),
            'width' => $kind === 'video' ? 1280 : null,
            'height' => $kind === 'video' ? 720 : null,
            'durationMs' => 120000,
            'thumbPath' => $thumb,
            'status' => 'ready',
            'meta' => [],
            'delete_status' => 'active',
        ], $attributes));
    }

    /** A ready recording (2 minutes) with its video in the library. */
    protected function makeRecording(User $user, array $attributes = [], ?MeetMedia $video = null, ?MeetRoom $room = null): MeetRecording
    {
        $room ??= $this->makeRoom($user);
        $video ??= $this->makeMedia($user);

        return MeetRecording::create(array_merge([
            'roomId' => $room->id,
            'usersId' => $user->id,
            'title' => 'Weekly team sync',
            'status' => 'ready',
            'startedAtMs' => now()->subHour()->getTimestampMs(),
            'durationMs' => 120000,
            'width' => 1280,
            'height' => 720,
            'mediaId' => $video->id,
            'transcriptStatus' => 'none',
            'aiStatus' => 'none',
            'delete_status' => 'active',
        ], $attributes));
    }

    /** A transcript line every 10 seconds for the whole recording. */
    protected function giveTranscript(MeetRecording $rec): MeetRecording
    {
        $lines = [];
        for ($s = 0; $s < $rec->durationMs / 1000; $s += 10) {
            $lines[] = ['s' => $s, 'e' => $s + 9.5, 'text' => 'Point number '.($s / 10 + 1).' about the launch plan and what we learned.', 'speaker' => $s % 20 ? 'Ana' : 'Ben'];
        }
        $rec->forceFill(['transcript' => json_encode($lines), 'transcriptStatus' => 'done', 'transcriptSource' => 'openai'])->save();

        return $rec;
    }

    protected function makeClip(MeetRecording $rec, array $attributes = []): MeetClip
    {
        return MeetClip::create(array_merge([
            'recordingId' => $rec->id,
            'usersId' => $rec->usersId,
            'startSec' => 10,
            'endSec' => 40,
            'title' => 'The launch plan',
            'source' => 'manual',
            'status' => 'idea',
            'delete_status' => 'active',
        ], $attributes));
    }

    /** Live captions said during the recording. */
    protected function giveCaptions(MeetRecording $rec): void
    {
        foreach ([[2, 6, 'Good morning everyone.'], [8, 14, 'Let us look at the launch plan.']] as [$from, $to, $text]) {
            MeetCaption::create([
                'roomId' => $rec->roomId,
                'peerId' => 'peer-ana',
                'name' => 'Ana',
                'text' => $text,
                'startMs' => $rec->startedAtMs + $from * 1000,
                'endMs' => $rec->startedAtMs + $to * 1000,
            ]);
        }
    }
}
