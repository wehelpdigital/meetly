<?php

namespace App\Http\Controllers\Recordings;

use App\Http\Controllers\Concerns\JsonEnvelope;
use App\Http\Controllers\Controller;
use App\Models\MeetRecording;
use App\Services\Cloud\CloudSave;
use App\Support\SafeErrors;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Throwable;

/**
 * POST /recordings/{id}/cloud {step}: the host's browser sends one of their
 * recordings to their Google Drive or Dropbox (meet-cloud.js), from the
 * meeting room or the Recordings page. The video goes from the browser
 * straight to the provider; these steps only open and close the upload.
 *
 *   start   {bytes, name} → where to send it (Google: an upload address; Dropbox: a short write-only token and a path)
 *   token   Dropbox: a new token when the upload outlasted the last one
 *   done    Google {fileId}; Dropbox {id, path, size} → checked, saved with a link
 *   failed  {error} → the reason, shown on the Recordings page
 *
 * Every answer carries the recording's cloud state. Only the owner's own
 * recordings; anyone else's is a 404.
 */
class RecordingCloudController extends Controller
{
    use JsonEnvelope;

    public function __construct(private CloudSave $cloud) {}

    public function __invoke(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        $rec = MeetRecording::active()->forUser($user->id)->where('id', $id)->first();
        if (! $rec) {
            return $this->fail('That recording was not found.', 404);
        }
        $step = (string) $request->input('step');
        if ($step === 'failed') {
            return $this->failed($request, $rec);
        }
        if ($user->isSuspended()) {
            return $this->fail('Your account is on hold, so recordings can’t be sent right now.', 403);
        }
        $drive = $this->cloud->drive($user);
        if (! $drive) {
            return $this->fail('Connect Google Drive or Dropbox first, in Settings › Recordings.', 409);
        }
        $v = Validator::make($request->all(), [
            'bytes' => 'required_if:step,start|integer|min:1|max:'.CloudSave::MAX_BYTES,
            'name' => 'nullable|string|max:255',
            'fileId' => 'nullable|string|max:200',
            'id' => 'nullable|string|max:200',
            'path' => 'nullable|string|max:1000',
            'size' => 'nullable|integer|min:0',
        ], ['bytes.required_if' => 'How big is the file?']);
        if ($v->fails()) {
            return $this->fail($v->errors()->first());
        }

        try {
            return match ($step) {
                'start' => $this->ok($this->cloud->start($rec, $drive, (string) ($request->input('name') ?: $rec->title), (int) $request->input('bytes'), $this->origin($request))
                    + ['cloud' => CloudSave::state($rec->refresh())]),
                'token' => $this->ok($this->cloud->uploadToken($rec, $drive)),
                'done' => $this->ok(['cloud' => CloudSave::state($this->cloud->done($rec, $drive, $request->only(['fileId', 'id', 'path', 'size'])))], 'Saved to '.$drive->label().'.'),
                default => $this->fail('Unknown step.'),
            };
        } catch (Throwable $e) {
            // with the recording's state, so the page shows the reason
            return response()->json([
                'success' => false,
                'message' => SafeErrors::say($e, 'Saving to '.$drive->label().' did not work. Try again in a moment.'),
                'data' => ['cloud' => CloudSave::state($rec->refresh())],
            ], 422);
        }
    }

    private function failed(Request $request, MeetRecording $rec): JsonResponse
    {
        if ($rec->cloudStatus === 'uploading') {
            $this->cloud->failed($rec, (string) $request->input('error', ''));
        }

        return $this->ok(['cloud' => CloudSave::state($rec)]);
    }

    /** The page's own address (scheme, host, port): Google lets that page send the chunks. */
    private function origin(Request $request): string
    {
        $origin = (string) $request->headers->get('Origin');
        if ($origin !== '' && parse_url($origin, PHP_URL_HOST) === $request->getHost()) {
            return $origin;
        }
        $app = parse_url((string) config('app.url'));

        return ($app['scheme'] ?? 'https').'://'.($app['host'] ?? $request->getHost()).(isset($app['port']) ? ':'.$app['port'] : '');
    }
}
