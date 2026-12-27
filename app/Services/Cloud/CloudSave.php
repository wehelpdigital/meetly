<?php

namespace App\Services\Cloud;

use App\Models\CloudApp;
use App\Models\CloudDrive;
use App\Models\MeetRecording;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Throwable;

/**
 * Recordings saved to the host's own Google Drive or Dropbox, on every plan.
 * The recording is saved on the host's computer first; then the host's
 * browser sends that file straight to the provider (meet-cloud.js): Meetly
 * opens the upload and checks the result, and never holds the video.
 *
 *   connect / disconnect   one place per account; connecting another replaces it
 *   start                  opens the upload of one recording (cloudStatus uploading)
 *   uploadToken            Dropbox: a new short write-only token when the last one ran out mid-upload
 *   done / failed          what came of it (saved, with a link; or failed, with the reason)
 *   startEdited, editedToken, editedDone
 *                          the same for a video made in the video editor: that one is not a recording on the
 *                          list, so its upload is only remembered (in the cache) until it has arrived
 *
 * Saving is offered only for providers an admin has set up (CloudApp, /admin/cloud).
 */
final class CloudSave
{
    /** @var array<string, string> */
    public const PROVIDERS = ['google' => 'Google Drive', 'dropbox' => 'Dropbox'];

    /** Google's folder for the recordings (Dropbox keeps them in the app's own folder). */
    public const FOLDER = 'LemonJuice recordings';

    public const MAX_BYTES = 100 * 1024 * 1024 * 1024;

    public function __construct(private GoogleDrive $google, private Dropbox $dropbox) {}

    public function provider(string $key): CloudProvider
    {
        return match ($key) {
            'google' => $this->google,
            'dropbox' => $this->dropbox,
            default => throw new RuntimeException('Recordings can be saved to Google Drive or Dropbox.'),
        };
    }

    public static function name(string $provider): string
    {
        return self::PROVIDERS[$provider] ?? $provider;
    }

    /**
     * The providers an admin has set up, by key, in the order of PROVIDERS.
     *
     * @return array<string, CloudApp>
     */
    public static function apps(): array
    {
        $apps = CloudApp::whereIn('provider', array_keys(self::PROVIDERS))->get()->keyBy('provider');

        return array_filter(array_map(fn (string $key) => $apps->get($key), array_combine(array_keys(self::PROVIDERS), array_keys(self::PROVIDERS))));
    }

    /** Can people save recordings to a Drive or Dropbox at all (for the website's texts)? */
    public static function offered(): bool
    {
        try {
            return CloudApp::whereIn('provider', array_keys(self::PROVIDERS))->exists();
        } catch (Throwable) {
            return false;
        }
    }

    /** The account's Drive or Dropbox, while Meetly's app it was connected through is still the one set up. */
    public function drive(User $user): ?CloudDrive
    {
        $drive = CloudDrive::where('user_id', $user->id)->first();
        if (! $drive) {
            return null;
        }

        return $this->appFor($drive) ? $drive : null;
    }

    /**
     * What the meeting room needs to send the host's recordings (null: nothing connected).
     *
     * @return array{provider: string, name: string, account: string, auto: bool, url: string, settingsUrl: string}|null
     */
    public function forRoom(User $user): ?array
    {
        $drive = $this->drive($user);

        return $drive ? [
            'provider' => $drive->provider,
            'name' => $drive->label(),
            'account' => $drive->account(),
            'auto' => (bool) $drive->auto_save,
            'url' => route('recordings.cloud', ['id' => '__ID__']),
            'settingsUrl' => route('cloud.index'),
        ] : null;
    }

    public function connect(User $user, string $provider, string $code, string $redirect): CloudDrive
    {
        $app = CloudApp::for($provider);
        if (! $app) {
            throw new RuntimeException('Saving to '.self::name($provider).' is not available right now.');
        }
        $got = $this->provider($provider)->connect($app, $code, $redirect);

        $before = CloudDrive::where('user_id', $user->id)->first();
        // another place (or another account there): Meetly's access to the old one ends. The same Google account
        // connected again keeps its grant, which revoking the old token would end too.
        if ($before && ($before->provider !== $provider || mb_strtolower((string) $before->account_email) !== mb_strtolower((string) $got['email']))) {
            $this->revoke($before);
        }

        $drive = $before ?? new CloudDrive(['user_id' => $user->id, 'auto_save' => true]);
        $drive->forceFill([
            'provider' => $provider,
            'client_id' => $app->client_id,
            'access_token' => $got['access_token'],
            'refresh_token' => $got['refresh_token'],
            'token_expires_at' => now()->addSeconds($got['expires_in']),
            'account_name' => $got['name'],
            'account_email' => $got['email'],
            'folder_id' => $got['folder_id'],
            'last_error' => null,
        ])->save();

        return $drive;
    }

