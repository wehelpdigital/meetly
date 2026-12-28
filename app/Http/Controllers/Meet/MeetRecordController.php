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
 * MeetRecordController) and saves it only on the host's computer, in a
 * folder they chose (meet-recorder.js): recordings are never uploaded. These
 * keep the server's row of it, so the Recordings page lists it:
 *
 *   begin   when Record is pressed
 *   update  status (MeetRecording::STATUSES: recording → saving → local, saved
 *           on the host's computer, with the reason when it is not in its
 *           folder yet; failed when the host discards it) and length
 *
 * Recordings uploaded before (status ready) stay as they are: a stale tab
 * cannot change them. The room's Studio also reads the owner's library
 * (music, pictures, videos for the stage) and asks for a link guests can play
 * (library, mediaLink).
 */
class MeetRecordController extends Controller
{
    use JsonEnvelope;

    /** {code, title?, startedAtMs, width, height} → {id, status, transcriptStatus, summaryStatus, url} */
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

    /**
     * {id, status?, durationMs?, speakers?, layout?, error?}. A recording whose
     * video is already in the library (uploaded before recordings stayed on
     * the host's computer) stays ready: a stale tab cannot mark it unsaved or
     * discarded. The same status again keeps the row fresh (meet:prune marks
     * rows stuck for hours as kept on the host's computer).
     */
    public function update(Request $request): JsonResponse
    {
        $rec = $this->own($request, $request->input('id'));
        if (! $rec) {
            return $this->fail('Recording not found.', 404);
        }
        $v = Validator::make($request->all(), [
            'status' => 'nullable|in:'.implode(',', MeetRecording::STATUSES),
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
        $settled = $rec->status === 'ready' && $rec->mediaId;
        if ($status) {
            if ($status === 'ready' && ! $rec->mediaId) {
                return $this->fail('Attach the video first.');
            }
            if (! $settled) {
                $fields['status'] = $status;
            }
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
        if ($request->has('error') && ! $settled) {
            $fields['error'] = MeetRooms::clean($request->input('error'), 2000, true) ?: null;
        }
        $rec->forceFill($fields);
        if ($rec->isDirty()) {
            $rec->save();
        } elseif ($status) {
            $rec->touch();
        }

        return $this->ok($this->answer($rec), 'Saved.');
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
            ->when(array_key_exists((string) $request->query('source'), MeetMedia::SOURCES), fn ($q) => $q->where('source', (string) $request->query('source')))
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

    private function answer(MeetRecording $rec): array
    {
        return [
            'id' => $rec->id,
            'status' => $rec->status,
            'transcriptStatus' => $rec->transcriptStatus,
            'summaryStatus' => $rec->summaryStatus,
            'url' => route('recordings.show', $rec->id),
        ];
    }
}
