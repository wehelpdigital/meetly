<?php

namespace App\Http\Controllers\Recordings;

use App\Http\Controllers\Concerns\JsonEnvelope;
use App\Http\Controllers\Controller;
use App\Models\MeetClip;
use App\Models\MeetMedia;
use App\Models\MeetRecording;
use App\Models\User;
use App\Services\Media\MediaStorage;
use App\Services\Meet\MeetClipFinder;
use App\Services\Meet\MeetEdit;
use App\Services\Meet\MeetPost;
use App\Services\Meet\MeetTranscriber;
use App\Services\Usage\UsageMeter;
use App\Support\SafeErrors;
use App\Support\Text;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\View\View;
use Throwable;

/**
 * A meeting's recordings after the meeting (port of DS AXIS's
 * MeetRecordingController, as Meetly pages):
 *
 *   index    the library: every recording as a card or a row (thumbnail, title,
 *            meeting, date, length, size, status, transcript / AI badges), search
 *            and sort in the page, the plan's storage meter
 *   show     one recording: player, rename, download (original / edited copy),
 *            delete, transcript (speakers, search, click to seek), the AI
 *            summary (Summarize: overview, key points, decisions, action items,
 *            chapters, quotes; the transcript is made first when there is none),
 *            highlight clips (each can be cut into its own file in the browser),
 *            the edited copy and the share page switch
 *   editor   "Edit a copy" (public/meet-app/js/meet-recording-edit.js): the copy is
 *            made in the browser and lands in the library (source "edit"); the
 *            original is never changed
 *
 * Nothing is transcribed or sent to AI unless the owner presses a button here.
 * Plan limits enforced here (and again in MeetPost, which does the work):
 * AI transcription only while UsageMeter::transcriptionMinutesLeft() covers the
 * recording, AI clips, notes and summaries only on plans with `aiClips`. Every
 * row is the signed-in user's own; anyone else's is a 404.
 */
class RecordingController extends Controller
{
    use JsonEnvelope;

    /** The most clips one recording keeps. */
    public const MAX_CLIPS = 60;

    /** The longest a clip may be (seconds). */
    public const MAX_CLIP_SECONDS = 180;

    public function __construct(private UsageMeter $usage) {}

    public function index(Request $request): View
    {
        $user = $request->user();

        return view('recordings.index', [
            'rows' => $this->rows($user),
            'storage' => $this->storage($user),
            'plan' => $user->currentPlan(),
        ]);
    }

    /** JSON: the library rows and the storage meter (the page refreshes them while something is on its way). */
    public function list(Request $request): JsonResponse
    {
        $user = $request->user();

        return $this->ok(['rows' => $this->rows($user), 'storage' => $this->storage($user)]);
    }

    public function show(Request $request, int $id): View
    {
        $rec = $this->ownOrFail($request, $id);

        return view('recordings.show', [
            'rec' => $rec,
            'config' => [
                'id' => $rec->id,
                'routes' => $this->routes($rec),
                'studio' => $this->studio(),
            ],
        ]);
    }

    /**
     * "Edit a copy": the editor page (pieces split, removed and moved, muted parts,
     * blurred boxes, layers of pictures, videos and titles from the owner's library,
     * colour looks and fades). It loads the recording through `data` like the recording page.
     */
    public function editor(Request $request, int $id): View
    {
        $rec = $this->ownOrFail($request, $id);

        return view('recordings.edit', [
            'rec' => $rec,
            'config' => [
                'id' => $rec->id,
                'routes' => $this->routes($rec),
                'studio' => $this->studio(),
                // the layers' pickers: the owner's library (meet.library) and its files (media.file?id=, same origin)
                'media' => ['library' => route('meet.library'), 'file' => route('media.file')],
                // maxBytes: the library's video limit; a long copy gets a lower bitrate so it still fits
                'limits' => [
                    'items' => MeetEdit::MAX_ITEMS, 'minBox' => MeetEdit::MIN_BOX, 'slack' => MeetEdit::SLACK, 'maxBytes' => 8 * 1024 * 1024 * 1024,
                    'layers' => MeetEdit::MAX_LAYERS, 'videoLayers' => MeetEdit::MAX_VIDEO_LAYERS, 'effects' => MeetEdit::MAX_EFFECTS,
                ],
            ],
        ]);
    }

