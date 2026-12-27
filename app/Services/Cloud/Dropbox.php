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
 * Dropbox, through Meetly's Dropbox app. It is an "App folder" app: Meetly
 * sees only its own folder in the person's Dropbox (Apps › the app's name),
 * nothing else.
 *
 *   connect      code → access + refresh token → who it is (users/get_current_account)
 *   startUpload  room left (users/get_space_usage) → a token for the host's own page that can only
 *                write files (files.content.write, a few hours): the browser sends the video
 *                straight to Dropbox in an upload session. The only token that reaches a browser.
 *   check        the file's size (files/get_metadata), when the app may read it
 */
final class Dropbox implements CloudProvider
{
    public const UPLOAD_SCOPE = 'files.content.write';

    private const API = 'https://api.dropboxapi.com/2/';

    /** The recordings, in the app's folder of the person's Dropbox. */
    private const HOME = 'https://www.dropbox.com/home/Apps';

    public function connectUrl(CloudApp $app, string $redirect, string $state): string
    {
        return 'https://www.dropbox.com/oauth2/authorize?'.http_build_query([
            'client_id' => $app->client_id,
            'redirect_uri' => $redirect,
            'response_type' => 'code',
            'token_access_type' => 'offline',   // a refresh token, so it keeps working
            'force_reapprove' => 'true',        // the person sees which Dropbox they connect
            'state' => $state,
        ]);
    }

