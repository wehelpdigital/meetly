<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Jobs\SyncClientToAxis;
use App\Services\Account\AccountDeletion;
use App\Services\Account\GoogleSignIn;
use App\Services\Account\TwoFactor;
use App\Services\Ai\AiConnection;
use App\Services\Ai\AiCredits;
use App\Services\Ai\AiRouter;
use App\Services\Cloud\CloudSave;
use App\Services\Media\MediaStorage;
use App\Support\BannedWords;
use App\Support\JoinBrand;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\View\View;

/**
 * Profile, password, security (two-step sign-in and Google: SecurityController makes the changes), the brand
 * (the Live Studio's in the meeting room and the join, registration and booking pages': App\Support\JoinBrand),
 * where recordings are saved (Google Drive or Dropbox: CloudSaveController does the connecting), the banned words of every
 * room's chat (App\Support\BannedWords), how the AI features run (App\Services\Ai\AiConnection: AI credits, their own
 * key or the AI on their computer, paid plans only), and deleting the account.
 */
class SettingsController extends Controller
{
    public function index(Request $request, CloudSave $cloud): View
    {
        return $this->page($request, $cloud, 'profile');
    }

    /** The settings page with one of its tabs open (profile, password, security, brand, chat, ai, recordings, delete). */
    public function page(Request $request, CloudSave $cloud, string $tab): View
    {
        return view('app.settings', [
            'ai' => AiConnection::forView($request->user()),
            'aiCredits' => app(AiCredits::class)->summary($request->user()),
            'user' => $request->user(),
            'brand' => $request->user()->brandSettings(),
            'drive' => $cloud->drive($request->user()),
            'apps' => CloudSave::apps(),
            'bannedWords' => BannedWords::forUser($request->user()),
            'bannedStarter' => $request->user()->chat_banned_words === null,
            'tab' => $tab,
            'security' => $this->security($request),
        ]);
    }

    /**
     * What Settings › Security shows. A new authenticator key waits in the session until its code is typed.
     *
     * @return array{appOn: bool, emailOn: bool, emailAvailable: bool, emailWaiting: bool, recoveryLeft: int, secret: ?string, qr: ?string, googleOn: bool, googleLinked: bool}
     */
    private function security(Request $request): array
    {
        $user = $request->user();
        $appOn = $user->two_factor_confirmed_at !== null;
        $secret = null;
        if (! $appOn) {
            $secret = (string) $request->session()->get(SecurityController::SETUP_SECRET, '');
            if ($secret === '') {
                $secret = TwoFactor::newSecret();
                $request->session()->put(SecurityController::SETUP_SECRET, $secret);
            }
        }

        return [
            'appOn' => $appOn,
            'emailOn' => $user->two_factor_email_at !== null,
            'emailAvailable' => TwoFactor::emailAvailable(),
            'emailWaiting' => TwoFactor::emailCodeWaiting($user, 'setup'),
            'recoveryLeft' => TwoFactor::recoveryCodesLeft($user),
            'secret' => $secret,
            'qr' => $secret ? TwoFactor::qrSvg($user, $secret) : null,
            'googleOn' => GoogleSignIn::available(),
            'googleLinked' => $user->google_id !== null,
        ];
    }

    public function profile(Request $request): RedirectResponse
    {
        $user = $request->user();
        $data = $request->validateWithBag('profile', [
            'name' => ['required', 'string', 'max:80'],
            'email' => ['required', 'string', 'lowercase', 'email:rfc', 'max:190', Rule::unique('users', 'email')->ignore($user->id)],
            'phone' => ['nullable', 'string', 'max:30', 'regex:/^[0-9+\-\s()]*$/'],
            'avatar' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:4096'],
            'remove_avatar' => ['nullable', 'boolean'],
        ]);

        $fill = ['name' => trim($data['name']), 'email' => $data['email'], 'phone' => $data['phone'] ?? null];
        if ($data['email'] !== $user->email && config('meetly.verify_email')) {
            $fill['email_verified_at'] = null;
        }

        if ($request->hasFile('avatar')) {
            $file = $request->file('avatar');
            $path = MediaStorage::newPath($user->id, $file->extension() === 'jpeg' ? 'jpg' : $file->extension(), 'avatars');
            MediaStorage::putBytes($path, (string) file_get_contents($file->getRealPath()), $file->getMimeType());
            MediaStorage::delete($user->avatar_path);
            $fill['avatar_path'] = $path;
        } elseif ($request->boolean('remove_avatar')) {
            MediaStorage::delete($user->avatar_path);
            $fill['avatar_path'] = null;
        }

        $user->forceFill($fill)->save();
        if (! $user->hasVerifiedEmail()) {
            $user->sendEmailVerificationNotification();
        }
        SyncClientToAxis::dispatch($user->id);

        return redirect()->route('settings.index')->with('success', 'Profile saved.');
    }

