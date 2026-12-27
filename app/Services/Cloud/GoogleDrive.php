<?php

namespace App\Services\Cloud;

use App\Models\CloudApp;
use App\Models\CloudDrive;
use App\Services\Media\MediaStorage;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Google Drive, through Meetly's Google project. The only permission asked is
 * drive.file: Meetly sees and changes only the files it makes there (the
 * "Meetly recordings" folder and the recordings in it), nothing else in the
 * person's Drive.
 *
 *   connect      code → access + refresh token → who it is (about) → the folder
 *   startUpload  room left (storageQuota) → the folder, made again when it is gone → a resumable
 *                upload session, opened for the page's origin so the browser may send the chunks
 *   check        the file's size and its link (files.get)
 */
final class GoogleDrive implements CloudProvider
{
    public const SCOPE = 'https://www.googleapis.com/auth/drive.file';

    private const API = 'https://www.googleapis.com/drive/v3/';

    private const UPLOAD = 'https://www.googleapis.com/upload/drive/v3/files';

    private const FOLDER_TYPE = 'application/vnd.google-apps.folder';

    public function connectUrl(CloudApp $app, string $redirect, string $state): string
    {
        return 'https://accounts.google.com/o/oauth2/v2/auth?'.http_build_query([
            'client_id' => $app->client_id,
            'redirect_uri' => $redirect,
            'response_type' => 'code',
            'scope' => self::SCOPE,
            'access_type' => 'offline',   // a refresh token, so it keeps working
            'prompt' => 'select_account consent',
            'state' => $state,
        ]);
    }