    public function connect(CloudApp $app, string $code, string $redirect): array
    {
        $tokens = $this->token($app, ['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => $redirect]);
        if (empty($tokens['refresh_token'])) {
            throw new RuntimeException('Dropbox did not give lasting access. Connect again.');
        }
        if (isset($tokens['scope']) && ! in_array(self::UPLOAD_SCOPE, explode(' ', (string) $tokens['scope']), true)) {
            throw new RuntimeException('Saving to Dropbox is not set up correctly at LemonJuice (it needs the files.content.write permission). Please tell us through Help & support.');
        }
        $token = (string) $tokens['access_token'];
        $account = (array) $this->rpc($token, 'users/get_current_account')->json();

        return [
            'access_token' => $token,
            'refresh_token' => (string) $tokens['refresh_token'],
            'expires_in' => (int) ($tokens['expires_in'] ?? 14400),
            'name' => isset($account['name']['display_name']) ? mb_substr((string) $account['name']['display_name'], 0, 150) : null,
            'email' => isset($account['email']) ? mb_substr((string) $account['email'], 0, 190) : null,
            'folder_id' => null,
        ];
    }

    public function startUpload(CloudDrive $drive, CloudApp $app, string $name, string $mime, int $bytes, string $origin): array
    {
        $space = $this->request($this->accessToken($drive, $app), 'users/get_space_usage');
        if ($space->successful() && (((array) $space->json('allocation'))['.tag'] ?? null) === 'individual') {
            $free = (int) $space->json('allocation.allocated') - (int) $space->json('used');
            if ($free < $bytes) {
                throw new RuntimeException('Your Dropbox has '.MediaStorage::humanBytes(max(0, $free)).' free and the recording is '.MediaStorage::humanBytes($bytes).'. Make room in your Dropbox, then send it again.');
            }
        }

        return ['kind' => 'dropbox', 'path' => '/'.$name] + $this->uploadToken($drive, $app);
    }

    /**
     * A token for the host's own page that can only write files in the app's folder, for a few hours.
     *
     * @return array{token: string, expiresIn: int}
     */
    public function uploadToken(CloudDrive $drive, CloudApp $app): array
    {
        $tokens = $this->token($app, ['grant_type' => 'refresh_token', 'refresh_token' => (string) $drive->refresh_token, 'scope' => self::UPLOAD_SCOPE]);

        return ['token' => (string) $tokens['access_token'], 'expiresIn' => (int) ($tokens['expires_in'] ?? 14400)];
    }

    public function check(CloudDrive $drive, CloudApp $app, array $reported, int $bytes): array
    {
        $id = (string) ($reported['id'] ?? '');
        $path = (string) ($reported['path'] ?? '');
        if (! preg_match('/^id:[A-Za-z0-9_-]{4,190}$/', $id) || ! str_starts_with($path, '/')) {
            throw new RuntimeException('Dropbox did not say which file it saved.');
        }
        $file = $this->request($this->accessToken($drive, $app), 'files/get_metadata', ['path' => $id]);
        // an app without files.metadata.read cannot look: what Dropbox told the browser is all there is
        $size = $file->successful() ? (int) $file->json('size') : (int) ($reported['size'] ?? -1);
        if ($file->successful() || $this->missingScope($file)) {
            if ($size !== $bytes) {
                throw new RuntimeException('Dropbox has '.MediaStorage::humanBytes(max(0, $size)).' of the '.MediaStorage::humanBytes($bytes).' recording. Send it again.');
            }

            return ['url' => self::HOME, 'name' => mb_substr(basename($file->successful() ? (string) $file->json('path_display') : $path), 0, 255)];
        }
        $this->checked($file);

        throw new RuntimeException('Dropbox did not find the recording. Send it again.');
    }

    public function revoke(CloudDrive $drive, CloudApp $app): void
    {
        try {
            $this->request($this->accessToken($drive, $app), 'auth/token/revoke');
        } catch (RuntimeException) {
            // only cleaning up: the person can also remove Meetly in Dropbox's settings (Connected apps)
        }
    }

    // ------------------------------------------------------------------

    /** The access token, renewed when it has (nearly) run out. */
    private function accessToken(CloudDrive $drive, CloudApp $app): string
    {
        if ($drive->access_token && $drive->token_expires_at?->gt(now()->addMinutes(2))) {
            return (string) $drive->access_token;
        }
        $tokens = $this->token($app, ['grant_type' => 'refresh_token', 'refresh_token' => (string) $drive->refresh_token]);
        $drive->forceFill([
            'access_token' => (string) $tokens['access_token'],
            'token_expires_at' => now()->addSeconds((int) ($tokens['expires_in'] ?? 14400)),
        ])->save();

        return (string) $tokens['access_token'];
    }

    /**
     * @param  array<string, string>  $grant
     * @return array<string, mixed>
     */
    private function token(CloudApp $app, array $grant): array
    {
        $response = $this->ask(fn () => $this->http()->asForm()->post('https://api.dropboxapi.com/oauth2/token', [
            'client_id' => $app->client_id,
            'client_secret' => $app->client_secret,
        ] + $grant));
        if ($response->successful() && is_string($response->json('access_token'))) {
            return (array) $response->json();
        }

        throw new RuntimeException(match ($response->json('error')) {
            'invalid_grant' => 'Dropbox’s sign-in has ended. Connect Dropbox again in Settings › Recordings.',
            'invalid_scope' => 'Saving to Dropbox is not set up correctly at LemonJuice (it needs the files.content.write permission). Please tell us through Help & support.',
            'invalid_client', 'unauthorized_client' => 'Saving to Dropbox is not set up correctly at LemonJuice. Please tell us through Help & support.',
            default => 'Dropbox did not finish the sign-in. Try again in a moment.',
        });
    }

    /** A Dropbox call that must work. */
    private function rpc(string $token, string $path): Response
    {
        return $this->checked($this->request($token, $path));
    }

    /** @param  array<string, mixed>|null  $body  null: a call that takes nothing (Dropbox wants the body "null" then) */
    private function request(string $token, string $path, ?array $body = null): Response
    {
        return $this->ask(fn () => $body === null
            ? $this->http()->withToken($token)->withBody('null', 'application/json')->post(self::API.$path)
            : $this->http()->withToken($token)->post(self::API.$path, $body));
    }

    private function missingScope(Response $response): bool
    {
        return in_array($response->status(), [400, 401], true) && (((array) $response->json('error'))['.tag'] ?? null) === 'missing_scope';
    }

    /** The answer, or Dropbox's reason as a message for people. */
    private function checked(Response $response): Response
    {
        if ($response->successful()) {
            return $response;
        }
        $summary = (string) $response->json('error_summary');

        throw new RuntimeException(match (true) {
            $this->missingScope($response) => 'Saving to Dropbox is not set up correctly at LemonJuice (a permission is missing). Please tell us through Help & support.',
            $response->status() === 401 => 'Dropbox signed LemonJuice out. Connect Dropbox again in Settings › Recordings.',
            str_contains($summary, 'insufficient_space') => 'Your Dropbox is full. Make room in it, then send the recording again.',
            $response->status() === 429 => 'Dropbox is busy. Try again in a few minutes.',
            default => 'Dropbox had a problem ('.$response->status().'). Try again in a moment.',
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
            throw new RuntimeException('Dropbox did not answer. Try again in a moment.');
        }
    }
}
