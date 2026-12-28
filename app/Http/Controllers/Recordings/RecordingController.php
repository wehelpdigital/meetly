<?php

namespace App\Http\Controllers\Recordings;

use App\Http\Controllers\Concerns\JsonEnvelope;
use App\Http\Controllers\Controller;
use App\Models\MeetClip;
use App\Models\MeetMedia;
use App\Models\MeetRecording;
use App\Models\User;
use App\Services\Cloud\CloudSave;
use App\Services\Media\MediaStorage;
use App\Services\Meet\RecordedWebinars;
use App\Services\Usage\UsageMeter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * A meeting's recordings after the meeting. Recordings are saved on the
 * host's computer, in the folder chosen there, and never uploaded
 * (public/meet-app/js/meet-recorder.js): these pages keep the list of them, so
 * the host can tell which file is which.
 *
 *   index  every recording as a card or a row (title, meeting, date, length,
 *          where it is), search and sort in the page
 *   show   one recording: what it is and where, rename, delete; one uploaded
 *          before recordings stayed on the computer can still be downloaded
 *          while its file is in the library. With a Google Drive or Dropbox
 *          connected, its copy there (or Send, picking the file on the
 *          computer: RecordingCloudController)
 *
 * A recording whose file is found on this computer can be put online
 * (OnlineVideoController): it is uploaded into the library, counted toward
 * the storage, and gets a link anyone can watch it at. The Recordings page
 * lists those videos (Online), with their links, embed code and Delete.
 *
 * Every row is the signed-in user's own; anyone else's is a 404.
 */
class RecordingController extends Controller
{
    use JsonEnvelope;

    public function __construct(private CloudSave $cloud) {}

    public function index(Request $request, UsageMeter $usage): View
    {
        $user = $request->user();

        return view('recordings.index', [
            'rows' => $this->rows($user->id),
            'drive' => $this->cloud->drive($user),
            'cloudOffered' => CloudSave::offered(),
            // the videos put online (OnlineVideoController), and room for more
            'online' => MeetMedia::active()->forUser($user->id)->online()->ready()->where('kind', 'video')
                ->orderByDesc('id')->limit(200)->get()->map(fn (MeetMedia $m) => $m->toOnline())->values()->all(),
            'putOnline' => self::putOnline($user, $usage),
        ]);
    }

    /**
     * What a page that puts a video online needs: where to upload it, room left, where to add more.
     *
     * @return array{used: int, cap: int, store: string, destroy: string, storageUrl: string, routes: array<string, string>, csrfUrl: string}
     */
    public static function putOnline(User $user, UsageMeter $usage): array
    {
        return [
            'used' => $usage->storageUsedBytes($user),
            'cap' => $usage->storageCapBytes($user),
            'store' => route('videos.store'),
            'destroy' => route('videos.destroy', ['id' => '__ID__']),
            'storageUrl' => route('billing.index').'#storage',
            'routes' => [
                'uploadStart' => route('media.upload.start'),
                'uploadChunk' => route('media.upload.chunk'),
                'uploadFinish' => route('media.upload.finish'),
                'uploadAbort' => route('media.upload.abort'),
            ],
            'csrfUrl' => route('meet.csrf'),
        ];
    }

    /** JSON: the list's rows (the page refreshes them while a recording is still being made). */
    public function list(Request $request): JsonResponse
    {
        return $this->ok(['rows' => $this->rows($request->user()->id)]);
    }

    public function show(Request $request, int $id, UsageMeter $usage): View
    {
        $rec = $this->own($request, $id);
        abort_unless($rec, 404);

        $drive = $this->cloud->drive($request->user());

        return view('recordings.show', ['rec' => $rec, 'config' => $this->payload($rec) + [
            // where Send puts it (null: nothing connected), and where to connect one
            'drive' => $drive ? ['provider' => $drive->provider, 'name' => $drive->label(), 'account' => $drive->account()] : null,
            'cloudOffered' => CloudSave::offered(),
            'cloudSettingsUrl' => route('cloud.index'),
            // Put online: its copy online already (null: none), and where to upload it
            'online' => $this->onlineCopy($rec)?->toOnline(),
            'putOnline' => self::putOnline($request->user(), $usage),
        ]]);
    }

