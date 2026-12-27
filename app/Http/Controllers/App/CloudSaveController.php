<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Models\CloudDrive;
use App\Services\Cloud\CloudSave;
use App\Support\SafeErrors;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Throwable;

/**
 * Settings › Recordings: the Google Drive or Dropbox the account's recordings
 * are saved to, on every plan. It is a tab of the settings page.
 *
 *   index               the settings page with that tab open: connected or not, and how it works
 *   connect / callback  the provider's sign-in (cloud.callback is the address an admin pastes into
 *                       Google and Dropbox: never change it)
 *   update              auto-save on or off
 *   destroy             disconnects (Meetly's access ends; the files there stay)
 */
class CloudSaveController extends Controller
{
    public function __construct(private CloudSave $cloud) {}

    public function index(Request $request, SettingsController $settings): View
    {
        return $settings->page($request, $this->cloud, 'recordings');
    }

    public function connect(Request $request, string $provider): RedirectResponse
    {
        if ($no = $this->locked($request)) {
            return $no;
        }
        $app = CloudSave::apps()[$provider] ?? null;
        if (! $app) {
            return $this->back()->with('error', 'Saving to '.CloudSave::name($provider).' is not available yet.');
        }
        $state = Str::random(40);
        $request->session()->put('cloud.state.'.$provider, $state);

        return redirect()->away($this->cloud->provider($provider)->connectUrl($app, route('cloud.callback', $provider), $state));
    }

    public function callback(Request $request, string $provider): RedirectResponse
    {
        $name = CloudSave::name($provider);
        $state = $request->session()->pull('cloud.state.'.$provider);
        if (! is_string($state) || ! is_string($request->query('state')) || ! hash_equals($state, $request->query('state'))) {
            return $this->back()->with('error', 'That sign-in took too long or was started elsewhere. Press Connect again.');
        }
        if ($no = $this->locked($request)) {
            return $no;
        }
        $code = $request->query('code');
        if (! is_string($code) || $code === '') {
            return $this->back()->with('error', $name.' was not connected: LemonJuice needs your permission to save your recordings there.');
        }
        try {
            $drive = $this->cloud->connect($request->user(), $provider, $code, route('cloud.callback', $provider));
        } catch (Throwable $e) {
            return $this->back()->with('error', SafeErrors::say($e, $name.' could not be connected. Try again in a moment.'));
        }

        return $this->back()->with('success', 'Connected '.$name.' ('.$drive->account().'). '.($drive->auto_save ? 'Your next recordings are saved there too.' : 'Switch on saving below.'));
    }

    public function update(Request $request): RedirectResponse
    {
        $drive = $this->cloud->drive($request->user());
        if (! $drive) {
            return $this->back()->with('error', 'Connect Google Drive or Dropbox first.');
        }
        $drive->forceFill(['auto_save' => $request->boolean('auto_save')])->save();

        return $this->back()->with('success', $drive->auto_save
            ? 'New recordings are saved to '.$drive->label().' too.'
            : 'New recordings stay on your computer only. You can still send one to '.$drive->label().' from Recordings.');
    }

    public function destroy(Request $request): RedirectResponse
    {
        $drive = CloudDrive::where('user_id', $request->user()->id)->first();
        if ($drive) {
            $this->cloud->disconnect($drive);
        }

        return $this->back()->with('success', ($drive ? $drive->label().' is disconnected. ' : '').'Recordings are still saved on your computer, and what is already in your Drive or Dropbox stays there.');
    }

    // ------------------------------------------------------------------

    private function locked(Request $request): ?RedirectResponse
    {
        return $request->user()->isSuspended()
            ? $this->back()->with('error', 'Your account is on hold, so you can’t connect a Drive or Dropbox right now.') : null;
    }

    private function back(): RedirectResponse
    {
        return redirect()->route('cloud.index');
    }
}
