<?php

namespace App\Http\Controllers\Recordings;

use App\Http\Controllers\Concerns\JsonEnvelope;
use App\Http\Controllers\Controller;
use App\Services\Admin\AdminActor;
use App\Services\Mother\MotherAdmin;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * The video editor's "Schedule in DS AXIS", for LemonJuice admins only (2026-12-30, the user: "once i finish
 * editing a video i want a feature to schedule it to axis studio -> scheduler with the usual options that it
 * has so that i don't need to download stuff, and reupload it in studio just to post it"). The finished video
 * goes from the computer into DS AXIS Studio piece by piece through LemonJuice (which keeps none of it), then is
 * scheduled with the Scheduler's own save there, or left in Studio for its composer. DS AXIS does the work
 * (MotherAdmin::studio*); this passes the steps on as the signed-in admin.
 *
 *   step=accounts   whose Studio it goes into, the companies' connected accounts, the platforms
 *   step=start      {name, mime, size, coverMs?} → {uploadKey, chunkSize, media: {id}}
 *   step=piece      ?key&index, the chunk as the raw body (DS AXIS's chunk size)
 *   step=finish     {key, width?, height?, duration?, thumb?} → the video in Studio (composer: its link there)
 *   step=abort      {key}
 *   step=schedule   {mediaId, title?, caption?, when, scheduledAt?, targets: [{accountId, options?}]}
 */
class AxisStudioController extends Controller
{
    use JsonEnvelope;

    /** The biggest piece passed on (DS AXIS asks for 5 MiB; a little room). */
    private const MAX_PIECE = 6 * 1024 * 1024;

    public function __construct(private MotherAdmin $axis) {}

    public function __invoke(Request $request): JsonResponse
    {
        if (! $this->axis->configured()) {
            return $this->fail('LemonJuice is not linked to DS AXIS (MOTHER_API_TOKEN), so this is not available.', 503);
        }
        $v = Validator::make($request->all(), [
            'step' => 'required|in:accounts,start,piece,finish,abort,schedule',
            'name' => 'required_if:step,start|nullable|string|max:190',
            'mime' => 'required_if:step,start|nullable|string|max:100',
            'size' => 'required_if:step,start|nullable|integer|min:1',
            'coverMs' => 'nullable|integer|min:0|max:600000',
            'key' => 'required_if:step,piece,finish,abort|nullable|string|max:64',
            'index' => 'required_if:step,piece|nullable|integer|min:0|max:100000',
            'width' => 'nullable|integer|min:0|max:10000',
            'height' => 'nullable|integer|min:0|max:10000',
            'duration' => 'nullable|numeric|min:0|max:86400',
            'thumb' => 'nullable|string|max:2800000',
            'mediaId' => 'required_if:step,schedule|nullable|integer',
            'title' => 'nullable|string|max:150',
            'caption' => 'nullable|string|max:65000',
            'when' => 'required_if:step,schedule|nullable|in:now,later,draft,auto,autoday,priority',
            'scheduledAt' => 'nullable|string|max:40',
            'targets' => 'required_if:step,schedule|nullable|array|max:60',
            'targets.*.accountId' => 'required|integer',
            'targets.*.options' => 'nullable|array',
        ], [
            'targets.required_if' => 'Tick at least one account to post to.',
            'when.required_if' => 'Choose when it goes out.',
        ]);
        if ($v->fails()) {
            return $this->fail($v->errors()->first());
        }
        $user = $request->user();
        $by = AdminActor::fromRequest($request);

        $answer = match ((string) $request->input('step')) {
            'accounts' => $this->axis->studio((string) $user->email),
            'start' => $this->axis->studioStart([
                'email' => (string) $user->email,
                'name' => (string) $request->input('name'),
                'mime' => (string) $request->input('mime'),
                'size' => (int) $request->input('size'),
                'coverMs' => $request->filled('coverMs') ? (int) $request->input('coverMs') : null,
            ], $by),
            'piece' => $this->piece($request),
            'finish' => $this->axis->studioFinish(array_filter([
                'key' => (string) $request->input('key'),
                'width' => (int) $request->input('width') ?: null,
                'height' => (int) $request->input('height') ?: null,
                'duration' => (float) $request->input('duration') ?: null,
                'thumb' => $request->input('thumb'),
            ], fn ($value) => $value !== null && $value !== '')),
            'abort' => $this->axis->studioAbort((string) $request->input('key')),
            default => $this->axis->studioSchedule([
                'email' => (string) $user->email,
                'mediaId' => (int) $request->input('mediaId'),
                'title' => (string) $request->input('title', ''),
                'caption' => (string) $request->input('caption', ''),
                'when' => (string) $request->input('when'),
                'scheduledAt' => $request->input('scheduledAt'),
                'targets' => collect((array) $request->input('targets'))->map(fn ($t) => [
                    'accountId' => (int) $t['accountId'],
                    'options' => (array) ($t['options'] ?? []),
                ])->values()->all(),
            ], $by),
        };

        if (! $answer['ok']) {
            $status = in_array($answer['status'], [401, 404, 422, 503], true) ? $answer['status'] : 502;

            // DS AXIS's own words for what it refused (the Scheduler's checks); the link itself is LemonJuice's
            return $this->fail($answer['message'] !== '' ? $answer['message'] : 'DS AXIS did not answer. Try again in a moment.', $status === 401 ? 502 : $status);
        }

        return $this->ok($answer['data'], (string) (is_array($answer['data']) ? ($answer['data']['message'] ?? 'Done') : 'Done'));
    }

    /** @return array{ok: bool, status: int, data: array|null, message: string} */
    private function piece(Request $request): array
    {
        $bytes = (string) $request->getContent();
        if ($bytes === '' || strlen($bytes) > self::MAX_PIECE) {
            return ['ok' => false, 'status' => 422, 'data' => null, 'message' => 'That piece of the video is empty or too big.'];
        }

        return $this->axis->studioChunk((string) $request->input('key'), (int) $request->input('index'), $bytes);
    }
}
