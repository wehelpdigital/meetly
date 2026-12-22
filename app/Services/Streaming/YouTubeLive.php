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
 * YouTube channels, through the account's own Google project (YouTube Data
 * API v3). One sign-in opens one channel; connecting again and choosing
 * another adds it.
 *
 *   connect  code → access + refresh token → channels?mine=true
 *   start    liveBroadcasts.insert (starts and stops by itself with the video) →
 *            liveStreams.insert (the server and key) → liveBroadcasts.bind
 *   stop     liveBroadcasts.transition complete; a broadcast that never went live is deleted
 *   comments liveBroadcasts (its liveChatId, once) → liveChat/messages from where the last read stopped,
 *            no sooner than YouTube says; videos.liveStreamingDetails once a minute (how many watch)
 *   reply    liveChat/messages.insert: YouTube has no private messages, so it goes in the live chat
 *   upload   videos.insert, resumable (a video from the video editor): the session is opened here for the
 *            page's origin and the browser sends the pieces itself (meet-cloud.js); uploaded() checks the
 *            video is on this channel
 */
final class YouTubeLive implements LivePlatform, ReadsComments
{
    /** Never read the live chat more often than this (seconds): each read uses some of the project's daily allowance. */
    public const CHAT_EVERY = 10;

    public const SCOPE = 'https://www.googleapis.com/auth/youtube';

    private const API = 'https://www.googleapis.com/youtube/v3/';

    private const UPLOAD = 'https://www.googleapis.com/upload/youtube/v3/videos';

    public function connectUrl(StreamApp $app, string $redirect, string $state): string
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

