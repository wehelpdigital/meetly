<?php

namespace App\Services\Streaming;

use App\Models\LiveStream;
use App\Models\StreamApp;
use App\Models\StreamDestination;
use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Facebook Pages, through the account's own Facebook app (Graph API):
 *
 *   connect  code → user token → long-lived user token → /me/accounts: each Page with its own
 *            token (no end date), kept encrypted; the user's own token is not kept
 *   start    POST /{page}/live_videos?status=LIVE_NOW → secure_stream_url (server + key)
 *   stop     POST /{live video}?end_live_video=true
 *
 * Secrets and tokens travel in POST bodies or headers, never in an address
 * (addresses end up in error messages and logs).
 */
final class FacebookLive implements LivePlatform
{
    public const SCOPES = ['pages_show_list', 'pages_read_engagement', 'pages_manage_posts'];

    public function connectUrl(StreamApp $app, string $redirect, string $state): string
    {
        $query = ['client_id' => $app->client_id, 'redirect_uri' => $redirect, 'state' => $state, 'response_type' => 'code']
            + ($app->config_id ? ['config_id' => $app->config_id] : ['scope' => implode(',', self::SCOPES), 'auth_type' => 'rerequest']);

        return 'https://www.facebook.com/'.$this->version().'/dialog/oauth?'.http_build_query($query);
    }

    public function connect(User $user, StreamApp $app, string $code, string $redirect): array
    {
        $short = $this->token($app, ['code' => $code, 'redirect_uri' => $redirect]);
        $long = $this->token($app, ['grant_type' => 'fb_exchange_token', 'fb_exchange_token' => $short]);

        $answer = $this->send(fn () => $this->as($app, $long)->get($this->url('me/accounts'), [
            'fields' => 'id,name,access_token,tasks,picture{url}',
            'limit' => 100,
            'appsecret_proof' => $this->proof($app, $long),
        ]));

        $names = [];
        foreach ((array) $answer->json('data') as $page) {
            $tasks = $page['tasks'] ?? null;
            if (empty($page['id']) || empty($page['access_token']) || (is_array($tasks) && ! in_array('CREATE_CONTENT', $tasks, true))) {
                continue; // a Page this person can't post on
            }
            StreamDestination::updateOrCreate(
                ['user_id' => $user->id, 'platform' => 'facebook', 'kind' => 'account', 'external_id' => (string) $page['id']],
                [
                    'name' => mb_substr((string) ($page['name'] ?? 'Facebook Page'), 0, 150),
                    'picture_url' => $this->picture($page['picture']['data']['url'] ?? null),
                    'access_token' => (string) $page['access_token'],
                    'last_error' => null,
                ],
            );
            $names[] = (string) ($page['name'] ?? 'Facebook Page');
        }
        if (! $names) {
            throw new RuntimeException('Facebook connected, but gave no Page you can post on. Connect again and choose your Page when Facebook asks, and check that you have full control of it.');
        }

        return $names;
    }

    public function start(StreamDestination $destination, StreamApp $app, LiveStream $stream, bool $forKids): array
    {
        $token = (string) $destination->access_token;
        $live = $this->send(fn () => $this->as($app, $token)->asForm()->post($this->url($destination->external_id.'/live_videos'), array_filter([
            'status' => 'LIVE_NOW',
            'title' => $stream->title,
            'description' => $stream->description ?: $stream->title,
            'appsecret_proof' => $this->proof($app, $token),
        ])));
        $id = (string) $live->json('id');
        $url = (string) ($live->json('secure_stream_url') ?: $live->json('stream_url'));
        // rtmps://live-api-s.facebook.com:443/rtmp/FB-123…?s_bl=1&… : the key is everything after the path's last slash
        $path = explode('?', $url, 2)[0];
        $slash = strrpos($path, '/');
        if ($id === '' || $slash === false || $slash < 8 || $slash === strlen($path) - 1) {
            throw new RuntimeException('Facebook made the live video but did not say where to send it. Try again.');
        }

        return [
            'server' => substr($url, 0, $slash + 1),
            'key' => substr($url, $slash + 1),
            'broadcastId' => $id,
            'watchUrl' => $this->watchUrl($app, $token, $id, (string) $destination->external_id),
        ];
    }

