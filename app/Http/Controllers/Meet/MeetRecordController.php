<?php

namespace App\Http\Controllers\Meet;

use App\Http\Controllers\Concerns\JsonEnvelope;
use App\Http\Controllers\Controller;
use App\Models\MeetMedia;
use App\Models\MeetRecording;
use App\Models\MeetRoom;
use App\Models\User;
use App\Services\Media\MediaStorage;
use App\Services\Meet\MeetPost;
use App\Services\Meet\MeetRooms;
use App\Services\Usage\UsageMeter;
use App\Support\SafeErrors;
use App\Support\Text;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Throwable;

/**
 * The host's browser records the meeting (port of DS AXIS's
 * MeetRecordController); these keep the server's row of it:
 *
 *   begin   when Record is pressed
 *   update  status (MeetRecording::STATUSES: recording → saving → local, saved
 *           on the host's computer → uploading once the host says Upload →
 *           ready; local again with an error when the upload fails), length,
 *           who spoke when, where each picture sat
 *   attach  the finished video, and an audio-only copy for transcription,
 *           once uploaded to the library (route('media.upload.*'))
 *
 * Attaching never starts a transcript or AI by itself: the recording page's
 * buttons do, or the host's "Make an AI summary after it uploads" (attach's
 * `summarize`), which queues only the summary. The room's Studio also reads
 * the owner's library (music, pictures, videos for the stage) and asks for a
 * link guests can play (library, mediaLink).
 */
class MeetRecordController extends Controller
{
    use JsonEnvelope;

    /** {code, title?, startedAtMs, width, height} → {id, status, transcriptStatus, summaryStatus, url, ai: {summary, why}, storage: {used, cap}} */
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

        return $this->ok($this->answer($rec) + ['ai' => $this->summaryOffer($user), 'storage' => $this->storage($user)], 'Recording started.');
    }

    /**
     * {id, status?, durationMs?, speakers?, layout?, error?}. A recording whose
     * video is already in the library stays ready: a stale tab (an old copy
     * still on the host's computer) cannot mark it unsaved or discarded. The
     * same status again keeps the row fresh while a long upload runs
     * (meet:prune marks rows stuck for hours as not uploaded). Status local
     * answers with the library's storage too (the host is asked next whether
     * to upload a copy).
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

        $answer = $this->answer($rec);
        if ($status === 'local') {
            $answer['storage'] = $this->storage($request->user());
        }

        return $this->ok($answer, 'Saved.');
    }

    /**
     * {id, kind: video|audio, mediaId, summarize?}: a ready file of the owner's
     * library → the recording's video or audio. The video makes it ready.
     * Nothing is transcribed or sent to AI here, except the summary the host
     * asked for with `summarize` (with the video), when the plan allows it:
     * the answer's `summary` says whether it was queued, and why not.
     */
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
        // never linked to a file storage does not have whole (the host's copy is kept until this answers)
        if (! $media->path || MediaStorage::size($media->path) !== (int) $media->sizeBytes) {
            $media->forceFill(['status' => 'failed', 'delete_status' => 'deleted'])->save();

            return $this->fail('The uploaded copy is not whole in Meetly’s storage, so it was not kept. Upload it again: your copy on this computer is fine.', 409);
        }

        if ($kind === 'video') {
            $rec->forceFill([
                'mediaId' => $media->id,
                'status' => 'ready',
                'error' => null,
                'durationMs' => $rec->durationMs ?: (int) $media->durationMs,
                'width' => $rec->width ?: $media->width,
                'height' => $rec->height ?: $media->height,
            ])->save();
        } else {
            $rec->forceFill(['audioMediaId' => $media->id])->save();
        }

        $answer = $this->answer($rec);
        if ($kind === 'video' && $request->boolean('summarize')) {
            $refusal = MeetPost::summaryRefusal($rec, $request->user());
            if (! $refusal && ! in_array($rec->summaryStatus, ['queued', 'running'], true)) {
                $rec->queueSummary();
                $rec->refresh();
            }
            $answer = $this->answer($rec) + ['summary' => ['queued' => ! $refusal, 'message' => $refusal['message'] ?? null]];
        }

        return $this->ok($answer, $kind === 'video' ? 'The recording is saved.' : 'The audio is saved.');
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
     * Can the host tick "Make an AI summary after it uploads"? {summary, why}
     * (the plan has AI summaries and Meetly has an AI key).
     *
     * @return array{summary: bool, why: string|null}
     */
    private function summaryOffer(User $user): array
    {
        if (! MeetPost::aiClipsAllowed($user)) {
            return ['summary' => false, 'why' => 'AI summaries come with the Starter plan and up.'];
        }
        if (! Text::available()) {
            return ['summary' => false, 'why' => 'AI summaries are not set up on Meetly yet.'];
        }

        return ['summary' => true, 'why' => null];
    }

    /**
     * The owner's library: bytes used and the plan's cap (with storage packs).
     *
     * @return array{used: int, cap: int}
     */
    private function storage(User $user): array
    {
        $meter = app(UsageMeter::class);

        return ['used' => $meter->storageUsedBytes($user), 'cap' => $meter->storageCapBytes($user)];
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