    /** {edit}: saves the draft edit (the editor autosaves; a closing tab sends it with sendBeacon). */
    public function editSave(Request $request, int $id): JsonResponse
    {
        $rec = $this->own($request, $id);
        if (! $rec) {
            return $this->fail('That recording was not found.', 404);
        }
        try {
            $edit = MeetEdit::clean($request->input('edit'), MeetEdit::lengthOf($rec));
        } catch (Throwable $e) {
            return $this->fail(SafeErrors::say($e, 'The edit could not be saved. Try again.'));
        }
        $rec->forceFill(['edit' => json_encode($edit, JSON_UNESCAPED_UNICODE)])->save();

        return $this->ok([
            'edit' => $edit,
            'keptSec' => round(MeetEdit::keptLength($edit['pieces'], MeetEdit::lengthOf($rec)), 3),
        ], 'Saved');
    }

    /** JSON: everything the recording page (and the editor) shows and needs. */
    public function data(Request $request, int $id): JsonResponse
    {
        $rec = $this->own($request, $id);
        if (! $rec) {
            return $this->fail('That recording was not found.', 404);
        }

        return $this->ok($this->payload($rec, $request->user()));
    }

    /**
     * {action: transcribe | findClips | summarize | notes | rename (title) | share
     *  | unshare | indexable (on) | delete | edited (mediaId, edit?) | useEdit (on) | dropEdit}
     */
    public function action(Request $request, int $id): JsonResponse
    {
        $rec = $this->own($request, $id);
        if (! $rec) {
            return $this->fail('That recording was not found.', 404);
        }
        $user = $request->user();

        return match ((string) $request->input('action')) {
            'transcribe' => $this->transcribe($rec, $user),
            'findClips' => $this->findClips($rec, $user),
            'summarize' => $this->summarize($rec, $user),
            'notes' => $this->notes($rec, $user),
            'rename' => $this->rename($rec, $request),
            'share' => $this->share($rec),
            'unshare' => $this->unshare($rec),
            'indexable' => $this->indexable($rec, $request->boolean('on')),
            'delete' => $this->destroy($rec),
            'edited' => $this->edited($rec, $request),
            'useEdit' => $this->useEdit($rec, $request->boolean('on')),
            'dropEdit' => $this->dropEdit($rec),
            default => $this->fail('Unknown action.'),
        };
    }

    /** {id?, startSec, endSec, title, hook, caption, hashtags}: a clip added by hand, or a clip changed. */
    public function clipSave(Request $request, int $id): JsonResponse
    {
        $v = Validator::make($request->all(), [
            'id' => 'nullable|integer',
            'startSec' => 'required|numeric|min:0',
            'endSec' => 'required|numeric|gt:startSec',
            'title' => 'nullable|string|max:150',
            'hook' => 'nullable|string|max:200',
            'caption' => 'nullable|string|max:5000',
            'hashtags' => 'nullable|string|max:255',
        ], [
            'startSec.required' => 'Give the clip a start time.',
            'endSec.required' => 'Give the clip an end time.',
            'endSec.gt' => 'The clip has to end after it starts.',
        ]);
        if ($v->fails()) {
            return $this->fail($v->errors()->first());
        }
        $rec = $this->own($request, $id);
        if (! $rec) {
            return $this->fail('That recording was not found.', 404);
        }
        $start = round((float) $request->input('startSec'), 2);
        $end = round((float) $request->input('endSec'), 2);
        $length = MeetEdit::lengthOf($rec);
        if ($length > 0 && $end > $length + 0.5) {
            return $this->fail('The clip ends after the recording does ('.MeetTranscriber::clock($length).').');
        }
        if ($end - $start < 1) {
            return $this->fail('A clip has to be at least a second long.');
        }
        if ($end - $start > self::MAX_CLIP_SECONDS) {
            return $this->fail('A clip can be at most 3 minutes long.');
        }
        $fields = [
            'startSec' => $start,
            'endSec' => $end,
            'title' => trim((string) $request->input('title')) ?: null,
            'hook' => trim((string) $request->input('hook')) ?: null,
            'caption' => trim((string) $request->input('caption')) ?: null,
            'hashtags' => MeetClipFinder::hashtags((string) $request->input('hashtags')) ?: null,
        ];

        if ($request->filled('id')) {
            $clip = MeetClip::active()->forUser($rec->usersId)->where('recordingId', $rec->id)->where('id', (int) $request->input('id'))->first();
            if (! $clip) {
                return $this->fail('That clip was not found.', 404);
            }
            $moved = abs($clip->startSec - $start) > 0.01 || abs($clip->endSec - $end) > 0.01;
            if ($moved && $clip->mediaId) {
                // its saved file no longer matches its times: the file goes, so storage frees
                $this->removeMedia($rec->usersId, $clip->mediaId);
                $fields += ['mediaId' => null, 'status' => 'idea'];
            }
            // a changed AI idea is the owner's own now: a new AI pass keeps it
            $clip->forceFill($fields + ['source' => 'manual'])->save();

            return $this->ok($this->clipRow($clip->fresh()), 'Clip saved');
        }

        if (MeetClip::active()->where('recordingId', $rec->id)->count() >= self::MAX_CLIPS) {
            return $this->fail('A recording can keep up to '.self::MAX_CLIPS.' clips. Remove some first.');
        }
        $clip = MeetClip::create($fields + [
            'recordingId' => $rec->id,
            'usersId' => $rec->usersId,
            'source' => 'manual',
            'status' => 'idea',
            'delete_status' => 'active',
        ]);

        return $this->ok($this->clipRow($clip), 'Clip added');
    }