    public function password(Request $request): RedirectResponse
    {
        $first = (bool) $request->user()->password_unset; // made with Google: no password to type yet
        $data = $request->validateWithBag('password', array_filter([
            'current_password' => $first ? null : ['required', 'current_password'],
            'password' => ['required', 'confirmed', Password::min(8)],
        ]), ['current_password.current_password' => 'That is not your current password.']);

        $request->user()->forceFill(['password' => $data['password'], 'password_unset' => false])->save();

        return redirect()->to(route('settings.index').'#password')->with('success', $first ? 'Password set. You can sign in with Google or with your e-mail and password.' : 'Password changed.');
    }

    public function brand(Request $request): RedirectResponse
    {
        $user = $request->user();
        $data = $request->validateWithBag('brand', [
            'brand_name' => ['nullable', 'string', 'max:60'],
            'tagline' => ['nullable', 'string', 'max:80'],
            'primary' => ['required', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'accent' => ['required', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'logo' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:4096'],
            'remove_logo' => ['nullable', 'boolean'],
            'theme' => ['nullable', Rule::in(array_merge(array_keys(JoinBrand::THEMES), ['custom']))],
            'page_style' => ['nullable', Rule::in(array_keys(JoinBrand::STYLES))],
            'join_pages' => ['nullable', 'boolean'],
            'goodbye' => ['nullable', Rule::in(array_merge(array_keys(JoinBrand::GOODBYE_ICONS), ['logo']))],
        ]);

        $brand = $user->brandSettings();
        $brand['theme'] = $data['theme'] ?? 'custom';
        $brand['pageStyle'] = $data['page_style'] ?? $brand['pageStyle'];
        $brand['joinPages'] = $request->boolean('join_pages');
        $brand['goodbye'] = $data['goodbye'] ?? $brand['goodbye'];
        $brand['name'] = $data['brand_name'] ?: $user->name;
        $brand['tagline'] = $data['tagline'] ?? null;
        $brand['primary'] = strtoupper($data['primary']);
        $brand['accent'] = strtoupper($data['accent']);

        if ($request->hasFile('logo')) {
            $file = $request->file('logo');
            $path = MediaStorage::newPath($user->id, $file->extension() === 'jpeg' ? 'jpg' : $file->extension(), 'brand');
            MediaStorage::putBytes($path, (string) file_get_contents($file->getRealPath()), $file->getMimeType());
            MediaStorage::delete($brand['logoPath'] ?? null);
            $brand['logoPath'] = $path;
        } elseif ($request->boolean('remove_logo')) {
            MediaStorage::delete($brand['logoPath'] ?? null);
            $brand['logoPath'] = null;
        }

        $user->forceFill(['brand' => $brand])->save();

        return redirect()->to(route('settings.index').'#brand')->with('success', 'Brand saved. Your next meeting and your guest pages use it.');
    }

    /**
     * The banned words of every room's chat and live comments: the owner's own list (empty: none), or back to
     * Meetly's starter list.
     */
    public function chat(Request $request): RedirectResponse
    {
        $data = $request->validateWithBag('chat', [
            'banned_words' => ['nullable', 'string', 'max:20000'],
            'reset' => ['nullable', 'boolean'],
        ], ['banned_words.max' => 'That is too long: keep it to '.BannedWords::MAX.' words or phrases.']);
        $user = $request->user();
        $back = redirect()->to(route('settings.index').'#chat');

        if ($request->boolean('reset')) {
            $user->forceFill(['chat_banned_words' => null])->save();

            return $back->with('success', 'Back to LemonJuice’s starter list of banned words.');
        }

        $typed = array_filter(array_map('trim', preg_split('/[\r\n,]+/u', (string) ($data['banned_words'] ?? '')) ?: []));
        $words = BannedWords::parse($data['banned_words'] ?? '');
        $user->forceFill(['chat_banned_words' => $words])->save();
        $left = count(array_unique(array_map('mb_strtolower', $typed))) - count($words);

        return $back->with('success', ($words ? 'Banned words saved ('.count($words).').' : 'No banned words now: the chat shows everything.')
            .($left > 0 ? ' '.$left.' left out: longer than '.BannedWords::LENGTH.' letters, or over '.BannedWords::MAX.' in all.' : ''));
    }

    /**
     * Settings › AI: how the AI features run. A new key is tried with its provider before it is saved; an empty one keeps
     * the key saved before. forget: the saved key is removed.
     */
    public function ai(Request $request, AiRouter $router): RedirectResponse
    {
        $user = $request->user();
        $back = redirect()->to(route('settings.index').'#ai');
        if ($user->hasNoLimits()) {
            return $back->with('success', 'Admins always use LemonJuice’s own AI.');
        }
        if (! $user->currentPlan()['aiClips']) {
            return $back->with('error', 'The AI features come with a paid plan.');
        }
        if ($request->boolean('forget')) {
            AiConnection::forgetKey($user);

            return $back->with('success', 'Your AI key is removed.');
        }
        $data = $request->validateWithBag('ai', [
            'mode' => ['required', Rule::in(AiConnection::MODES)],
            'provider' => ['required_if:mode,'.AiConnection::OWN, 'nullable', Rule::in(array_keys(AiConnection::PROVIDERS))],
            'key' => ['nullable', 'string', 'min:20', 'max:300', 'regex:/^\S+$/'],
        ], [
            'mode.*' => 'Choose how the AI runs.',
            'provider.*' => 'Choose Claude or Gemini.',
            'key.min' => 'That key looks too short: copy the whole key.',
            'key.regex' => 'A key has no spaces: copy it again.',
        ]);
        $provider = $data['provider'] ?? null;
        $key = trim((string) ($data['key'] ?? ''));
        if ($data['mode'] === AiConnection::OWN) {
            $saved = AiConnection::ownKey($user);
            if ($key === '' && ($saved === null || $saved['provider'] !== $provider)) {
                return $back->withErrors(['key' => 'Paste your '.AiConnection::PROVIDERS[$provider].' key.'], 'ai')->withInput();
            }
            if ($key !== '' && ($why = $router->check((string) $provider, $key)) !== null) {
                return $back->withErrors(['key' => $why], 'ai')->withInput();
            }
        }
        AiConnection::save($user, $data['mode'], $provider, $key !== '' ? $key : null);

        return $back->with('success', match ($data['mode']) {
            AiConnection::OWN => 'Saved: the AI features use your own '.AiConnection::PROVIDERS[$provider].' key, and no AI credits.',
            AiConnection::LOCAL => 'Saved: the AI features use the AI on your computer, and no AI credits.',
            default => 'Saved: the AI features use LemonJuice’s AI and your AI credits.',
        });
    }

    public function destroy(Request $request, AccountDeletion $deletion): RedirectResponse
    {
        $request->validateWithBag('delete', array_filter([
            'password' => $request->user()->password_unset ? null : ['required', 'current_password'],
            'confirm' => ['required', 'in:DELETE'],
        ]), [
            'password.current_password' => 'That is not your password.',
            'confirm.in' => 'Type DELETE in capitals to confirm.',
        ]);

        $user = $request->user();

        Auth::guard('web')->logout();
        $deletion->delete($user, 'Deleted by the account owner on '.now()->toDateString());

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('home')->with('success', 'Your account and recordings were deleted.');
    }
}
