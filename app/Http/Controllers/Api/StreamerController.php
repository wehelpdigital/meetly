<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\JsonEnvelope;
use App\Http\Controllers\Controller;
use App\Models\LiveStream;
use App\Models\StreamLicense;
use App\Services\Streaming\LiveStreams;
use App\Services\Streaming\StreamLicenses;
use App\Support\PaidFeatures;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * Meetly Streamer, the Windows app (resources/streamer), calling Meetly:
 *
 *   activate    {code, device_id, device_name, version} → {token, account}; the token is the Bearer of the rest
 *   ready       {ready, port, version}: Start or Stop was pressed → {origins}: the sites whose pages may use the app
 *   claim       {ticket} → {id, title, targets: [{id, name, server, key}]}: a live video to send
 *   report      {id, targets: [{id, status, error}], ended} → {stop}: how it is going; stop = it was ended elsewhere
 *   deactivate  this computer no longer uses the code
 *
 * A 401 tells the app to ask for the licence code again.
 */
class StreamerController extends Controller
{
    use JsonEnvelope;

    public function __construct(private StreamLicenses $licenses, private LiveStreams $streams) {}

    public function activate(Request $request): JsonResponse
    {
        $v = Validator::make($request->all(), [
            'code' => ['required', 'string', 'max:60'],
            'device_id' => ['required', 'string', 'max:64', 'alpha_num:ascii'],
            'device_name' => ['nullable', 'string', 'max:100'],
            'version' => ['nullable', 'string', 'max:20'],
        ]);
        if ($v->fails()) {
            return $this->fail($v->errors()->first());
        }
        $device = $v->validated();
        $done = $this->licenses->activate($device['code'], $device);
        if (! $done) {
            return $this->fail('That licence code isn’t right. Copy it again from Meetly, Settings › Live streaming.');
        }
        if ($no = $this->notAllowed($done['license'])) {
            $this->licenses->disconnect($done['license']);

            return $no;
        }

        return $this->ok(['token' => $done['token'], 'account' => (string) $done['license']->user->name], 'Connected.');
    }

    public function ready(Request $request): JsonResponse
    {
        $license = $this->license($request);
        if ($license instanceof JsonResponse) {
            return $license;
        }
        $v = Validator::make($request->all(), [
            'ready' => ['required', 'boolean'],
            'port' => ['required', 'integer', 'between:0,65535'],
            'version' => ['nullable', 'string', 'max:20'],
        ]);
        if ($v->fails()) {
            return $this->fail($v->errors()->first());
        }
        $on = $request->boolean('ready');
        if ($on && $no = $this->notAllowed($license)) {
            return $no;
        }
        $license->forceFill([
            'port' => $on ? $request->integer('port') : null,
            'ready_at' => $on ? now() : null,
            'app_version' => $request->input('version') ?? $license->app_version,
        ])->save();

        return $this->ok(['origins' => $this->origins($request)]);
    }

    public function claim(Request $request): JsonResponse
    {
        $license = $this->license($request);
        if ($license instanceof JsonResponse) {
            return $license;
        }
        if ($no = $this->notAllowed($license)) {
            return $no;
        }
        $stream = $this->streams->claim($license, (string) $request->string('ticket'));
        if (! $stream) {
            return $this->fail('That live video was already started or took too long to start. Press Go live again in the meeting.', 409);
        }

        return $this->ok([
            'id' => (string) $stream->id,
            'title' => (string) $stream->title,
            'targets' => collect($stream->targets)->where('status', '!=', 'failed')
                ->map(fn (array $t) => ['id' => $t['id'], 'name' => $t['name'], 'server' => $t['server'], 'key' => $t['key']])
                ->values()->all(),
        ]);
    }

    public function report(Request $request): JsonResponse
    {
        $license = $this->license($request);
        if ($license instanceof JsonResponse) {
            return $license;
        }
        $v = Validator::make($request->all(), [
            'id' => ['required', 'integer'],
            'targets' => ['present', 'array', 'max:20'],
            'targets.*.id' => ['required', 'string', 'max:30'],
            'targets.*.status' => ['required', 'string', 'max:20'],
            'targets.*.error' => ['nullable', 'string', 'max:1000'],
            'ended' => ['nullable', 'boolean'],
        ]);
        if ($v->fails()) {
            return $this->fail($v->errors()->first());
        }
        $stream = LiveStream::where('user_id', $license->user_id)->find($request->integer('id'));
        if (! $stream) {
            return $this->fail('That live video was not found.', 404);
        }
        $this->streams->report($stream, array_values($v->validated()['targets']), $request->boolean('ended'));

        return $this->ok(['stop' => ! $stream->isRunning()]);
    }

    public function deactivate(Request $request): JsonResponse
    {
        $license = $this->license($request);
        if ($license instanceof JsonResponse) {
            return $license;
        }
        $this->licenses->disconnect($license);

        return $this->ok(null, 'Signed out.');
    }

    // ------------------------------------------------------------------

    private function license(Request $request): StreamLicense|JsonResponse
    {
        return $this->licenses->byToken($request->bearerToken())
            ?? $this->fail('This computer is no longer connected to Meetly. Type your licence code again.', 401);
    }

    /** The plan ended or the account is on hold. */
    private function notAllowed(StreamLicense $license): ?JsonResponse
    {
        if ($license->user->isSuspended()) {
            return $this->fail('Your Meetly account is on hold, so you can’t go live right now.', 403);
        }

        return PaidFeatures::allows($license->user, 'liveStream') ? null
            : $this->fail('Going live on other platforms comes with the '.PaidFeatures::planName().' plan. Upgrade in Meetly, then try again.', 403);
    }

    /**
     * The sites whose pages may use the app: the one it called, and the site's own address
     * (an app made for an older address keeps working after a move).
     *
     * @return list<string>
     */
    private function origins(Request $request): array
    {
        $home = parse_url((string) config('app.url'));
        $origins = [$request->getSchemeAndHttpHost()];
        if (is_array($home) && isset($home['scheme'], $home['host'])) {
            $origins[] = $home['scheme'].'://'.$home['host'].(isset($home['port']) ? ':'.$home['port'] : '');
        }

        return array_values(array_unique($origins));
    }
}