    public function stop(StreamDestination $destination, StreamApp $app, string $broadcastId): void
    {
        $token = (string) $destination->access_token;
        $this->send(fn () => $this->as($app, $token)->asForm()->post($this->url($broadcastId), [
            'end_live_video' => 'true',
            'appsecret_proof' => $this->proof($app, $token),
        ]));
    }

    /** The video's own page, or the Page's live tab when Facebook does not say. */
    private function watchUrl(StreamApp $app, string $token, string $id, string $page): string
    {
        try {
            $link = $this->send(fn () => $this->as($app, $token)->get($this->url($id), [
                'fields' => 'permalink_url',
                'appsecret_proof' => $this->proof($app, $token),
            ]))->json('permalink_url');
            if (is_string($link) && str_starts_with($link, '/')) {
                return 'https://www.facebook.com'.$link;
            }
            if (is_string($link) && str_starts_with($link, 'https://www.facebook.com/')) {
                return $link;
            }
        } catch (RuntimeException) {
            // the live video is there all the same
        }

        return 'https://www.facebook.com/'.$page.'/live';
    }

    /** @param  array<string, string>  $grant */
    private function token(StreamApp $app, array $grant): string
    {
        $token = $this->send(fn () => $this->http()->asForm()->post($this->url('oauth/access_token'), [
            'client_id' => $app->client_id,
            'client_secret' => $app->client_secret,
        ] + $grant))->json('access_token');
        if (! is_string($token) || $token === '') {
            throw new RuntimeException('Facebook did not finish the sign-in. Try connecting again.');
        }

        return $token;
    }

    private function http(): PendingRequest
    {
        return Http::acceptJson()->connectTimeout(4)->timeout(9);
    }

    private function as(StreamApp $app, string $token): PendingRequest
    {
        return $this->http()->withToken($token);
    }

    private function proof(StreamApp $app, string $token): string
    {
        return hash_hmac('sha256', $token, (string) $app->client_secret);
    }

    private function version(): string
    {
        return (string) config('meetly.streaming.facebook_version');
    }

    private function url(string $path): string
    {
        return 'https://graph.facebook.com/'.$this->version().'/'.$path;
    }

    private function picture(mixed $url): ?string
    {
        return is_string($url) && str_starts_with($url, 'https://') && strlen($url) <= 1000 ? $url : null;
    }

    /** @param  callable(): Response  $call */
    private function send(callable $call): Response
    {
        try {
            $response = $call();
        } catch (ConnectionException) {
            throw new RuntimeException('Facebook did not answer. Try again in a moment.');
        }
        if ($response->successful() && ! $response->json('error')) {
            return $response;
        }
        $error = (array) $response->json('error');
        $code = (int) ($error['code'] ?? 0);
        $said = trim((string) (($error['error_user_msg'] ?? null) ?: ($error['message'] ?? '')));
        if ($code === 190 || $code === 102) {
            throw new RuntimeException('Facebook signed Meetly out of this Page. Connect Facebook again in Settings › Live streaming.');
        }
        if ($code === 10 || ($code >= 200 && $code < 300)) {
            throw new RuntimeException('Facebook did not give permission to go live on this Page. Connect Facebook again in Settings › Live streaming and allow everything it asks.'.($said !== '' ? ' Facebook said: '.mb_substr($said, 0, 200) : ''));
        }

        throw new RuntimeException($said !== '' ? 'Facebook said: '.mb_substr($said, 0, 300) : 'Facebook had a problem ('.$response->status().'). Try again in a moment.');
    }
}