    /** {action: delete | made (mediaId: the clip's own file, cut in the browser)} */
    public function clipAction(Request $request, int $id, int $clip): JsonResponse
    {
        $rec = $this->own($request, $id);
        $row = $rec ? MeetClip::active()->forUser($rec->usersId)->where('recordingId', $rec->id)->where('id', $clip)->first() : null;
        if (! $row) {
            return $this->fail('That clip was not found.', 404);
        }
        $action = (string) $request->input('action');
        if ($action === 'delete') {
            if ($row->mediaId) {
                $this->removeMedia($rec->usersId, $row->mediaId);
            }
            $row->forceFill(['delete_status' => 'deleted'])->save();

            return $this->ok(null, 'Clip removed');
        }
        if ($action === 'made') {
            $media = $this->ownVideo($rec->usersId, $request->input('mediaId'));
            if (! $media) {
                return $this->fail('That file is not in your library.', 404);
            }
            // the clip's times moved while its video was being cut (Save, then Save as video at once): not this file
            $clipSeconds = (float) $row->endSec - (float) $row->startSec;
            if ($media->durationMs && abs($media->durationMs / 1000 - $clipSeconds) > max(1.5, $clipSeconds * 0.1)) {
                $this->removeMedia($rec->usersId, $media->id);

                return $this->fail('The clip changed while its video was being made. Press Save as video again.');
            }
            if ($row->mediaId && $row->mediaId !== $media->id) {
                $this->removeMedia($rec->usersId, $row->mediaId);
            }
            $media->forceFill(['meta' => array_merge((array) $media->meta, ['recordingId' => $rec->id, 'clipId' => $row->id])])->save();
            $row->forceFill(['status' => 'made', 'mediaId' => $media->id])->save();

            return $this->ok($this->clipRow($row->fresh()), 'The clip is saved in your library');
        }

        return $this->fail('Unknown action.');
    }

    // ------------------------------------------------------------------
    // Actions
    // ------------------------------------------------------------------

    /**
     * Queues the transcript. The plan decides how: AI while its transcription
     * minutes cover the recording; with no AI, the captions an older meeting
     * saved; with neither, a message that says what to do (upgrade, or set the
     * keys up).
     */
    private function transcribe(MeetRecording $rec, User $user): JsonResponse
    {
        if ($rec->transcriptStatus === 'running') {
            return $this->fail('The transcript is being made right now.');
        }
        if ($refusal = MeetPost::transcriptRefusal($rec, $user)) {
            return $refusal['upgrade'] ? $this->upgrade($refusal['message']) : $this->fail($refusal['message']);
        }
        $plan = MeetPost::transcription($rec, $user);
        $message = 'The transcript is queued. It starts within a minute or two, and this page updates by itself.';
        if (! $plan['ai']) {
            $message = 'AI transcripts are not set up yet, so the transcript is made from the captions saved during the meeting.';
        } elseif (! $plan['enough']) {
            $message = MeetPost::minutesMessage($plan).' The transcript is made from the captions saved during the meeting instead.';
        }
        $rec->queueTranscript();

        return $this->ok($this->statuses($rec->fresh()), $message);
    }

