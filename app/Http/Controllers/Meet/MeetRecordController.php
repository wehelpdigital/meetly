<?php

namespace App\Http\Controllers\Meet;

use App\Http\Controllers\Concerns\JsonEnvelope;
use App\Http\Controllers\Controller;
use App\Models\MeetMedia;
use App\Models\MeetRecording;
use App\Models\MeetRoom;
use App\Services\Meet\MeetRooms;
use App\Support\SafeErrors;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Throwable;

/**
 * The host's browser records the meeting (port of DS AXIS's
 * MeetRecordController); these keep the server's row of it:
 *
 *   begin   when Record is pressed
 *   update  status, length, who spoke when, where each picture sat
 *   attach  the finished video, and an audio-only copy for transcription,
 *           once uploaded to the library (route('media.upload.*'))
 *
 * Attaching queues the transcription (when the room's "autoClips" is on);
 * the recordings pages and their worker do the rest. The room's Studio also
 * reads the owner's library (music, pictures, videos for the stage) and asks
 * for a link guests can play (library, mediaLink).
 */
class MeetRecordController extends Controller
{
    use JsonEnvelope;

    private const STATUSES = ['recording', 'saving', 'uploading', 'ready', 'failed'];

    /** {code, title?, startedAtMs, width, height} → {id, status, url} */
    public function begin(Request $request): JsonResponse
    {
        $v = Validator::make($request->all(), [
            'code' => 'required|string|max:16',
            'title' => 'nullable|string|max:150',
            'startedAtMs' => 'nullable|integer|min:0',
            'width' => 'nullable|integer|min:16|max:7680',
            'height' => 'nullable|integer|min:16|max:7680',
        ], ['code.required' => 'Which meeting is this recording of?']);
        if ($v->fails()) {
            return $this->fail($v->errors()->first());
        }
        $user = $request->user();
        if ($user->isSuspended()) {
            return $this->fail('Your account is on hold, so recordings can’t be made right now.', 403);
        }
        $room = MeetRoom::active()->forUser($user->id)->where('code', (string) $request->input('code'))->first();
        if (! $room) {
            return $this->fail('That meeting was not found among yours (its link may have been replaced).', 404);
        }
        try {
            $title = MeetRooms::clean($request->input('title'), 150) ?: mb_substr($room->title.' · '.now()->format('M j, Y'), 0, 150);
            $rec = MeetRecording::create([
                'roomId' => $room->id,
                'usersId' => $user->id,
                'title' => $title,
                'status' => 'recording',
                'startedAtMs' => (int) ($request->input('startedAtMs') ?: MeetRooms::nowMs()),
                'width' => $request->filled('width') ? (int) $request->input('width') : null,
                'height' => $request->filled('height') ? (int) $request->input('height') : null,
                'transcriptStatus' => 'none',
                'aiStatus' => 'none',
                'delete_status' => 'active',
            ]);
        } catch (Throwable $e) {
            return $this->fail(SafeErrors::say($e, 'The recording could not be started on the server.'), 500);
        }

        return $this->ok($this->answer($rec), 'Recording started.');
    }

    /** {id, status?, durationMs?, speakers?, layout?, error?} */
    public function update(Request $request): JsonResponse
    {
        $rec = $this->own($request, $request->input('id'));
        if (! $rec) {
            return $this->fail('Recording not found.', 404);
        }
        $v = Validator::make($request->all(), [
            'status' => 'nullable|in:'.implode(',', self::STATUSES),
            'durationMs' => 'nullable|integer|min:0|max:86400000',
            'width' => 'nullable|integer|min:16|max:7680',
            'height' => 'nullable|integer|min:16|max:7680',
            'error' => 'nullable|string|max:2000',
        ]);
        if ($v->fails()) {
            return $this->fail($v->errors()->first());
        }
        $fields = [];
        $status = $request->input('status');
        if ($status) {
            if ($status === 'ready' && ! $rec->mediaId) {
                return $this->fail('Attach the video first.');
            }
            $fields['status'] = $status;
        }
        if ($request->filled('durationMs')) {
            $fields['durationMs'] = (int) $request->input('durationMs');
        }
        foreach (['width', 'height'] as $k) {
            if ($request->filled($k)) {
                $fields[$k] = (int) $request->input($k);
            }
        }
        foreach (['speakers' => 4194304, 'layout' => 4194304] as $k => $max) {
            if (! $request->has($k)) {
                continue;
            }
            $value = $request->input($k);
            if (is_string($value)) {
                $value = json_decode($value, true);
            }
            if ($value !== null && ! is_array($value)) {
                return $this->fail('The '.$k.' are JSON.');
            }
            $json = $value === null ? null : json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($json !== null && strlen($json) > $max) {
                return $this->fail('The '.$k.' are too long.', 413);
            }
            $fields[$k] = $json;
        }
        if ($request->has('error')) {
            $fields['error'] = MeetRooms::clean($request->input('error'), 2000, true) ?: null;
        }
        if ($fields) {
            $rec->forceFill($fields)->save();
        }

        return $this->ok($this->answer($rec), 'Saved.');
    }

