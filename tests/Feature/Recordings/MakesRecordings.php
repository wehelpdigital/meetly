<?php

namespace Tests\Feature\Recordings;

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
 * library files with real bytes on a faked media disk, a recording uploaded
 * before recordings stayed on the host's computer, and clips.
 */
trait MakesRecordings
{
    protected function fakeMediaDisk(): void
    {
        Storage::fake(MediaStorage::diskName());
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
}
