<?php

namespace App\Http\Controllers\Media;

use App\Http\Controllers\Concerns\JsonEnvelope;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Meet\MeetCollabController;
use App\Models\MeetMedia;
use App\Models\MeetUpload;
use App\Services\Media\MediaStorage;
use App\Services\Media\MediaUploads;
use App\Services\Media\UploadRefused;
use App\Services\Meet\MeetSlides;
use App\Services\Meet\RecordedWebinars;
use App\Services\Usage\UsageMeter;
use App\Support\SafeErrors;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * The library's files (port of DS AXIS's StudioMediaController): chunked
 * uploads in (meeting recordings, their audio copies, edited copies, clips),
 * files out (always through this app, Range-aware), and the signed public link.
 * Uploads count against the plan's storage. Kind "document" is a presentation
 * as a PDF (App\Services\Meet\MeetSlides).
 *
 * The meeting / recording JavaScript calls these through Studio.upload():
 * routes uploadStart, uploadChunk, uploadFinish, uploadAbort.
 */
class MediaController extends Controller
{
    use JsonEnvelope;

    /** What each kind may be, by MIME type (never SVG or HTML: these are served back inline). */
    private const MIMES = [
        'video' => ['video/mp4', 'video/webm', 'video/quicktime', 'video/x-matroska', 'video/x-m4v'],
        'image' => ['image/jpeg', 'image/png', 'image/webp', 'image/gif'],
        'audio' => ['audio/mpeg', 'audio/mp3', 'audio/mp4', 'audio/x-m4a', 'audio/aac', 'audio/wav', 'audio/x-wav', 'audio/wave', 'audio/ogg', 'audio/webm', 'audio/flac', 'audio/x-flac', 'audio/opus', 'video/webm', 'application/ogg'],
        // a presentation, as a PDF (MeetSlides; PowerPoint and Keynote decks are exported to PDF first)
        'document' => ['application/pdf'],
    ];

    private const EXTS = [
        'video/mp4' => 'mp4', 'video/webm' => 'webm', 'video/quicktime' => 'mov', 'video/x-matroska' => 'mkv', 'video/x-m4v' => 'm4v',
        'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif',
        'audio/mpeg' => 'mp3', 'audio/mp3' => 'mp3', 'audio/mp4' => 'm4a', 'audio/x-m4a' => 'm4a', 'audio/aac' => 'aac', 'audio/wav' => 'wav',
        'audio/x-wav' => 'wav', 'audio/wave' => 'wav', 'audio/ogg' => 'ogg', 'audio/webm' => 'webm', 'audio/flac' => 'flac', 'audio/x-flac' => 'flac',
        'audio/opus' => 'opus', 'application/ogg' => 'ogg', 'application/pdf' => 'pdf',
    ];

    /** The most one file may be (bytes), by kind. */
    private const MAX = [
        'video' => 8 * 1024 * 1024 * 1024,
        'audio' => 1024 * 1024 * 1024,
        'image' => 15 * 1024 * 1024,
        'document' => MeetSlides::MAX_BYTES,
    ];

    public function __construct(private UsageMeter $usage) {}

