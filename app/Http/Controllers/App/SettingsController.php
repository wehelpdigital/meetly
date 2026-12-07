<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Jobs\SyncClientToAxis;
use App\Models\MeetMedia;
use App\Models\MeetRecording;
use App\Models\MeetRoom;
use App\Services\Media\MediaStorage;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\View\View;

/** Profile, password, the studio brand used in the meeting room, and deleting the account. */
class SettingsController extends Controller
{
    public function index(Request $request): View
    {
        return view('app.settings', ['user' => $request->user(), 'brand' => $request->user()->brandSettings()]);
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
        $data = $request->validateWithBag('password', [
            'current_password' => ['required', 'current_password'],
            'password' => ['required', 'confirmed', Password::min(8)],
        ], ['current_password.current_password' => 'That is not your current password.']);

        $request->user()->forceFill(['password' => $data['password']])->save();

        return redirect()->to(route('settings.index').'#password')->with('success', 'Password changed.');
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
        ]);

        $brand = $user->brandSettings();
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

        return redirect()->to(route('settings.index').'#brand')->with('success', 'Studio brand saved. Your next meeting uses it.');
    }

    public function destroy(Request $request): RedirectResponse
    {
        $request->validateWithBag('delete', [
            'password' => ['required', 'current_password'],
            'confirm' => ['required', 'in:DELETE'],
        ], [
            'password.current_password' => 'That is not your password.',
            'confirm.in' => 'Type DELETE in capitals to confirm.',
        ]);

        $user = $request->user();

        MeetMedia::query()->where('usersId', $user->id)->get()->each(function (MeetMedia $media) {
            MediaStorage::delete($media->path);
            MediaStorage::delete($media->thumbPath);
        });
        MeetMedia::query()->where('usersId', $user->id)->update(['delete_status' => 'deleted']);
        MeetRecording::query()->where('usersId', $user->id)->update(['delete_status' => 'deleted']);
        MeetRoom::query()->where('usersId', $user->id)->update(['delete_status' => 'deleted']);
        MediaStorage::delete($user->avatar_path);

        Auth::guard('web')->logout();
        $user->forceFill([
            'name' => 'Deleted account',
            'email' => 'deleted+'.$user->id.'@meetly.invalid',
            'phone' => null,
            'avatar_path' => null,
            'brand' => null,
            'status' => 'suspended',
            'status_reason' => 'Deleted by the account owner on '.now()->toDateString(),
            'password' => Hash::make(bin2hex(random_bytes(16))),
        ])->save();
        SyncClientToAxis::dispatch($user->id);

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('home')->with('success', 'Your account and recordings were deleted.');
    }
}
