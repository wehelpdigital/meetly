<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Models\StreamApp;
use App\Models\StreamDestination;
use App\Services\Meet\MeetRooms;
use App\Services\Streaming\LiveStreams;
use App\Services\Streaming\StreamLicenses;
use App\Support\SafeErrors;
use App\Support\StreamPlatforms;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Throwable;

/**
 * Settings › Live streaming (paid plans): the Windows app and its licence
 * code, and where the account can go live.
 *
 *   index                      the page, with the steps for Facebook and Google
 *   renewLicence               a new code (the computer using the old one is signed out)
 *   disconnectComputer         signs the computer out; the code stays
 *   saveApp / destroyApp       the account's own Facebook app or Google project (its Pages and
 *                              channels are disconnected when it changes or goes)
 *   connect / callback         the platform's sign-in, then its Pages or channel are added
 *   storeKey                   a server address and stream key, new or changed (destination_id)
 *   destroyDestination         removes a Page, channel or key from Meetly
 *
 * Saved secrets and keys are never shown again.
 */
class StreamingController extends Controller
{
    public function __construct(private StreamLicenses $licenses, private LiveStreams $streams) {}

    public function index(Request $request): View
    {
        $user = $request->user();
        $appFile = public_path((string) config('meetly.streaming.app_file'));

        return view('app.streaming', [
            'license' => $this->licenses->for($user),
            // so a host whose antivirus stopped the app can check their copy is ours (PowerShell's Get-FileHash shows it in capitals)
            'appFingerprint' => is_file($appFile) ? strtoupper((string) hash_file('sha256', $appFile)) : null,
            'apps' => StreamApp::where('user_id', $user->id)->get()->keyBy('platform'),
            'destinations' => StreamDestination::where('user_id', $user->id)->orderBy('kind')->orderBy('name')->get()->groupBy('platform'),
            'platforms' => StreamPlatforms::ALL,
        ]);
    }

    public function renewLicence(Request $request): RedirectResponse
    {
        if ($no = $this->locked($request)) {
            return $no;
        }
        $this->licenses->renew($request->user());

        return $this->back('app')->with('success', 'New licence code ready. Type it in LemonJuice Streamer.');
    }

    public function disconnectComputer(Request $request): RedirectResponse
    {
        $this->licenses->disconnect($this->licenses->for($request->user()));

        return $this->back('app')->with('success', 'That computer is signed out.');
    }

    public function saveApp(Request $request, string $platform): RedirectResponse
    {
        if ($no = $this->locked($request)) {
            return $no;
        }
        $user = $request->user();
        $app = StreamApp::where('user_id', $user->id)->where('platform', $platform)->first();
        $facebook = $platform === 'facebook';
        $data = $request->validateWithBag($platform, [
            $platform.'_client_id' => ['required', 'string', 'max:190', $facebook ? 'regex:/^\d{5,30}$/' : 'regex:/^[\w.\-]+\.apps\.googleusercontent\.com$/'],
            // left empty = the one saved before, as long as it is the same app
            $platform.'_client_secret' => [Rule::requiredIf(! $app || $app->client_id !== trim((string) $request->input($platform.'_client_id'))), 'nullable', 'string', 'max:255'],
            $platform.'_config_id' => ['nullable', 'string', 'regex:/^\d{5,30}$/'],
        ], [
            $platform.'_client_id.regex' => $facebook ? 'The App ID is a long number. Copy it from App settings › Basic.' : 'The Client ID ends with .apps.googleusercontent.com. Copy it from Google Auth Platform › Clients.',
            $platform.'_config_id.regex' => 'The Configuration ID is a long number.',
        ], [
            $platform.'_client_id' => $facebook ? 'App ID' : 'Client ID',
            $platform.'_client_secret' => $facebook ? 'App secret' : 'Client secret',
        ]);

        $clientId = trim($data[$platform.'_client_id']);
        if ($app && $app->client_id !== $clientId) {
            $this->disconnectAccounts($user->id, $platform); // their access belongs to the old app
        }
        StreamApp::updateOrCreate(['user_id' => $user->id, 'platform' => $platform], array_filter([
            'client_id' => $clientId,
            'client_secret' => isset($data[$platform.'_client_secret']) ? trim($data[$platform.'_client_secret']) : null,
        ]) + ['config_id' => $facebook ? ($data['facebook_config_id'] ?? null) : null]);

        return redirect()->route('streaming.connect', $platform);
    }

    public function destroyApp(Request $request, string $platform): RedirectResponse
    {
        StreamApp::where('user_id', $request->user()->id)->where('platform', $platform)->delete();
        $this->disconnectAccounts($request->user()->id, $platform);

        return $this->back($platform)->with('success', StreamPlatforms::name($platform).' is disconnected.');
    }