    /** JSON: what the recording page shows (it refreshes while the recording is still being made). */
    public function data(Request $request, int $id): JsonResponse
    {
        $rec = $this->own($request, $id);
        if (! $rec) {
            return $this->fail('That recording was not found.', 404);
        }

        return $this->ok($this->payload($rec));
    }

    /** {action: rename (title) | delete} */
    public function action(Request $request, int $id): JsonResponse
    {
        $rec = $this->own($request, $id);
        if (! $rec) {
            return $this->fail('That recording was not found.', 404);
        }

        return match ((string) $request->input('action')) {
            'rename' => $this->rename($rec, $request),
            'delete' => $this->destroy($rec),
            default => $this->fail('Unknown action.'),
        };
    }

    // ------------------------------------------------------------------
    // Actions
    // ------------------------------------------------------------------

    private function rename(MeetRecording $rec, Request $request): JsonResponse
    {
        $title = trim((string) $request->input('title'));
        if ($title === '' || mb_strlen($title) > 150) {
            return $this->fail('Give the recording a title of up to 150 characters.');
        }
        $rec->forceFill(['title' => $title])->save();

        return $this->ok(['title' => $title], 'Renamed');
    }

    /**
     * Deletes the recording from the list (the row is soft-deleted). The file
     * on the host's computer stays where it is. Files an older recording put
     * in the library (its video, audio copy, edited copy, clips) are removed,
     * so the plan's storage frees at once.
     */
    private function destroy(MeetRecording $rec): JsonResponse
    {
        $clipFiles = MeetClip::active()->where('recordingId', $rec->id)->pluck('mediaId');
        $ids = collect([$rec->mediaId, $rec->audioMediaId, $rec->editedMediaId])->merge($clipFiles)->filter()->unique();
        foreach (MeetMedia::active()->forUser($rec->usersId)->whereIn('id', $ids->all())->get() as $media) {
            if ($webinar = RecordedWebinars::usedBy($media)) {
                return $this->fail(RecordedWebinars::usedByMessage($webinar), 409);
            }
        }
        $freed = 0;
        foreach ($ids as $mediaId) {
            $media = MeetMedia::active()->forUser($rec->usersId)->where('id', (int) $mediaId)->first();
            if ($media) {
                $freed += (int) $media->sizeBytes;
                $media->removeFromLibrary();
            }
        }
        MeetClip::active()->where('recordingId', $rec->id)->update(['delete_status' => 'deleted']);
        $rec->forceFill(['delete_status' => 'deleted', 'isPublic' => false, 'isIndexable' => false])->save();

        return $this->ok([
            'redirect' => route('recordings.index'),
            'freedBytes' => $freed,
        ], 'Recording deleted'.($freed > 0 ? ' ('.MediaStorage::humanBytes($freed).' freed)' : ''));
    }

    // ------------------------------------------------------------------
    // Rows
    // ------------------------------------------------------------------

    /** The copy of this recording its owner put online, if there is one. */
    private function onlineCopy(MeetRecording $rec): ?MeetMedia
    {
        return MeetMedia::active()->forUser($rec->usersId)->online()->ready()->where('kind', 'video')->orderByDesc('id')->get()
            ->first(fn (MeetMedia $m) => (int) ($m->meta['recordingId'] ?? 0) === (int) $rec->id);
    }

    private function own(Request $request, mixed $id): ?MeetRecording
    {
        return $id ? MeetRecording::active()->forUser($request->user()->id)->where('id', (int) $id)->first() : null;
    }

    /** An older recording's video, while it is still a ready file in the owner's library. */
    private function video(MeetRecording $rec): ?MeetMedia
    {
        return $rec->mediaId
            ? MeetMedia::active()->forUser($rec->usersId)->where('id', $rec->mediaId)->where('status', 'ready')->first()
            : null;
    }