    /** {id, kind: video|audio, mediaId}: a ready file of the owner's library → the recording's video or audio. */
    public function attach(Request $request): JsonResponse
    {
        $rec = $this->own($request, $request->input('id'));
        if (! $rec) {
            return $this->fail('Recording not found.', 404);
        }
        $kind = is_string($request->input('kind')) ? $request->input('kind') : '';
        if (! in_array($kind, ['video', 'audio'], true)) {
            return $this->fail('Attach a video or an audio file.');
        }
        $media = $this->ownMedia($request, $request->input('mediaId'));
        if (! $media || $media->status !== 'ready') {
            return $this->fail('That file is not in your library (or has not finished uploading).', 404);
        }
        if ($media->kind !== $kind && ! ($kind === 'audio' && $media->kind === 'video')) {
            return $this->fail('That file is '.($media->kind === 'image' ? 'a picture' : 'an '.$media->kind.' file').', not '.($kind === 'video' ? 'a video' : 'audio').'.');
        }

        $fields = [];
        if ($kind === 'video') {
            $fields = [
                'mediaId' => $media->id,
                'status' => 'ready',
                'error' => null,
                'durationMs' => $rec->durationMs ?: (int) $media->durationMs,
                'width' => $rec->width ?: $media->width,
                'height' => $rec->height ?: $media->height,
            ];
        } else {
            $fields['audioMediaId'] = $media->id;
        }
        $hasAudio = $kind === 'audio' || $rec->audioMediaId;
        if (($kind === 'audio' || ! $hasAudio) && ! in_array($rec->transcriptStatus, ['queued', 'running', 'done'], true) && $this->autoTranscribe($rec)) {
            $fields['transcriptStatus'] = 'queued';
            $fields['transcriptError'] = null;
        }
        $rec->forceFill($fields)->save();
        if (($fields['transcriptStatus'] ?? null) === 'queued') {
            // Start the transcript now; recordings:run picks up any that are missed.
            $rec->queueTranscript();
        }

        return $this->ok($this->answer($rec), $kind === 'video' ? 'The recording is saved.' : 'The audio is saved.');
    }

    /**
     * ?kind=audio|image|video&per=40: the owner's ready library files, newest first (the Studio's pickers).
     * Only pictures, sound and video: files shared in a meeting's chat (kind file) never show here.
     */
    public function library(Request $request): JsonResponse
    {
        $kind = $request->query('kind');
        $per = max(1, min(100, (int) $request->query('per', 40)));
        $rows = MeetMedia::active()->forUser($request->user()->id)->ready()
            ->when(in_array($kind, MeetMedia::KINDS, true), fn ($q) => $q->where('kind', $kind), fn ($q) => $q->whereIn('kind', MeetMedia::KINDS))
            ->orderByDesc('id')->limit($per)->get();

        return $this->ok($rows->map->toLibrary()->values()->all());
    }

    /** ?id= one of the owner's own ready library files → a link anyone in the room can fetch for 12 hours. */
    public function mediaLink(Request $request): JsonResponse
    {
        $media = $this->ownMedia($request, $request->query('id'));
        if (! $media || $media->status !== 'ready') {
            return $this->fail('That file is not in your library.', 404);
        }

        return $this->ok([
            'url' => $media->publicUrl(12),
            'kind' => $media->kind,
            'name' => $media->name,
            'durationMs' => $media->durationMs,
            'width' => $media->width,
            'height' => $media->height,
        ]);
    }

    // ------------------------------------------------------------------

    private function own(Request $request, mixed $id): ?MeetRecording
    {
        return $id ? MeetRecording::active()->forUser($request->user()->id)->where('id', (int) $id)->first() : null;
    }

    private function ownMedia(Request $request, mixed $id): ?MeetMedia
    {
        return $id ? MeetMedia::active()->forUser($request->user()->id)->where('id', (int) $id)->first() : null;
    }

    /**
     * Transcribe (and find reel clips) after each recording when the room's
     * own "autoClips" switch is on. When off, the recording page's Transcribe
     * button still does it.
     */
    private function autoTranscribe(MeetRecording $rec): bool
    {
        $room = MeetRoom::find($rec->roomId);

        return ! $room || (bool) $room->settingsArray()['autoClips'];
    }

    private function answer(MeetRecording $rec): array
    {
        return [
            'id' => $rec->id,
            'status' => $rec->status,
            'transcriptStatus' => $rec->transcriptStatus,
            'url' => route('recordings.show', $rec->id),
        ];
    }
}