    public function disconnect(CloudDrive $drive): void
    {
        $this->revoke($drive);
        $drive->delete();
    }

    /**
     * Opens the upload of one recording's file.
     *
     * @return array<string, mixed> what the browser needs (see CloudProvider::startUpload), with the file's name there
     */
    public function start(MeetRecording $rec, CloudDrive $drive, string $name, int $bytes, string $origin): array
    {
        $app = $this->uploadable($drive, $bytes);
        $file = self::fileName($name);
        try {
            $upload = $this->open($drive, $app, $file, $bytes, $origin);
        } catch (RuntimeException $e) {
            $this->failed($rec, $e->getMessage(), $drive->provider, $file);

            throw $e;
        }
        $rec->forceFill([
            'cloudProvider' => $drive->provider,
            'cloudStatus' => 'uploading',
            'cloudFile' => $file,
            'cloudBytes' => $bytes,
            'cloudUrl' => null,
            'cloudError' => null,
            'cloudSavedAt' => null,
        ])->save();

        return $upload;
    }

    /**
     * Dropbox: a fresh write-only token for an upload that outlasted the last one.
     *
     * @return array{token: string, expiresIn: int}
     */
    public function uploadToken(MeetRecording $rec, CloudDrive $drive): array
    {
        if ($drive->provider !== 'dropbox' || $rec->cloudStatus !== 'uploading' || $rec->cloudProvider !== 'dropbox') {
            throw new RuntimeException('Start sending the recording first.');
        }

        return $this->dropbox->uploadToken($drive, $this->appOrFail($drive));
    }

    /** @param  array<string, mixed>  $reported  what the provider told the browser when the last piece arrived */
    public function done(MeetRecording $rec, CloudDrive $drive, array $reported): MeetRecording
    {
        if ($rec->cloudStatus !== 'uploading' || $rec->cloudProvider !== $drive->provider) {
            throw new RuntimeException('Start sending the recording first.');
        }
        try {
            $got = $this->provider($drive->provider)->check($drive, $this->appOrFail($drive), $reported, (int) $rec->cloudBytes);
        } catch (RuntimeException $e) {
            $this->failed($rec, $e->getMessage());

            throw $e;
        }
        $rec->forceFill([
            'cloudStatus' => 'saved',
            'cloudFile' => $got['name'] !== '' ? mb_substr($got['name'], 0, 255) : $rec->cloudFile,
            'cloudUrl' => mb_substr($got['url'], 0, 500),
            'cloudError' => null,
            'cloudSavedAt' => now(),
        ])->save();
        $drive->forceFill(['last_saved_at' => now(), 'last_error' => null])->save();

        return $rec;
    }

    /**
     * Opens the upload of a video made in the video editor.
     *
     * @param  string  $upload  the page's own id of this upload
     * @return array<string, mixed> as start()
     */
    public function startEdited(CloudDrive $drive, string $upload, string $name, int $bytes, string $origin): array
    {
        $app = $this->uploadable($drive, $bytes);
        $started = $this->open($drive, $app, self::fileName($name), $bytes, $origin);
        Cache::put(self::editedKey($drive, $upload), ['provider' => $drive->provider, 'bytes' => $bytes, 'file' => $started['file']], now()->addDays(2));

        return $started;
    }

    /** @return array{token: string, expiresIn: int} */
    public function editedToken(CloudDrive $drive, string $upload): array
    {
        if ($drive->provider !== 'dropbox' || ! $this->edited($drive, $upload)) {
            throw new RuntimeException('Start sending the video first.');
        }

        return $this->dropbox->uploadToken($drive, $this->appOrFail($drive));
    }

    /**
     * @param  array<string, mixed>  $reported  what the provider told the browser when the last piece arrived
     * @return array{provider: string, name: string, status: string, file: string, url: string}
     */
    public function editedDone(CloudDrive $drive, string $upload, array $reported): array
    {
        $sent = $this->edited($drive, $upload) ?? throw new RuntimeException('Start sending the video first.');
        $got = $this->provider($drive->provider)->check($drive, $this->appOrFail($drive), $reported, (int) $sent['bytes']);
        Cache::forget(self::editedKey($drive, $upload));
        $drive->forceFill(['last_saved_at' => now(), 'last_error' => null])->save();

        return [
            'provider' => $drive->provider,
            'name' => $drive->label(),
            'status' => 'saved',
            'file' => $got['name'] !== '' ? $got['name'] : $sent['file'],
            'url' => $got['url'],
        ];
    }