    /**
     * Summarize: the AI summary (overview, key points, decisions, action items),
     * written by a queued job; a recording with no transcript yet is
     * transcribed first in the same job (the plan's minutes permitting).
     */
    private function summarize(MeetRecording $rec, User $user): JsonResponse
    {
        if ($rec->summaryStatus === 'running') {
            return $this->fail('The AI is writing the summary right now.');
        }
        if ($refusal = MeetPost::summaryRefusal($rec, $user)) {
            return $refusal['upgrade'] ? $this->upgrade($refusal['message']) : $this->fail($refusal['message']);
        }
        $transcribeFirst = ! $rec->hasTranscript();
        $rec->queueSummary();

        return $this->ok($this->statuses($rec->fresh()), $transcribeFirst
            ? 'The summary is queued: the recording is transcribed first, then the AI writes it. This page updates by itself.'
            : 'The AI will write the summary within a minute or two. This page updates by itself.');
    }

    private function findClips(MeetRecording $rec, User $user): JsonResponse
    {
        if ($refused = $this->aiRefusal($rec, $user)) {
            return $refused;
        }
        if ($rec->aiStatus === 'running') {
            return $this->fail('The AI is reading this recording right now.');
        }
        $rec->queueAi();

        return $this->ok($this->statuses($rec->fresh()), 'The AI will look for highlight clips and write the notes within a minute or two.');
    }

    /** The AI notes (the summary, written now, while the request waits; the page uses summarize). */
    private function notes(MeetRecording $rec, User $user): JsonResponse
    {
        if ($refused = $this->aiRefusal($rec, $user)) {
            return $refused;
        }
        @set_time_limit(180);
        try {
            $notes = MeetClipFinder::notes($rec);
        } catch (Throwable $e) {
            return $this->fail(SafeErrors::say($e, 'The notes could not be written. Try again.'), 502);
        }
        $rec->forceFill(['notes' => json_encode($notes, JSON_UNESCAPED_UNICODE), 'summaryStatus' => 'done', 'summaryError' => null])->save();

        return $this->ok(['notes' => $notes], 'Notes written');
    }

    private function rename(MeetRecording $rec, Request $request): JsonResponse
    {
        $title = trim((string) $request->input('title'));
        if ($title === '' || mb_strlen($title) > 150) {
            return $this->fail('Give the recording a title of up to 150 characters.');
        }
        $rec->forceFill(['title' => $title])->save();

        return $this->ok(['title' => $title], 'Renamed');
    }

    /** Turns the share page on: anyone with the link can watch (search engines stay out unless `indexable`). */
    private function share(MeetRecording $rec): JsonResponse
    {
        if (! $this->video($rec)) {
            return $this->fail('The video is not in your library yet, so there is nothing to share.');
        }
        $rec->ensurePublicToken();
        $rec->isPublic = true;
        $rec->save();

        return $this->ok($this->shareInfo($rec), 'Sharing is on: anyone with the link can watch');
    }

    private function unshare(MeetRecording $rec): JsonResponse
    {
        $rec->forceFill(['isPublic' => false])->save();

        return $this->ok($this->shareInfo($rec), 'Sharing is off: the link no longer works');
    }

    /** "Show in search engines" (only while shared; the page is noindex otherwise). */
    private function indexable(MeetRecording $rec, bool $on): JsonResponse
    {
        if ($on && ! $rec->isShared()) {
            return $this->fail('Turn sharing on first.');
        }
        $rec->forceFill(['isIndexable' => $on])->save();

        return $this->ok($this->shareInfo($rec), $on ? 'Search engines may list the page' : 'Search engines will not list the page');
    }

    /**
     * Deletes the recording: the row is soft-deleted (delete_status) and its
     * files (the video, the audio copy, the edited copy and the clips' files)
     * are removed from storage, so the plan's storage frees at once.
     */
    private function destroy(MeetRecording $rec): JsonResponse
    {
        $clips = MeetClip::active()->where('recordingId', $rec->id)->get();
        $ids = collect([$rec->mediaId, $rec->audioMediaId, $rec->editedMediaId])->merge($clips->pluck('mediaId'))->filter()->unique();
        $freed = 0;
        foreach ($ids as $mediaId) {
            $freed += $this->removeMedia($rec->usersId, (int) $mediaId);
        }
        MeetClip::active()->where('recordingId', $rec->id)->update(['delete_status' => 'deleted']);
        $rec->forceFill(['delete_status' => 'deleted', 'isPublic' => false, 'isIndexable' => false])->save();

        return $this->ok([
            'redirect' => route('recordings.index'),
            'freedBytes' => $freed,
        ], 'Recording deleted'.($freed > 0 ? ' ('.MediaStorage::humanBytes($freed).' freed)' : ''));
    }