    public function start(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'kind' => 'required|in:video,image,audio,document',
            'name' => 'required|string|max:190',
            'mime' => 'required|string|max:100',
            'size' => 'required|integer|min:1',
            'source' => 'required|in:record,upload,export,clip,edit,brand,meet,sound',
            'meta' => 'nullable|array',
        ], ['size.min' => 'The file is empty.']);
        if ($validator->fails()) {
            return $this->fail($validator->errors()->first());
        }

        $user = $request->user();
        $kind = (string) $request->input('kind');
        $size = (int) $request->input('size');
        $mime = strtolower(trim(explode(';', (string) $request->input('mime'))[0]));
        if ($request->input('source') === 'sound' && $kind !== 'audio') {
            return $this->fail('Only a sound can be saved to My sounds.');
        }
        $what = match ($kind) {
            'image' => 'picture',
            'document' => 'presentation',
            default => $kind,
        };
        if (! in_array($mime, self::MIMES[$kind], true)) {
            return $this->fail($kind === 'document'
                ? 'A presentation is uploaded as a PDF. PowerPoint: File › Export › PDF. Keynote: File › Export To › PDF.'
                : 'This kind of file cannot be used as a '.$what.' ('.$mime.').');
        }
        if ($size > self::MAX[$kind]) {
            return $this->fail('That file is too big: the most a '.$what.' can be is '.MediaStorage::humanBytes(self::MAX[$kind]).'.');
        }
        if (! $this->usage->canStore($user, $size)) {
            return $this->fail('Your library is full ('.MediaStorage::humanBytes($this->usage->storageCapBytes($user)).' on the '.$user->currentPlan()['name'].' plan). Delete old recordings, or add more storage under Billing, to save this one.', 413);
        }

        $meta = array_intersect_key((array) $request->input('meta', []), array_flip(['roomId', 'recordingId', 'mode']));
        $meta['originalName'] = mb_substr((string) $request->input('name'), 0, 190);

        $media = MeetMedia::create([
            'usersId' => $user->id,
            'kind' => $kind,
            'source' => $request->input('source'),
            'name' => mb_substr((string) $request->input('name'), 0, 190),
            'mime' => $mime,
            'sizeBytes' => $size,
            'status' => 'uploading',
            'meta' => $meta,
            'delete_status' => 'active',
        ]);

        try {
            $upload = MediaUploads::begin($media, $size, self::EXTS[$mime] ?? 'bin');
        } catch (Throwable $e) {
            $media->update(['status' => 'failed', 'delete_status' => 'deleted']);

            return $this->fail(SafeErrors::say($e, 'The upload could not be started (a storage problem, now in our log). Try again in a moment.'), 500);
        }

        return $this->ok(['uploadKey' => $upload->uploadKey, 'chunkSize' => $upload->chunkSize, 'media' => ['id' => $media->id]]);
    }

    /** One chunk, as the raw request body: ?key=&index= */
    public function chunk(Request $request): JsonResponse
    {
        $upload = $this->ownUpload($request, $request->query('key'));
        if (! $upload) {
            return $this->fail('That upload is not open any more. Start it again.', 404);
        }
        $index = (int) $request->query('index', -1);
        if ($index < 0 || $index >= $upload->totalParts()) {
            return $this->fail('That chunk number is out of range.');
        }

        try {
            $received = MediaUploads::chunk($upload, $index, (string) $request->getContent());
        } catch (UploadRefused $e) {
            return $this->refused($e);
        } catch (Throwable $e) {
            return SafeErrors::isOwn($e)
                ? $this->fail($e->getMessage())
                : $this->fail(SafeErrors::say($e, 'The chunk could not be stored. Trying again usually works.'), 503);
        }

        return $this->ok(['received' => $received]);
    }

    public function finish(Request $request): JsonResponse
    {
        $upload = $this->ownUpload($request, $request->input('key'));
        if (! $upload) {
            return $this->fail('That upload is not open any more. Start it again.', 404);
        }
        $fields = [];
        foreach (['width', 'height'] as $key) {
            $value = (int) $request->input($key);
            if ($value > 0 && $value <= 10000) {
                $fields[$key] = $value;
            }
        }
        $duration = (float) $request->input('duration');
        if ($duration > 0 && $duration < 86400) {
            $fields['durationMs'] = (int) round($duration * 1000);
        }

        try {
            $media = MediaUploads::finish($upload, $fields);
        } catch (UploadRefused $e) {
            return $this->refused($e);
        } catch (Throwable $e) {
            return SafeErrors::isOwn($e)
                ? $this->fail($e->getMessage())
                : $this->fail(SafeErrors::say($e, 'The file could not be completed in storage. Try the upload again.'), 503);
        }
        if ($thumb = MediaStorage::putDataUrl($request->user()->id, $request->input('thumb'))) {
            $media->forceFill(['thumbPath' => $thumb])->save();
        }

        return $this->ok($media->fresh()->toLibrary(), 'Uploaded');
    }

    public function abort(Request $request): JsonResponse
    {
        $upload = $this->ownUpload($request, $request->input('key'));
        if ($upload) {
            MediaUploads::abort($upload);
        }

        return $this->ok(null, 'Upload stopped');
    }

    /** ?id= (&thumb=1 for the thumbnail, &download=1 to save it) */
    public function file(Request $request): Response
    {
        $media = $this->ownMedia($request, $request->query('id'));
        abort_unless($media, 404);

        if ($request->boolean('thumb')) {
            abort_unless($media->thumbPath, 404);

            return $this->nosniff(MediaStorage::serve($request, $media->thumbPath, 'image/jpeg', null, 'private, max-age=86400'));
        }
        abort_unless($media->status === 'ready' && $media->path, 404);
        $mime = (string) ($media->mime ?: 'application/octet-stream');
        // A file a guest shared in the chat is never shown inline unless it's a plain, safe type.
        $untrusted = $media->source === 'chat' && ! in_array($mime, MeetCollabController::SAFE_MIMES, true);
        $download = $request->boolean('download') || $untrusted ? (pathinfo($media->name, PATHINFO_FILENAME).'.'.$media->extension()) : null;

        return $this->nosniff(MediaStorage::serve($request, $media->path, $untrusted ? 'application/octet-stream' : $mime, $download, 'private, max-age=86400'));
    }

    /** rename | delete */
    public function action(Request $request): JsonResponse
    {
        $media = $this->ownMedia($request, $request->input('id'));
        if (! $media) {
            return $this->fail('File not found.', 404);
        }
        $action = (string) $request->input('action');
        if ($action === 'rename') {
            $name = trim((string) $request->input('name'));
            if ($name === '' || mb_strlen($name) > 190) {
                return $this->fail('Give the file a name of up to 190 characters.');
            }
            $media->update(['name' => $name]);

            return $this->ok($media->toLibrary(), 'Renamed');
        }
        if ($action === 'delete') {
            if ($webinar = RecordedWebinars::usedBy($media)) {
                return $this->fail(RecordedWebinars::usedByMessage($webinar), 409);
            }
            $media->update(['delete_status' => 'deleted']);
            MediaStorage::delete($media->path);
            MediaStorage::delete($media->thumbPath);

            return $this->ok(null, 'Removed from your library');
        }

        return $this->fail('Unknown action.');
    }

    /**
     * Pictures by path (brand logos, avatars, thumbnails): ?p=media/... Paths
     * are unguessable (32 random characters), so the room's guests can load
     * the host's logo without signing in.
     */
    public function asset(Request $request): Response
    {
        $path = ltrim(str_replace('\\', '/', (string) $request->query('p')), '/');
        abort_unless(str_starts_with($path, 'media/') && ! str_contains($path, '..'), 404);
        $mime = match (strtolower(pathinfo($path, PATHINFO_EXTENSION))) {
            'jpg', 'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'webp' => 'image/webp',
            'gif' => 'image/gif',
            default => null,
        };
        abort_unless($mime, 404);

        return $this->nosniff(MediaStorage::serve($request, $path, $mime, null, 'public, max-age=604800'));
    }

    /** The signed link a share page or download uses (no login; the signature expires). */
    public function publicFile(Request $request, int $id, string $name): Response
    {
        $media = MeetMedia::active()->where('id', $id)->where('status', 'ready')->first();
        abort_unless($media && $media->path, 404);

        return $this->nosniff(MediaStorage::serve($request, $media->path, (string) ($media->mime ?: 'application/octet-stream'), null, 'public, max-age=3600'));
    }

    private function ownMedia(Request $request, mixed $id): ?MeetMedia
    {
        return $id ? MeetMedia::active()->forUser($request->user()->id)->where('id', (int) $id)->first() : null;
    }

    private function ownUpload(Request $request, mixed $key): ?MeetUpload
    {
        if (! is_string($key) || $key === '') {
            return null;
        }

        return MeetUpload::active()->forUser($request->user()->id)->where('uploadKey', $key)->where('status', 'open')->first();
    }

    /** A chunk or a finish refused, with what the browser should do next (UploadRefused). */
    private function refused(UploadRefused $e): JsonResponse
    {
        return response()->json(['success' => false, 'message' => $e->getMessage()] + $e->hints(), $e->status);
    }

    private function nosniff(Response $response): Response
    {
        $response->headers->set('X-Content-Type-Options', 'nosniff');

        return $response;
    }
}