    /** The upload did not finish (the reason is for the host). */
    public function failed(MeetRecording $rec, string $error, ?string $provider = null, ?string $file = null): void
    {
        $rec->forceFill(array_filter([
            'cloudProvider' => $provider,
            'cloudFile' => $file,
        ]) + [
            'cloudStatus' => 'failed',
            'cloudError' => mb_substr(trim($error) ?: 'It did not finish.', 0, 500),
        ])->save();
    }

    /**
     * Where a recording's copy is, for the Recordings pages (null: never sent).
     *
     * @return array{provider: string, name: string, status: string, file: ?string, url: ?string, error: ?string, savedAt: ?string}|null
     */
    public static function state(MeetRecording $rec): ?array
    {
        if (! $rec->cloudStatus || ! isset(self::PROVIDERS[(string) $rec->cloudProvider])) {
            return null;
        }

        return [
            'provider' => (string) $rec->cloudProvider,
            'name' => self::name((string) $rec->cloudProvider),
            'status' => (string) $rec->cloudStatus,
            'file' => $rec->cloudFile,
            'url' => $rec->cloudStatus === 'saved' ? $rec->cloudUrl : null,
            'error' => $rec->cloudStatus === 'failed' ? $rec->cloudError : null,
            'savedAt' => $rec->cloudSavedAt ? (string) $rec->cloudSavedAt->timezone(config('app.timezone'))->format('M j, Y g:i A') : null,
        ];
    }

    /** A name the Drive or Dropbox takes: no slashes or other characters they refuse, ending in .mp4 (or .webm). */
    public static function fileName(string $name): string
    {
        $name = (string) preg_replace('/[\x00-\x1F\x7F\/\\\\:*?"<>|]+/u', ' ', $name);
        $ext = preg_match('/\.(mp4|webm)$/i', trim($name), $m) ? strtolower($m[1]) : 'mp4';
        $base = (string) preg_replace('/\.(mp4|webm)$/i', '', trim($name));
        $base = trim((string) preg_replace('/\s+/u', ' ', $base), ' .');

        return (mb_substr($base, 0, 150) ?: 'LemonJuice recording').'.'.$ext;
    }

    /** Meetly's app for an upload of so many bytes, or why it can't be sent. */
    private function uploadable(CloudDrive $drive, int $bytes): CloudApp
    {
        if ($bytes < 1 || $bytes > self::MAX_BYTES) {
            throw new RuntimeException('That file can’t be sent: it is empty or bigger than 100 GB.');
        }

        return $this->appOrFail($drive);
    }

    /** @return array<string, mixed> what the browser needs to send the file, with its name there */
    private function open(CloudDrive $drive, CloudApp $app, string $file, int $bytes, string $origin): array
    {
        try {
            $upload = $this->provider($drive->provider)->startUpload($drive, $app, $file, self::mime($file), $bytes, $origin);
        } catch (RuntimeException $e) {
            $drive->forceFill(['last_error' => mb_substr($e->getMessage(), 0, 500)])->save();

            throw $e;
        }

        return $upload + ['provider' => $drive->provider, 'name' => $drive->label(), 'file' => $file];
    }

    private static function editedKey(CloudDrive $drive, string $upload): string
    {
        return 'cloud-edited:'.$drive->user_id.':'.$upload;
    }

    /** @return array{provider: string, bytes: int, file: string}|null an edited video being sent to this Drive or Dropbox */
    private function edited(CloudDrive $drive, string $upload): ?array
    {
        $sent = Cache::get(self::editedKey($drive, $upload));

        return is_array($sent) && $sent['provider'] === $drive->provider ? $sent : null;
    }

    private static function mime(string $file): string
    {
        return str_ends_with($file, '.webm') ? 'video/webm' : 'video/mp4';
    }

    /** Meetly's app the Drive or Dropbox was connected through, while it is still the one set up. */
    private function appFor(CloudDrive $drive): ?CloudApp
    {
        $app = CloudApp::for($drive->provider);

        return $app && $app->client_id === $drive->client_id ? $app : null;
    }

    private function appOrFail(CloudDrive $drive): CloudApp
    {
        return $this->appFor($drive) ?? throw new RuntimeException('Saving to '.$drive->label().' is not available right now. Connect it again in Settings › Recordings.');
    }

    private function revoke(CloudDrive $drive): void
    {
        $app = $this->appFor($drive);
        if ($app) {
            $this->provider($drive->provider)->revoke($drive, $app);
        }
    }
}