    /** The copy made in the editor (an own, ready video in the library, source "edit"); a copy it replaces is deleted. */
    private function edited(MeetRecording $rec, Request $request): JsonResponse
    {
        $media = $this->ownVideo($rec->usersId, $request->input('mediaId'));
        if (! $media) {
            return $this->fail('That file is not in your library.', 404);
        }
        $edit = MeetEdit::of($rec) ?: MeetEdit::blank();
        if ($request->has('edit')) {
            try {
                $edit = MeetEdit::clean($request->input('edit'), MeetEdit::lengthOf($rec));
            } catch (Throwable $e) {
                return $this->fail(SafeErrors::say($e, 'The edit could not be saved. Try again.'));
            }
        }
        // the pieces it was made with: the share page moves chapter and transcript times through them
        if (! $edit['pieces']) {
            $edit['pieces'] = MeetEdit::piecesFromCuts($edit['cuts'], MeetEdit::lengthOf($rec));
        }
        $media->forceFill(['meta' => array_merge((array) $media->meta, ['recordingId' => $rec->id, 'meetPieces' => $edit['pieces'], 'meetCuts' => $edit['cuts']])])->save();
        if ($rec->editedMediaId && $rec->editedMediaId !== $media->id) {
            $this->removeMedia($rec->usersId, $rec->editedMediaId);
        }
        $rec->forceFill([
            'edit' => json_encode($edit, JSON_UNESCAPED_UNICODE),
            'editedMediaId' => $media->id,
            'editedAt' => now(),
        ])->save();

        return $this->ok($this->editInfo($rec), 'The edited copy is saved in your library');
    }

    private function useEdit(MeetRecording $rec, bool $on): JsonResponse
    {
        if ($on && ! $this->editedVideo($rec)) {
            return $this->fail('Make the edited copy first.');
        }
        $rec->forceFill(['episodeUsesEdit' => $on])->save();

        return $this->ok($this->editInfo($rec), $on ? 'The share page plays the edited copy' : 'The share page plays the original again');
    }

    /** Deletes the edited copy (its file goes, so storage frees). The original and the draft edit stay. */
    private function dropEdit(MeetRecording $rec): JsonResponse
    {
        if ($rec->editedMediaId) {
            $this->removeMedia($rec->usersId, $rec->editedMediaId);
        }
        $rec->forceFill(['editedMediaId' => null, 'editedAt' => null, 'episodeUsesEdit' => false])->save();

        return $this->ok($this->editInfo($rec), 'The edited copy was deleted (the original and your edit stay)');
    }

    // ------------------------------------------------------------------
    // Plan checks
    // ------------------------------------------------------------------

    /** Why AI clips / notes cannot run for this recording (a JSON answer), or null when they can. */
    private function aiRefusal(MeetRecording $rec, User $user): ?JsonResponse
    {
        if (! $rec->transcriptLines()) {
            return $this->fail('Make the transcript first.');
        }
        if (! MeetPost::aiClipsAllowed($user)) {
            return $this->upgrade('AI highlights and notes come with the Starter plan and up. Upgrade to have the AI find the best moments and write the notes.');
        }
        if (! Text::available()) {
            return $this->fail('AI highlights need setup: no AI key is configured on Meetly yet.');
        }

        return null;
    }