    public function connect(Request $request, string $platform): RedirectResponse
    {
        if ($no = $this->locked($request)) {
            return $no;
        }
        $app = StreamApp::where('user_id', $request->user()->id)->where('platform', $platform)->first();
        if (! $app) {
            return $this->back($platform)->with('error', 'Fill in the details of your app first.');
        }
        $state = Str::random(40);
        $request->session()->put('streaming.state.'.$platform, $state);

        return redirect()->away($this->streams->platform($platform)->connectUrl($app, route('streaming.callback', $platform), $state, $request->boolean('videos')));
    }

    public function callback(Request $request, string $platform): RedirectResponse
    {
        $name = StreamPlatforms::name($platform);
        $state = $request->session()->pull('streaming.state.'.$platform);
        $app = StreamApp::where('user_id', $request->user()->id)->where('platform', $platform)->first();
        if (! is_string($state) || ! is_string($request->query('state')) || ! hash_equals($state, $request->query('state')) || ! $app) {
            return $this->back($platform)->with('error', 'That sign-in took too long or was started elsewhere. Press Connect again.');
        }
        if ($no = $this->locked($request)) {
            return $no;
        }
        $code = $request->query('code');
        if (! is_string($code) || $code === '') {
            return $this->back($platform)->with('error', $name.' was not connected: it needs your permission to go live for you.');
        }
        if (StreamDestination::where('user_id', $request->user()->id)->count() >= StreamDestination::MAX_PER_ACCOUNT) {
            return $this->back($platform)->with('error', $this->tooMany());
        }
        try {
            $names = $this->streams->platform($platform)->connect($request->user(), $app, $code, route('streaming.callback', $platform));
        } catch (Throwable $e) {
            return $this->back($platform)->with('error', SafeErrors::say($e, $name.' could not be connected. Try again in a moment.'));
        }

        return $this->back($platform)->with('success', 'Connected: '.Str::limit(implode(', ', $names), 150).'.');
    }

    public function storeKey(Request $request): RedirectResponse
    {
        if ($no = $this->locked($request)) {
            return $no;
        }
        $platform = (string) $request->input('platform');
        abort_unless(isset(StreamPlatforms::ALL[$platform]), 404);
        $user = $request->user();
        $saved = $request->filled('destination_id')
            ? StreamDestination::where('user_id', $user->id)->where('platform', $platform)->where('kind', 'key')->findOrFail($request->integer('destination_id'))
            : null;
        $data = $request->validateWithBag($platform.'_key', [
            $platform.'_name' => ['required', 'string', 'max:80'],
            $platform.'_server' => [$platform === 'tiktok' ? 'nullable' : 'required', 'string', 'max:500', function (string $attribute, mixed $value, Closure $fail) {
                if (! StreamPlatforms::isServerUrl(trim((string) $value))) {
                    $fail('The server address starts with rtmp:// or rtmps://.');
                }
            }],
            // TikTok's key is new for every LIVE: it is pasted in the meeting
            $platform.'_key' => [$saved || $platform === 'tiktok' ? 'nullable' : 'required', 'string', 'max:1000'],
        ], [], [
            $platform.'_name' => 'name',
            $platform.'_server' => 'server address',
            $platform.'_key' => 'stream key',
        ]);
        if (! $saved && StreamDestination::where('user_id', $user->id)->count() >= StreamDestination::MAX_PER_ACCOUNT) {
            return $this->back($platform)->with('error', $this->tooMany());
        }

        $row = $saved ?? new StreamDestination(['user_id' => $user->id, 'platform' => $platform, 'kind' => 'key']);
        $row->fill([
            'name' => MeetRooms::clean($data[$platform.'_name'], 80) ?: StreamPlatforms::name($platform),
            'server_url' => isset($data[$platform.'_server']) ? trim($data[$platform.'_server']) : null,
            'last_error' => null,
        ]);
        if (! empty($data[$platform.'_key'])) {
            $row->stream_key = trim($data[$platform.'_key']);
        }
        $row->save();

        return $this->back($platform)->with('success', 'Saved. You can go live on it from your next meeting.');
    }

    public function destroyDestination(Request $request, int $destination): RedirectResponse
    {
        $row = StreamDestination::where('user_id', $request->user()->id)->findOrFail($destination);
        $row->delete();

        return $this->back($row->platform)->with('success', '“'.$row->name.'” was removed from LemonJuice.');
    }

    // ------------------------------------------------------------------

    private function locked(Request $request): ?RedirectResponse
    {
        return $request->user()->isSuspended()
            ? redirect()->route('streaming.index')->with('error', 'Your account is on hold, so you can’t change live streaming right now.') : null;
    }

    private function back(string $section): RedirectResponse
    {
        return redirect()->to(route('streaming.index').'#'.$section);
    }

    private function tooMany(): string
    {
        return 'You can keep '.StreamDestination::MAX_PER_ACCOUNT.' places to go live. Remove one you no longer use first.';
    }

    private function disconnectAccounts(int $userId, string $platform): void
    {
        StreamDestination::where('user_id', $userId)->where('platform', $platform)->where('kind', 'account')->delete();
    }
}