    /**
     * recording | saving | local | uploaded | failed: local is saved on the
     * computer that recorded it; uploaded is one from before recordings stayed
     * there.
     */
    public static function statusOf(MeetRecording $rec): string
    {
        return match ($rec->status) {
            'recording' => 'recording',
            'saving', 'uploading' => 'saving',
            'local' => 'local',
            'failed' => 'failed',
            default => 'uploaded',
        };
    }

    /**
     * The list's rows, newest first.
     *
     * @return list<array{id: int, title: string, status: string, error: ?string, date: string, ts: int, durationMs: int, duration: string, meeting: ?string, cloud: ?array<string, mixed>, url: string, edit: ?string, convert: ?string}>
     */
    private function rows(int $userId): array
    {
        return MeetRecording::active()->forUser($userId)->with('room:id,title,code')
            ->orderByDesc('id')->limit(500)->get()
            ->map(function (MeetRecording $r) {
                $at = $r->startedAt();
                $ms = (int) $r->durationMs;

                return [
                    'id' => $r->id,
                    'title' => $r->title ?: 'Untitled recording',
                    'status' => self::statusOf($r),
                    'error' => in_array($r->status, ['failed', 'local'], true) ? $r->error : null,
                    'date' => $at ? $at->format('M j, Y g:i A') : '',
                    'ts' => $at ? $at->getTimestamp() : 0,
                    'durationMs' => $ms,
                    'duration' => $ms > 0 ? self::clock($ms / 1000) : '',
                    'meeting' => $r->room?->title,
                    'cloud' => CloudSave::state($r),
                    'url' => route('recordings.show', ['id' => $r->id]),
                    'edit' => $r->status === 'local' ? route('recordings.edit', ['id' => $r->id]) : null,
                    // Make smaller: the video converter, which looks for its file on this computer
                    'convert' => $r->status === 'local' ? route('converter', ['recording' => $r->id]) : null,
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

    /**
     * What the recording page shows.
     *
     * @return array{id: int, title: string, state: string, error: ?string, date: string, ts: int, durationMs: int, duration: string, width: ?int, height: ?int, room: ?array{title: string, url: ?string}, download: ?array{url: string, size: string}, cloud: ?array<string, mixed>, routes: array{data: string, action: string, list: string, cloud: string, edit: string}}
     */
    private function payload(MeetRecording $rec): array
    {
        $room = $rec->room;
        $video = $this->video($rec);
        $at = $rec->startedAt();
        $ms = (int) $rec->durationMs;

        return [
            'id' => $rec->id,
            'title' => $rec->title ?: 'Untitled recording',
            'state' => self::statusOf($rec),
            'error' => $rec->error,
            'date' => $at ? $at->format('M j, Y g:i A') : '',
            // what finds its file on this computer (meet-rec-files.js): when it started, how long it is
            'ts' => $at ? $at->getTimestamp() : 0,
            'durationMs' => $ms,
            'duration' => $ms > 0 ? self::clock($ms / 1000) : '',
            'width' => $rec->width,
            'height' => $rec->height,
            'room' => $room ? ['title' => $room->title, 'url' => $room->delete_status === 'active' ? route('room', ['code' => $room->code]) : null] : null,
            'download' => $video ? ['url' => $video->downloadUrl(), 'size' => MediaStorage::humanBytes((int) $video->sizeBytes)] : null,
            'cloud' => CloudSave::state($rec),
            'routes' => [
                'data' => route('recordings.data', ['id' => $rec->id]),
                'action' => route('recordings.action', ['id' => $rec->id]),
                'list' => route('recordings.index'),
                'cloud' => route('recordings.cloud', ['id' => $rec->id]),
                'edit' => route('recordings.edit', ['id' => $rec->id]),
                'convert' => route('converter', ['recording' => $rec->id]),
            ],
        ];
    }
}
