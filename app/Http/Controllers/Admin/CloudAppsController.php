<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\CloudApp;
use App\Models\CloudDrive;
use App\Services\Admin\AdminActor;
use App\Services\Admin\AdminAudit;
use App\Services\Cloud\CloudSave;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Admin › Cloud saving: Meetly's own Google project and Dropbox app, through
 * which customers save their recordings to their Google Drive or Dropbox. Set
 * up once, with the steps on the page. A secret is never shown again.
 *
 *   index    both providers: the steps, the address to paste, the details saved, how many accounts use it
 *   update   the Client ID / App key and secret (a new app disconnects the accounts of the old one)
 *   destroy  switches a provider off: its connections go too (and Google sign-in with it)
 *   signIn   the Google project also signs people in ("Sign in with Google"), once its second address is added
 */
class CloudAppsController extends Controller
{
    public function __construct(private AdminAudit $audit) {}

    public function index(): View
    {
        return view('admin.cloud', [
            'apps' => CloudSave::apps(),
            'connected' => CloudDrive::query()->selectRaw('provider, count(*) as total')->groupBy('provider')->pluck('total', 'provider'),
        ]);
    }

    public function update(Request $request, string $provider): RedirectResponse
    {
        $app = CloudApp::for($provider);
        $google = $provider === 'google';
        $id = $provider.'_client_id';
        $secret = $provider.'_client_secret';
        $data = $request->validateWithBag($provider, [
            $id => ['required', 'string', 'max:190', $google ? 'regex:/^[\w.\-]+\.apps\.googleusercontent\.com$/' : 'regex:/^[A-Za-z0-9]{8,40}$/'],
            // left empty = the one saved before, as long as it is the same app
            $secret => [Rule::requiredIf(! $app || $app->client_id !== trim((string) $request->input($id))), 'nullable', 'string', 'max:255'],
        ], [
            $id.'.regex' => $google
                ? 'The Client ID ends with .apps.googleusercontent.com. Copy it from Google Auth Platform › Clients.'
                : 'The App key is letters and numbers. Copy it from your app’s Settings tab in Dropbox.',
        ], [
            $id => $google ? 'Client ID' : 'App key',
            $secret => $google ? 'Client secret' : 'App secret',
        ]);

        $clientId = trim($data[$id]);
        $dropped = $app && $app->client_id !== $clientId
            ? CloudDrive::where('provider', $provider)->delete() // their access belongs to the old app
            : 0;
        CloudApp::updateOrCreate(['provider' => $provider], array_filter([
            'client_id' => $clientId,
            'client_secret' => isset($data[$secret]) ? trim($data[$secret]) : null,
        ]));
        $this->audit->record(AdminActor::fromRequest($request), 'cloud-app.saved', null, ['provider' => $provider, 'clientId' => $clientId, 'disconnected' => $dropped]);

        return $this->back($provider)->with('success', CloudSave::name($provider).' is ready: customers can connect it in Settings › Recordings.'
            .($dropped ? ' '.$dropped.' '.($dropped === 1 ? 'account was' : 'accounts were').' connected through the old app and must connect again.' : ''));
    }

    public function destroy(Request $request, string $provider): RedirectResponse
    {
        $dropped = CloudDrive::where('provider', $provider)->delete();
        CloudApp::where('provider', $provider)->delete();
        $this->audit->record(AdminActor::fromRequest($request), 'cloud-app.removed', null, ['provider' => $provider, 'disconnected' => $dropped]);

        return $this->back($provider)->with('success', 'Saving to '.CloudSave::name($provider).' is switched off'.($dropped ? ' and '.$dropped.' '.($dropped === 1 ? 'account was' : 'accounts were').' disconnected' : '').'.');
    }

    public function signIn(Request $request): RedirectResponse
    {
        $app = CloudApp::for('google');
        if (! $app) {
            return $this->back('google')->with('error', 'Set up the Google project first.');
        }
        $on = $request->boolean('sign_in');
        $app->forceFill(['sign_in' => $on])->save();
        $this->audit->record(AdminActor::fromRequest($request), 'cloud-app.sign-in', null, ['on' => $on]);

        return redirect()->to(route('admin.cloud.index').'#google-sign-in')->with('success', $on
            ? 'Sign in with Google is on: the log-in and sign-up pages show it.'
            : 'Sign in with Google is off. People who used it can still use their e-mail and password, or reset it.');
    }

    private function back(string $provider): RedirectResponse
    {
        return redirect()->to(route('admin.cloud.index').'#'.$provider);
    }
}