    public function connect(User $user, StreamApp $app, string $code, string $redirect): array
    {
        $tokens = $this->token($app, ['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => $redirect]);
        if (empty($tokens['refresh_token'])) {
            throw new RuntimeException('Google did not give lasting access. Connect again and allow everything it asks.');
        }
        $channels = (array) $this->call((string) $tokens['access_token'], 'GET', 'channels', ['part' => 'snippet', 'mine' => 'true'])->json('items');
        $names = [];
        foreach ($channels as $channel) {
            if (empty($channel['id'])) {
                continue;
            }
            $name = (string) ($channel['snippet']['title'] ?? 'YouTube channel');
            $picture = $channel['snippet']['thumbnails']['default']['url'] ?? null;
            StreamDestination::updateOrCreate(
                ['user_id' => $user->id, 'platform' => 'youtube', 'kind' => 'account', 'external_id' => (string) $channel['id']],
                [
                    'name' => mb_substr($name, 0, 150),
                    'picture_url' => is_string($picture) && str_starts_with($picture, 'https://') && strlen($picture) <= 1000 ? $picture : null,
                    'access_token' => (string) $tokens['access_token'],
                    'refresh_token' => (string) $tokens['refresh_token'],
                    'token_expires_at' => now()->addSeconds((int) ($tokens['expires_in'] ?? 3600)),
                    'last_error' => null,
                ],
            );
            $names[] = $name;
        }
        if (! $names) {
            throw new RuntimeException('That Google account has no YouTube channel. Create one at youtube.com (or choose the account that has it), then connect again.');
        }

        return $names;
    }

    public function start(StreamDestination $destination, StreamApp $app, LiveStream $stream, bool $forKids): array
    {
        $token = $this->accessToken($destination, $app);
        $title = mb_substr(trim(str_replace(['<', '>'], '', (string) $stream->title)), 0, 100) ?: 'Live';

        $broadcast = $this->broadcast($token, [
            'snippet' => [
                'title' => $title,
                'description' => mb_strcut(str_replace(['<', '>'], '', (string) $stream->description), 0, 4900),
                'scheduledStartTime' => now()->utc()->format('Y-m-d\TH:i:s\Z'),
            ],
            'status' => ['privacyStatus' => $stream->privacy, 'selfDeclaredMadeForKids' => $forKids],
            'contentDetails' => ['enableAutoStart' => true, 'enableAutoStop' => true, 'monitorStream' => ['enableMonitorStream' => false]],
        ]);

        try {
            $source = $this->call($token, 'POST', 'liveStreams', ['part' => 'snippet,cdn,contentDetails'], [
                'snippet' => ['title' => $title],
                'cdn' => ['ingestionType' => 'rtmp', 'resolution' => 'variable', 'frameRate' => 'variable'],
                'contentDetails' => ['isReusable' => false],
            ]);
            $this->call($token, 'POST', 'liveBroadcasts/bind', ['part' => 'id', 'id' => $broadcast, 'streamId' => (string) $source->json('id')]);
            $ingestion = (array) $source->json('cdn.ingestionInfo');
            $server = (string) (($ingestion['rtmpsIngestionAddress'] ?? null) ?: ($ingestion['ingestionAddress'] ?? ''));
            $key = (string) ($ingestion['streamName'] ?? '');
            if ($server === '' || $key === '') {
                throw new RuntimeException('YouTube made the live video but did not say where to send it. Try again.');
            }
        } catch (RuntimeException $e) {
            $this->quietly(fn () => $this->call($token, 'DELETE', 'liveBroadcasts', ['id' => $broadcast]));

            throw $e;
        }

        return ['server' => $server, 'key' => $key, 'broadcastId' => $broadcast, 'watchUrl' => 'https://www.youtube.com/watch?v='.rawurlencode($broadcast)];
    }

    /**
     * Opens the upload of a video to the channel, for the browser at $origin to send.
     *
     * @param  array{title: string, description: string, privacy: string, forKids: bool}  $video
     * @return string the upload session's address
     */
    public function openUpload(StreamDestination $destination, StreamApp $app, array $video, string $mime, int $bytes, string $origin): string
    {
        $token = $this->accessToken($destination, $app);
        $response = $this->ask(fn () => $this->http()->withToken($token)
            ->withHeaders(['X-Upload-Content-Type' => $mime, 'X-Upload-Content-Length' => (string) $bytes, 'Origin' => $origin])
            ->post(self::UPLOAD.'?'.http_build_query(['uploadType' => 'resumable', 'part' => 'snippet,status']), [
                'snippet' => [
                    'title' => mb_substr(trim(str_replace(['<', '>'], '', $video['title'])), 0, 100) ?: 'Video',
                    'description' => mb_strcut(str_replace(['<', '>'], '', $video['description']), 0, 4900),
                    'categoryId' => '22', // People & Blogs, YouTube's own default
                ],
                'status' => ['privacyStatus' => $video['privacy'], 'selfDeclaredMadeForKids' => $video['forKids'], 'embeddable' => true],
            ]));
        $url = (string) $this->checked($response)->header('Location');
        if (! str_starts_with($url, self::UPLOAD.'?')) {
            throw new RuntimeException('YouTube did not open the upload. Try again in a moment.');
        }

        return $url;
    }

    /**
     * The video the browser says it uploaded, as YouTube has it on this channel.
     *
     * @return array{id: string, title: string, privacy: string, url: string, studioUrl: string}
     */
    public function uploaded(StreamDestination $destination, StreamApp $app, string $videoId): array
    {
        if (! preg_match('/^[A-Za-z0-9_-]{6,64}$/', $videoId)) {
            throw new RuntimeException('YouTube did not say which video it made.');
        }
        $video = (array) $this->call($this->accessToken($destination, $app), 'GET', 'videos', ['part' => 'snippet,status', 'id' => $videoId])->json('items.0');
        if (($video['snippet']['channelId'] ?? null) !== $destination->external_id) {
            throw new RuntimeException('YouTube does not have that video on “'.$destination->name.'”. Upload it again.');
        }
        $status = (array) ($video['status'] ?? []);
        if (($status['rejectionReason'] ?? null) === 'length') {
            throw new RuntimeException('YouTube takes videos longer than 15 minutes only from channels with a verified phone number. Verify yours at youtube.com/verify, then upload it again.');
        }
        if (in_array($status['uploadStatus'] ?? '', ['failed', 'rejected', 'deleted'], true)) {
            throw new RuntimeException('YouTube did not keep the video ('.($status['rejectionReason'] ?? $status['failureReason'] ?? $status['uploadStatus']).'). Look in YouTube Studio, or upload it again.');
        }

        return [
            'id' => $videoId,
            'title' => (string) ($video['snippet']['title'] ?? ''),
            'privacy' => (string) ($video['status']['privacyStatus'] ?? ''),
            'url' => 'https://www.youtube.com/watch?v='.rawurlencode($videoId),
            'studioUrl' => 'https://studio.youtube.com/video/'.rawurlencode($videoId).'/edit',
        ];
    }

    public function stop(StreamDestination $destination, StreamApp $app, string $broadcastId): void
    {
        $token = $this->accessToken($destination, $app);
        $status = $this->call($token, 'GET', 'liveBroadcasts', ['part' => 'status', 'id' => $broadcastId])->json('items.0.status.lifeCycleStatus');
        if (in_array($status, ['created', 'ready', 'testStarting', 'testing'], true)) {
            $this->call($token, 'DELETE', 'liveBroadcasts', ['id' => $broadcastId]);
        } elseif (in_array($status, ['liveStarting', 'live'], true)) {
            $this->call($token, 'POST', 'liveBroadcasts/transition', ['part' => 'id', 'id' => $broadcastId, 'broadcastStatus' => 'complete']);
        }
    }

    public function comments(StreamDestination $destination, StreamApp $app, string $broadcastId, array $state): array
    {
        $token = $this->accessToken($destination, $app);
        $out = ['comments' => [], 'state' => $state, 'wait' => self::CHAT_EVERY, 'viewers' => null];
        $chatId = $state['chatId'] ?? null;
        if (! is_string($chatId) || $chatId === '') {
            $chatId = $this->call($token, 'GET', 'liveBroadcasts', ['part' => 'snippet', 'id' => $broadcastId])->json('items.0.snippet.liveChatId');
            if (! is_string($chatId) || $chatId === '') {
                $out['wait'] = 15; // its chat opens once the video arrives

                return $out;
            }
            $out['state']['chatId'] = $chatId;
        }
        $query = ['liveChatId' => $chatId, 'part' => 'snippet,authorDetails', 'maxResults' => '200'];
        if (! empty($state['page']) && is_string($state['page'])) {
            $query['pageToken'] = $state['page'];
        }
        $answer = $this->call($token, 'GET', 'liveChat/messages', $query);
        foreach ((array) $answer->json('items') as $item) {
            $text = $item['snippet']['displayMessage'] ?? ($item['snippet']['textMessageDetails']['messageText'] ?? null);
            if (empty($item['id']) || ! is_string($text) || trim($text) === '') {
                continue;
            }
            $author = (array) ($item['authorDetails'] ?? []);
            $out['comments'][] = [
                'id' => (string) $item['id'],
                'author' => (string) ($author['displayName'] ?? 'YouTube viewer'),
                'authorId' => isset($author['channelId']) ? (string) $author['channelId'] : null,
                'picture' => isset($author['profileImageUrl']) ? (string) $author['profileImageUrl'] : null,
                'body' => $text,
                'at' => isset($item['snippet']['publishedAt']) ? (string) $item['snippet']['publishedAt'] : null,
                'own' => (bool) ($author['isChatOwner'] ?? false),
            ];
        }
        $out['state']['page'] = $answer->json('nextPageToken');
        $out['wait'] = max(self::CHAT_EVERY, (int) ceil(((int) $answer->json('pollingIntervalMillis')) / 1000));

        if ((int) ($state['viewersAt'] ?? 0) < now()->getTimestamp() - 60) {
            $out['state']['viewersAt'] = now()->getTimestamp();
            try {
                $now = $this->call($token, 'GET', 'videos', ['part' => 'liveStreamingDetails', 'id' => $broadcastId])->json('items.0.liveStreamingDetails.concurrentViewers');
                $out['viewers'] = is_numeric($now) ? (int) $now : null;
            } catch (RuntimeException) {
                // the comments matter more
            }
        }

        return $out;
    }

    public function reply(StreamDestination $destination, StreamApp $app, array $state, string $commentId, string $text): string
    {
        $chatId = $state['chatId'] ?? null;
        if (! is_string($chatId) || $chatId === '') {
            throw new RuntimeException('The live chat is not open yet.');
        }
        $this->call($this->accessToken($destination, $app), 'POST', 'liveChat/messages', ['part' => 'snippet'], [
            'snippet' => ['liveChatId' => $chatId, 'type' => 'textMessageEvent', 'textMessageDetails' => ['messageText' => mb_substr($text, 0, 200)]],
        ]);

        return 'reply';
    }

    /**
     * Makes the broadcast. Showing it on other sites is on by default, and not every channel may do that for
     * live video: YouTube then refuses the whole broadcast (invalidEmbedSetting), so it is made without.
     *
     * @param  array<string, array<string, mixed>>  $broadcast
     */
    private function broadcast(string $token, array $broadcast): string
    {
        $query = ['part' => 'snippet,status,contentDetails'];
        $response = $this->request($token, 'POST', 'liveBroadcasts', $query, $broadcast);
        if ($response->json('error.errors.0.reason') === 'invalidEmbedSetting') {
            $broadcast['contentDetails']['enableEmbed'] = false;
            $response = $this->request($token, 'POST', 'liveBroadcasts', $query, $broadcast);
        }

        return (string) $this->checked($response)->json('id');
    }

    /** The channel's access token, renewed when it has (nearly) run out. */
    private function accessToken(StreamDestination $destination, StreamApp $app): string
    {
        if ($destination->access_token && $destination->token_expires_at?->gt(now()->addMinutes(2))) {
            return (string) $destination->access_token;
        }
        $tokens = $this->token($app, ['grant_type' => 'refresh_token', 'refresh_token' => (string) $destination->refresh_token]);
        $destination->forceFill([
            'access_token' => (string) $tokens['access_token'],
            'token_expires_at' => now()->addSeconds((int) ($tokens['expires_in'] ?? 3600)),
        ])->save();

        return (string) $tokens['access_token'];
    }

    /**
     * @param  array<string, string>  $grant
     * @return array<string, mixed>
     */
    private function token(StreamApp $app, array $grant): array
    {
        $response = $this->ask(fn () => $this->http()->asForm()->post('https://oauth2.googleapis.com/token', [
            'client_id' => $app->client_id,
            'client_secret' => $app->client_secret,
        ] + $grant));
        if ($response->successful() && is_string($response->json('access_token'))) {
            return (array) $response->json();
        }

        throw new RuntimeException(match ($response->json('error')) {
            'invalid_grant' => 'Google’s sign-in for this channel has ended. Connect YouTube again in Settings › Live streaming. (While your Google project is still in “Testing”, Google ends it every 7 days: publish the app to stop that.)',
            'invalid_client', 'unauthorized_client' => 'Google does not know this Client ID and secret. Copy both again from your Google project.',
            'redirect_uri_mismatch' => 'The redirect address in your Google project is not the one Meetly uses. Copy it again from Settings › Live streaming.',
            default => 'Google did not finish the sign-in. Try connecting again.',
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

    /** The answer, or YouTube's reason as a message for people. */
    private function checked(Response $response): Response
    {
        if ($response->successful()) {
            return $response;
        }
        $reason = (string) $response->json('error.errors.0.reason');
        $said = trim(html_entity_decode(strip_tags((string) $response->json('error.message')), ENT_QUOTES));

        throw new RuntimeException(match (true) {
            in_array($reason, ['liveChatEnded', 'liveChatDisabled', 'liveChatNotFound'], true) => 'The live chat of this video is closed.',
            $reason === 'uploadLimitExceeded' => 'This channel has uploaded as many videos as YouTube allows for today. Try again tomorrow.',
            $reason === 'youtubeSignupRequired' => 'That Google account has no YouTube channel. Create one at youtube.com, then connect YouTube again.',
            $reason === 'liveStreamingNotEnabled' => 'This channel can’t go live yet. Turn on live streaming at youtube.com/features (verify your phone number), wait up to 24 hours, then try again.',
            $reason === 'accessNotConfigured' => 'YouTube Data API v3 is not switched on in your Google project. Switch it on, wait a few minutes, then try again.',
            in_array($reason, ['quotaExceeded', 'dailyLimitExceeded', 'rateLimitExceeded', 'userRequestsExceedRateLimit'], true) => 'Your Google project has used up what YouTube allows for now. Try again later.',
            $response->status() === 401 => 'Google signed Meetly out of this channel. Connect YouTube again in Settings › Live streaming.',
            $reason === 'insufficientPermissions' => 'Google did not give permission to go live on this channel. Connect YouTube again and allow everything it asks.',
            $said !== '' => 'YouTube said: '.mb_substr($said, 0, 300),
            default => 'YouTube had a problem ('.$response->status().'). Try again in a moment.',
        });
    }

    private function http(): PendingRequest
    {
        return Http::acceptJson()->connectTimeout(4)->timeout(9);
    }

    /** @param  callable(): Response  $call */
    private function ask(callable $call): Response
    {
        try {
            return $call();
        } catch (ConnectionException) {
            throw new RuntimeException('YouTube did not answer. Try again in a moment.');
        }
    }

    /** @param  callable(): mixed  $call */
    private function quietly(callable $call): void
    {
        try {
            $call();
        } catch (RuntimeException) {
            // only cleaning up
        }
    }
}