    /** A refusal the page shows with an Upgrade link (402). */
    private function upgrade(string $message): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => $message,
            'data' => ['upgradeUrl' => route('billing.index').'#plans'],
        ], 402);
    }

    // ------------------------------------------------------------------
    // Rows
    // ------------------------------------------------------------------

    private function own(Request $request, mixed $id): ?MeetRecording
    {
        return $id ? MeetRecording::active()->forUser($request->user()->id)->where('id', (int) $id)->first() : null;
    }

    private function ownOrFail(Request $request, int $id): MeetRecording
    {
        $rec = $this->own($request, $id);
        abort_unless($rec, 404);

        return $rec;
    }

    /** A ready video of the owner's library, else null. */
    private function ownVideo(int $userId, mixed $id): ?MeetMedia
    {
        $media = $id ? MeetMedia::active()->forUser($userId)->where('id', (int) $id)->where('status', 'ready')->first() : null;

        return $media && $media->kind === 'video' ? $media : null;
    }

    /** Takes an own file out of the library for good; the bytes freed (0 when it was not there). */
    private function removeMedia(int $userId, int $id): int
    {
        $media = MeetMedia::active()->forUser($userId)->where('id', $id)->first();
        if (! $media) {
            return 0;
        }
        $bytes = (int) $media->sizeBytes;
        $media->removeFromLibrary();

        return $bytes;
    }

    private function video(MeetRecording $rec): ?MeetMedia
    {
        return $rec->mediaId ? MeetMedia::active()->where('id', $rec->mediaId)->where('status', 'ready')->first() : null;
    }

    /** The edited copy, while it is still a ready file in the owner's library. */
    private function editedVideo(MeetRecording $rec): ?MeetMedia
    {
        return $rec->editedMediaId
            ? MeetMedia::active()->forUser($rec->usersId)->where('id', $rec->editedMediaId)->where('status', 'ready')->first()
            : null;
    }

    /**
     * The plan's storage (bytes).
     *
     * @return array{used: int, cap: int, percent: int, usedLabel: string, capLabel: string}
     */
    private function storage(User $user): array
    {
        $used = $this->usage->storageUsedBytes($user);
        $cap = $this->usage->storageCapBytes($user);

        return [
            'used' => $used,
            'cap' => $cap,
            'percent' => $cap > 0 ? min(100, (int) round($used * 100 / $cap)) : 0,
            'usedLabel' => MediaStorage::humanBytes($used),
            'capLabel' => MediaStorage::humanBytes($cap),
        ];
    }

    /**
     * recording | uploading | local | ready | failed (what the library shows):
     * local is "not uploaded", saved only on the computer that recorded it.
     */
    public static function statusOf(MeetRecording $rec): string
    {
        return match ($rec->status) {
            'recording' => 'recording',
            'saving', 'uploading' => 'uploading',
            'local' => 'local',
            'failed' => 'failed',
            default => 'ready',
        };
    }

    /** The library rows, newest first. */
    private function rows(User $user): array
    {
        $recs = MeetRecording::active()->forUser($user->id)->with('room:id,title,code')
            ->withCount([
                'clips as clipCount' => fn ($q) => $q->where('delete_status', 'active'),
                'clips as savedCount' => fn ($q) => $q->where('delete_status', 'active')->whereNotNull('mediaId'),
            ])
            ->orderByDesc('id')->limit(500)->get();
        $ids = $recs->flatMap(fn (MeetRecording $r) => [$r->mediaId, $r->audioMediaId, $r->editedMediaId])->filter()->unique()->values();
        $media = $ids->isEmpty() ? collect() : MeetMedia::active()->forUser($user->id)->whereIn('id', $ids)
            ->get(['id', 'usersId', 'kind', 'status', 'sizeBytes', 'thumbPath', 'durationMs'])->keyBy('id');
        $clipBytes = DB::table('meet_clips')->join('meet_media', 'meet_media.id', '=', 'meet_clips.mediaId')
            ->where('meet_clips.usersId', $user->id)->where('meet_clips.delete_status', 'active')->where('meet_media.delete_status', 'active')
            ->groupBy('meet_clips.recordingId')->selectRaw('meet_clips.recordingId as rid, sum(meet_media.sizeBytes) as bytes')
            ->pluck('bytes', 'rid');

        return $recs->map(function (MeetRecording $r) use ($media, $clipBytes) {
            $video = $media->get($r->mediaId);
            $edited = $media->get($r->editedMediaId);
            $bytes = (int) ($video?->sizeBytes ?? 0) + (int) ($media->get($r->audioMediaId)?->sizeBytes ?? 0)
                + (int) ($edited?->sizeBytes ?? 0) + (int) ($clipBytes[$r->id] ?? 0);
            $at = $r->startedAt();
            $ms = max((int) $r->durationMs, (int) ($video?->durationMs ?? 0));

            return [
                'id' => $r->id,
                'title' => $r->title ?: 'Untitled recording',
                'status' => self::statusOf($r),
                'error' => in_array($r->status, ['failed', 'local'], true) ? $r->error : null,
                'date' => $at ? $at->format('M j, Y g:i A') : '',
                'ts' => $at ? $at->getTimestamp() : 0,
                'durationMs' => $ms,
                'duration' => $ms > 0 ? self::clock($ms / 1000) : '',
                'sizeBytes' => $bytes,
                'size' => $bytes > 0 ? MediaStorage::humanBytes($bytes) : '',
                'meeting' => $r->room?->title,
                'thumb' => $video && $video->thumbPath ? route('media.file', ['id' => $video->id, 'thumb' => 1]) : null,
                'transcript' => (string) ($r->transcriptStatus ?: 'none'),
                'transcriptSource' => $r->transcriptSource,
                'ai' => (string) ($r->aiStatus ?: 'none'),
                'summary' => (string) ($r->summaryStatus ?: 'none'),
                'clips' => (int) $r->clipCount,
                'saved' => (int) $r->savedCount,
                'edited' => (bool) $edited,
                'shared' => $r->isShared(),
                'url' => route('recordings.show', ['id' => $r->id]),
            ];
        })->values()->all();
    }

    /** "4:05", "1:02:03". */
    public static function clock(float $sec): string
    {
        $sec = (int) round($sec);

        return $sec >= 3600
            ? sprintf('%d:%02d:%02d', intdiv($sec, 3600), intdiv($sec % 3600, 60), $sec % 60)
            : sprintf('%d:%02d', intdiv($sec, 60), $sec % 60);
    }

    private function statuses(MeetRecording $r): array
    {
        return [
            'status' => $r->status,
            'transcriptStatus' => $r->transcriptStatus,
            'transcriptError' => $r->transcriptError,
            'aiStatus' => $r->aiStatus,
            'aiError' => $r->aiError,
            'summaryStatus' => $r->summaryStatus ?: 'none',
            'summaryError' => $r->summaryError,
        ];
    }

    private function shareInfo(MeetRecording $r): array
    {
        $url = $r->shareUrl();

        return [
            'isPublic' => $r->isShared(),
            'isIndexable' => $r->isShared() && (bool) $r->isIndexable,
            'publicUrl' => $url,
            'embed' => $url
                ? '<iframe src="'.e($url.'?embed=1').'" title="'.e($r->title).'" style="width:100%;aspect-ratio:16/9;border:0" allow="autoplay; fullscreen; picture-in-picture" allowfullscreen loading="lazy"></iframe>'
                : null,
        ];
    }

    /** The draft edit and the copy made from it, for the recording page and the editor. */
    private function editInfo(MeetRecording $rec): array
    {
        $copy = $this->editedVideo($rec);

        return [
            'edit' => MeetEdit::of($rec),
            'editedMedia' => $this->mediaRow($copy),
            'editedAt' => $copy && $rec->editedAt ? $rec->editedAt->timezone(config('app.timezone'))->format('M j, Y g:i A') : null,
            'episodeUsesEdit' => (bool) $rec->episodeUsesEdit && (bool) $copy,
        ];
    }

    private function clipRow(MeetClip $c, ?MeetMedia $file = null): array
    {
        if ($c->mediaId && ! $file) {
            $file = MeetMedia::active()->where('id', $c->mediaId)->where('status', 'ready')->first();
        }

        return [
            'id' => $c->id,
            'startSec' => (float) $c->startSec,
            'endSec' => (float) $c->endSec,
            'title' => $c->title,
            'hook' => $c->hook,
            'caption' => $c->caption,
            'hashtags' => $c->hashtags,
            'score' => $c->score,
            'reason' => $c->reason,
            'source' => $c->source,
            'status' => $c->status,
            'mediaId' => $file ? $file->id : null,
            'file' => $this->mediaRow($file),
        ];
    }

    private function mediaRow(?MeetMedia $m): ?array
    {
        if (! $m) {
            return null;
        }

        return [
            'id' => $m->id,
            'url' => $m->fileUrl(),
            'downloadUrl' => $m->downloadUrl(),
            'thumb' => $m->thumbUrl(),
            'name' => $m->name,
            'mime' => $m->mime,
            'sizeBytes' => (int) $m->sizeBytes,
            'width' => $m->width,
            'height' => $m->height,
            'durationMs' => (int) $m->durationMs,
        ];
    }

    private function routes(MeetRecording $rec): array
    {
        return [
            'data' => route('recordings.data', ['id' => $rec->id]),
            'action' => route('recordings.action', ['id' => $rec->id]),
            'clipSave' => route('recordings.clips.save', ['id' => $rec->id]),
            // the clip's id replaces the 0
            'clipAction' => route('recordings.clips.action', ['id' => $rec->id, 'clip' => 0]),
            'save' => route('recordings.edit.save', ['id' => $rec->id]),
            'edit' => route('recordings.edit', ['id' => $rec->id]),
            'back' => route('recordings.show', ['id' => $rec->id]),
            'list' => route('recordings.index'),
            'upgrade' => route('billing.index').'#plans',
        ];
    }

    /** What studio-core.js needs: the library's upload routes and Mediabunny. */
    private function studio(): array
    {
        return [
            'routes' => [
                'uploadStart' => route('media.upload.start'),
                'uploadChunk' => route('media.upload.chunk'),
                'uploadFinish' => route('media.upload.finish'),
                'uploadAbort' => route('media.upload.abort'),
            ],
            // plain links: the AAC encoder imports ./mediabunny.min.js itself,
            // and a second copy of Mediabunny (another ?v=) would not see the encoder it registers
            'mediabunnyUrl' => asset('studio-app/vendor/mediabunny.min.js'),
            'aacEncoderUrl' => asset('studio-app/vendor/mediabunny-aac-encoder.min.js'),
            // a fresh token when a long-open page gets a 419 (studio-core retries once)
            'csrfUrl' => route('meet.csrf'),
        ];
    }

    /** What the AI can do for this recording on the owner's plan, and whether it is set up. */
    private function aiInfo(MeetRecording $rec, User $user): array
    {
        $t = MeetPost::transcription($rec, $user);

        return [
            'configured' => $t['ai'],
            'transcribe' => MeetTranscriber::provider(),
            'text' => Text::available(),
            'aiClips' => MeetPost::aiClipsAllowed($user),
            'plan' => $user->currentPlan()['name'],
            'hasCaptions' => MeetTranscriber::captions($rec)->isNotEmpty(),
            'transcription' => ['needed' => $t['needed'], 'left' => $t['left'], 'cap' => $t['cap'], 'enough' => $t['enough']],
        ];
    }

    private function payload(MeetRecording $rec, User $user): array
    {
        $room = $rec->room;
        $video = $this->video($rec);
        $audio = $rec->audioMediaId ? MeetMedia::active()->where('id', $rec->audioMediaId)->where('status', 'ready')->first() : null;
        $speakers = $rec->json('speakers') ?: [];
        $clips = MeetClip::active()->where('recordingId', $rec->id)->orderBy('startSec')->get();
        $fileIds = $clips->pluck('mediaId')->filter()->values();
        $files = $fileIds->isEmpty() ? collect() : MeetMedia::active()->forUser($rec->usersId)->whereIn('id', $fileIds)->where('status', 'ready')->get()->keyBy('id');
        $at = $rec->startedAt();

        return array_merge([
            'recording' => array_merge([
                'id' => $rec->id,
                'title' => $rec->title ?: 'Untitled recording',
                'state' => self::statusOf($rec),
                'error' => $rec->error,
                'startedAtMs' => (int) $rec->startedAtMs,
                'durationMs' => (int) $rec->durationMs,
                'date' => $at ? $at->format('M j, Y g:i A') : '',
                'width' => $rec->width,
                'height' => $rec->height,
                'transcriptSource' => $rec->transcriptSource,
            ], $this->statuses($rec), $this->shareInfo($rec)),
            'video' => $this->mediaRow($video),
            'audio' => $this->mediaRow($audio),
            'speakers' => ['names' => (object) ((array) ($speakers['names'] ?? [])), 'track' => array_values((array) ($speakers['track'] ?? []))],
            'layout' => array_values((array) ($rec->json('layout') ?: [])),
            'transcript' => $rec->transcriptLines(),
            'notes' => $rec->json('notes'),
            'clips' => $clips->map(fn (MeetClip $c) => $this->clipRow($c, $files->get($c->mediaId)))->values()->all(),
            'room' => $room ? ['id' => $room->id, 'title' => $room->title, 'code' => $room->code, 'url' => $room->delete_status === 'active' ? route('room', ['code' => $room->code]) : null] : null,
            'links' => $this->routes($rec),
            'lengthSec' => MeetEdit::lengthOf($rec),
            'studio' => $this->studio(),
            'ai' => $this->aiInfo($rec, $user),
        ], $this->editInfo($rec));
    }
}