    public function connect(CloudApp $app, string $code, string $redirect): array
    {
        $tokens = $this->token($app, ['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => $redirect]);
        if (empty($tokens['refresh_token'])) {
            throw new RuntimeException('Google did not give lasting access. Connect again and allow everything it asks.');
        }
        if (! in_array(self::SCOPE, explode(' ', (string) ($tokens['scope'] ?? self::SCOPE)), true)) {
            throw new RuntimeException('LemonJuice needs your permission to save files in your Google Drive. Connect again and tick that box.');
        }
        $token = (string) $tokens['access_token'];
        $user = (array) $this->call($token, 'GET', 'about', ['fields' => 'user(displayName,emailAddress)'])->json('user');

        return [
            'access_token' => $token,
            'refresh_token' => (string) $tokens['refresh_token'],
            'expires_in' => (int) ($tokens['expires_in'] ?? 3600),
            'name' => isset($user['displayName']) ? mb_substr((string) $user['displayName'], 0, 150) : null,
            'email' => isset($user['emailAddress']) ? mb_substr((string) $user['emailAddress'], 0, 190) : null,
            'folder_id' => $this->makeFolder($token),
        ];
    }

    public function startUpload(CloudDrive $drive, CloudApp $app, string $name, string $mime, int $bytes, string $origin): array
    {
        $token = $this->accessToken($drive, $app);

        $quota = (array) $this->call($token, 'GET', 'about', ['fields' => 'storageQuota'])->json('storageQuota');
        if (isset($quota['limit'])) {
            $free = (int) $quota['limit'] - (int) ($quota['usage'] ?? 0);
            if ($free < $bytes) {
                throw new RuntimeException('Your Google Drive has '.MediaStorage::humanBytes(max(0, $free)).' free and the recording is '.MediaStorage::humanBytes($bytes).'. Make room in your Drive, then send it again.');
            }
        }

        $response = $this->ask(fn () => $this->http()->withToken($token)
            ->withHeaders(['X-Upload-Content-Type' => $mime, 'X-Upload-Content-Length' => (string) $bytes, 'Origin' => $origin])
            ->post(self::UPLOAD.'?'.http_build_query(['uploadType' => 'resumable', 'fields' => 'id,name,size']), [
                'name' => $name,
                'mimeType' => $mime,
                'parents' => [$this->folder($drive, $token)],
            ]));
        $url = (string) $this->checked($response)->header('Location');
        if (! str_starts_with($url, self::UPLOAD.'?')) {
            throw new RuntimeException('Google Drive did not open the upload. Try again in a moment.');
        }

        return ['kind' => 'google', 'url' => $url];
    }

    public function check(CloudDrive $drive, CloudApp $app, array $reported, int $bytes): array
    {
        $id = (string) ($reported['fileId'] ?? '');
        if (! preg_match('/^[A-Za-z0-9_-]{10,200}$/', $id)) {
            throw new RuntimeException('Google Drive did not say which file it saved.');
        }
        $file = (array) $this->call($this->accessToken($drive, $app), 'GET', 'files/'.$id, ['fields' => 'id,name,size,webViewLink,trashed'])->json();
        if (! empty($file['trashed']) || (int) ($file['size'] ?? -1) !== $bytes) {
            throw new RuntimeException('Google Drive has '.MediaStorage::humanBytes((int) ($file['size'] ?? 0)).' of the '.MediaStorage::humanBytes($bytes).' recording. Send it again.');
        }
        $link = (string) ($file['webViewLink'] ?? '');

        return [
            'url' => str_starts_with($link, 'https://') ? $link : 'https://drive.google.com/file/d/'.$id.'/view',
            'name' => (string) ($file['name'] ?? ''),
        ];
    }

    public function revoke(CloudDrive $drive, CloudApp $app): void
    {
        try {
            $this->http()->asForm()->post('https://oauth2.googleapis.com/revoke', ['token' => (string) $drive->refresh_token]);
        } catch (ConnectionException) {
            // only cleaning up: the person can also remove Meetly at myaccount.google.com
        }
    }

    // ------------------------------------------------------------------

    /** The folder the recordings go into, made again when the person deleted it or put it in the bin. */
    private function folder(CloudDrive $drive, string $token): string
    {
        if ($drive->folder_id) {
            $found = $this->request($token, 'GET', 'files/'.rawurlencode($drive->folder_id), ['fields' => 'id,trashed']);
            if ($found->successful() && ! $found->json('trashed')) {
                return (string) $drive->folder_id;
            }
            if (! $found->successful() && $found->status() !== 404) {
                $this->checked($found);
            }
        }
        $drive->forceFill(['folder_id' => $this->makeFolder($token)])->save();

        return (string) $drive->folder_id;
    }

    private function makeFolder(string $token): string
    {
        $id = (string) $this->call($token, 'POST', 'files', ['fields' => 'id'], ['name' => CloudSave::FOLDER, 'mimeType' => self::FOLDER_TYPE])->json('id');
        if ($id === '') {
            throw new RuntimeException('Google Drive did not make the “'.CloudSave::FOLDER.'” folder. Try again in a moment.');
        }

        return $id;
    }

    /** The access token, renewed when it has (nearly) run out. */
    private function accessToken(CloudDrive $drive, CloudApp $app): string
    {
        if ($drive->access_token && $drive->token_expires_at?->gt(now()->addMinutes(2))) {
            return (string) $drive->access_token;
        }
        $tokens = $this->token($app, ['grant_type' => 'refresh_token', 'refresh_token' => (string) $drive->refresh_token]);
        $drive->forceFill([
            'access_token' => (string) $tokens['access_token'],
            'token_expires_at' => now()->addSeconds((int) ($tokens['expires_in'] ?? 3600)),
        ])->save();

        return (string) $tokens['access_token'];
    }

    /**
     * @param  array<string, string>  $grant
     * @return array<string, mixed>
     */
    private function token(CloudApp $app, array $grant): array
    {
        $response = $this->ask(fn () => $this->http()->asForm()->post('https://oauth2.googleapis.com/token', [
            'client_id' => $app->client_id,
            'client_secret' => $app->client_secret,
        ] + $grant));
        if ($response->successful() && is_string($response->json('access_token'))) {
            return (array) $response->json();
        }

        throw new RuntimeException(match ($response->json('error')) {
            'invalid_grant' => 'Google’s sign-in for your Drive has ended. Connect Google Drive again in Settings › Recordings.',
            'invalid_client', 'unauthorized_client', 'redirect_uri_mismatch' => 'Saving to Google Drive is not set up correctly at LemonJuice. Please tell us through Help & support.',
            default => 'Google did not finish the sign-in. Try again in a moment.',
        });
    }

    /**
     * @param  array<string, string>  $query
     * @param  array<string, mixed>|null  $body
     */
    private function call(string $token, string $method, string $path, array $query, ?array $body = null): Response
    {
        return $this->checked($this->request($token, $method, $path, $query, $body));
    }

    /**
     * @param  array<string, string>  $query
     * @param  array<string, mixed>|null  $body
     */
    private function request(string $token, string $method, string $path, array $query, ?array $body = null): Response
    {
        return $this->ask(fn () => $this->http()->withToken($token)->send($method, self::API.$path.'?'.http_build_query($query), $body === null ? [] : ['json' => $body]));
    }

    /** The answer, or Google's reason as a message for people. */
    private function checked(Response $response): Response
    {
        if ($response->successful()) {
            return $response;
        }
        $reason = (string) $response->json('error.errors.0.reason');

        throw new RuntimeException(match (true) {
            $response->status() === 401 => 'Google signed LemonJuice out of your Drive. Connect Google Drive again in Settings › Recordings.',
            $reason === 'storageQuotaExceeded' => 'Your Google Drive is full. Make room in it, then send the recording again.',
            in_array($reason, ['accessNotConfigured', 'SERVICE_DISABLED'], true) => 'Saving to Google Drive is not switched on at LemonJuice yet. Please tell us through Help & support.',
            in_array($reason, ['insufficientPermissions', 'insufficientFilePermissions'], true) => 'Google did not give LemonJuice permission to save in your Drive. Connect Google Drive again and allow it.',
            in_array($reason, ['rateLimitExceeded', 'userRateLimitExceeded', 'quotaExceeded', 'dailyLimitExceeded'], true) || $response->status() === 429 => 'Google Drive is busy. Try again in a few minutes.',
            default => 'Google Drive had a problem ('.$response->status().'). Try again in a moment.',
        });
    }

    private function http(): PendingRequest
    {
        return Http::acceptJson()->connectTimeout(4)->timeout(12);
    }

    /** @param  callable(): Response  $call */
    private function ask(callable $call): Response
    {
        try {
            return $call();
        } catch (ConnectionException) {
            throw new RuntimeException('Google Drive did not answer. Try again in a moment.');
        }
    }
}
