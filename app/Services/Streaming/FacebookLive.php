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
 *   comments GET /{live video}/comments, newest first, back to the last one read; live_views once a minute
 *   reply    a private message to the commenter (Messenger, when the app may send them), or else a reply under it
 *   ahead    a live video scheduled on the Page for a meeting's time (status SCHEDULED_UNPUBLISHED, up to a week
 *            ahead): followers get a reminder and its link early; going live uses it (startScheduled)
 *   videos   a video from the video editor posted on the Page, now or at a set time: Facebook's chunked upload
 *            (start / transfer / finish on graph-video.facebook.com) with the Page's token, the pieces relayed
 *            through Meetly (FacebookUploads), which keeps none of them
 *
 * Secrets and tokens travel in POST bodies or headers, never in an address
 * (addresses end up in error messages and logs).
 */
final class FacebookLive implements LivePlatform, ReadsComments, SchedulesLives
{
    /** Going live, reading the comments and answering them: all in the app's "Manage everything on your Page" use case. */
    public const SCOPES = ['pages_show_list', 'pages_read_engagement', 'pages_manage_posts', 'pages_read_user_content', 'pages_manage_engagement'];

    /**
     * Posting videos on the Page, asked for only when the owner presses Allow posting videos: Facebook keeps
     * it in another use case (Access the Live Video API) that an app may not offer, and asking an app for a
     * permission it lacks stops the app's own developer at "Invalid Scopes", so nothing connects at all.
     */
    public const VIDEO_SCOPE = 'publish_video';

    /** Facebook makes a scheduled live video at most this many days ahead. */
    public const AHEAD_DAYS = 7;

    /** A video can be scheduled from 10 minutes to this many days ahead. */
    public const VIDEO_DAYS = 30;

    public const NO_VIDEOS = 'Facebook did not let LemonJuice post videos on this Page. In your Facebook app add the use case Access the Live Video API with publish_video, then press Allow posting videos in Settings › Live streaming.';

    /** Read the comments about this often (seconds): Facebook limits how often an app may ask. */
    public const CHAT_EVERY = 8;

    public const NO_COMMENTS = 'Facebook did not let LemonJuice read this Page’s comments. Connect Facebook again in Settings › Live streaming and allow everything it asks (reading comments is new).';

    public function connectUrl(StreamApp $app, string $redirect, string $state, bool $videos = false): string
    {
        $scopes = $videos ? [...self::SCOPES, self::VIDEO_SCOPE] : self::SCOPES;
        $query = ['client_id' => $app->client_id, 'redirect_uri' => $redirect, 'state' => $state, 'response_type' => 'code']
            + ($app->config_id ? ['config_id' => $app->config_id] : ['scope' => implode(',', $scopes), 'auth_type' => 'rerequest']);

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

    public function comments(StreamDestination $destination, StreamApp $app, string $broadcastId, array $state): array
    {
        $token = (string) $destination->access_token;
        $answer = $this->send(fn () => $this->as($app, $token)->get($this->url($broadcastId.'/comments'), [
            'fields' => 'id,message,created_time,from{id,name,picture}',
            'filter' => 'stream',
            'order' => 'reverse_chronological',
            'live_filter' => 'no_filter',
            'limit' => 50,
            'appsecret_proof' => $this->proof($app, $token),
        ]), self::NO_COMMENTS);

        $since = (int) ($state['since'] ?? 0);
        $newest = $since;
        $comments = [];
        foreach ((array) $answer->json('data') as $c) {
            $at = strtotime((string) ($c['created_time'] ?? '')) ?: now()->getTimestamp();
            $text = trim((string) ($c['message'] ?? ''));
            if ($at < $since - 2 || empty($c['id']) || $text === '') {
                continue; // read before (the same second twice is fine: a comment is kept once)
            }
            $newest = max($newest, $at);
            $from = (array) ($c['from'] ?? []);
            $comments[] = [
                'id' => (string) $c['id'],
                'author' => (string) ($from['name'] ?? 'Facebook user'),
                'authorId' => isset($from['id']) ? (string) $from['id'] : null,
                'picture' => $this->picture($from['picture']['data']['url'] ?? null),
                'body' => $text,
                'at' => (string) ($c['created_time'] ?? ''),
                'own' => isset($from['id']) && (string) $from['id'] === (string) $destination->external_id,
            ];
        }
        $out = ['comments' => array_reverse($comments), 'state' => array_merge($state, ['since' => $newest]), 'wait' => self::CHAT_EVERY, 'viewers' => null];

        if ((int) ($state['viewersAt'] ?? 0) < now()->getTimestamp() - 60) {
            $out['state']['viewersAt'] = now()->getTimestamp();
            try {
                $now = $this->send(fn () => $this->as($app, $token)->get($this->url($broadcastId), [
                    'fields' => 'live_views',
                    'appsecret_proof' => $this->proof($app, $token),
                ]))->json('live_views');
                $out['viewers'] = is_numeric($now) ? (int) $now : null;
            } catch (RuntimeException) {
                // the comments matter more
            }
        }

        return $out;
    }

    public function reply(StreamDestination $destination, StreamApp $app, array $state, string $commentId, string $text): string
    {
        $token = (string) $destination->access_token;
        try {
            $this->send(fn () => $this->as($app, $token)->asForm()->post($this->url($destination->external_id.'/messages'), [
                'recipient' => json_encode(['comment_id' => $commentId]),
                'message' => json_encode(['text' => mb_substr($text, 0, 640)], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'appsecret_proof' => $this->proof($app, $token),
            ]));

            return 'dm';
        } catch (RuntimeException) {
            // private messages need Messenger in the app: a reply under the comment instead
        }
        $this->send(fn () => $this->as($app, $token)->asForm()->post($this->url($commentId.'/comments'), [
            'message' => mb_substr($text, 0, 1000),
            'appsecret_proof' => $this->proof($app, $token),
        ]), self::NO_COMMENTS);

        return 'reply';
    }

    public function scheduleLive(StreamDestination $destination, StreamApp $app, array $live): array
    {
        $token = (string) $destination->access_token;
        $made = $this->withStartTime($live['startsAt']->getTimestamp(), fn (array $when) => $this->as($app, $token)->asForm()->post($this->url($destination->external_id.'/live_videos'), array_filter([
            'status' => 'SCHEDULED_UNPUBLISHED',
            'title' => $live['title'],
            'description' => $live['description'] ?: $live['title'],
            'appsecret_proof' => $this->proof($app, $token),
        ]) + $when));
        $id = (string) $made->json('id');
        if ($id === '') {
            throw new RuntimeException('Facebook did not make the live video. Try again in a moment.');
        }

        return ['id' => $id, 'url' => $this->watchUrl($app, $token, $id, (string) $destination->external_id)];
    }

    public function moveLive(StreamDestination $destination, StreamApp $app, string $broadcastId, array $live): void
    {
        $token = (string) $destination->access_token;
        $this->withStartTime($live['startsAt']->getTimestamp(), fn (array $when) => $this->as($app, $token)->asForm()->post($this->url($broadcastId), array_filter([
            'title' => $live['title'],
            'description' => $live['description'] ?: $live['title'],
            'appsecret_proof' => $this->proof($app, $token),
        ]) + $when));
    }

    public function removeLive(StreamDestination $destination, StreamApp $app, string $broadcastId): void
    {
        $token = (string) $destination->access_token;
        $this->send(fn () => $this->as($app, $token)->delete($this->url($broadcastId).'?'.http_build_query(['appsecret_proof' => $this->proof($app, $token)])));
    }

    public function startScheduled(StreamDestination $destination, StreamApp $app, LiveStream $stream, string $broadcastId): array
    {
        $token = (string) $destination->access_token;
        $live = $this->send(fn () => $this->as($app, $token)->get($this->url($broadcastId), [
            'fields' => 'status,secure_stream_url,stream_url,permalink_url',
            'appsecret_proof' => $this->proof($app, $token),
        ]));
        if (! in_array($live->json('status'), ['SCHEDULED_UNPUBLISHED', 'SCHEDULED_LIVE', 'UNPUBLISHED'], true)) {
            throw new RuntimeException('The live video made ahead on Facebook can’t be used any more.');
        }
        $url = (string) ($live->json('secure_stream_url') ?: $live->json('stream_url'));
        $path = explode('?', $url, 2)[0];
        $slash = strrpos($path, '/');
        if ($slash === false || $slash < 8 || $slash === strlen($path) - 1) {
            throw new RuntimeException('Facebook did not say where to send the live video made ahead.');
        }
        try {
            // on now, not at the planned time: the host pressed Go live
            $this->send(fn () => $this->as($app, $token)->asForm()->post($this->url($broadcastId), [
                'status' => 'LIVE_NOW',
                'title' => $stream->title,
                'appsecret_proof' => $this->proof($app, $token),
            ]));
        } catch (RuntimeException) {
            // it still goes live at its planned time once the video arrives
        }

        return [
            'server' => substr($url, 0, $slash + 1),
            'key' => substr($url, $slash + 1),
            'broadcastId' => $broadcastId,
            'watchUrl' => $this->watchUrl($app, $token, $broadcastId, (string) $destination->external_id),
        ];
    }

    /**
     * Opens the upload of a video of $bytes to the Page.
     *
     * @return array{session: string, video: string, start: int, end: int} the bytes Facebook wants first
     */
    public function openVideo(StreamDestination $destination, StreamApp $app, int $bytes): array
    {
        $token = (string) $destination->access_token;
        $open = $this->send(fn () => $this->as($app, $token)->asForm()->post($this->videoUrl($destination->external_id.'/videos'), [
            'upload_phase' => 'start',
            'file_size' => $bytes,
            'appsecret_proof' => $this->proof($app, $token),
        ]), self::NO_VIDEOS);
        if (! $open->json('upload_session_id') || ! $open->json('video_id')) {
            throw new RuntimeException('Facebook did not open the upload. Try again in a moment.');
        }

        return [
            'session' => (string) $open->json('upload_session_id'),
            'video' => (string) $open->json('video_id'),
            'start' => (int) $open->json('start_offset'),
            'end' => (int) $open->json('end_offset'),
        ];
    }

    /**
     * One piece of the file, from byte $start.
     *
     * @return array{start: int, end: int} the bytes Facebook wants next (start = end: it has them all)
     */
    public function sendVideoPiece(StreamDestination $destination, StreamApp $app, string $session, int $start, string $bytes): array
    {
        $token = (string) $destination->access_token;
        $got = $this->send(fn () => $this->as($app, $token)->timeout(60)
            ->attach('video_file_chunk', $bytes, 'piece.bin', ['Content-Type' => 'application/octet-stream'])
            ->post($this->videoUrl($destination->external_id.'/videos'), [
                'upload_phase' => 'transfer',
                'upload_session_id' => $session,
                'start_offset' => (string) $start,
                'appsecret_proof' => $this->proof($app, $token),
            ]), self::NO_VIDEOS);

        return ['start' => (int) $got->json('start_offset'), 'end' => (int) $got->json('end_offset')];
    }

    /**
     * Puts the uploaded video on the Page: now, or (publishAt) at that time.
     *
     * @param  array{title: string, description: string, publishAt: ?\DateTimeInterface}  $video
     */
    public function finishVideo(StreamDestination $destination, StreamApp $app, string $session, array $video): void
    {
        $token = (string) $destination->access_token;
        $done = $this->send(fn () => $this->as($app, $token)->asForm()->post($this->videoUrl($destination->external_id.'/videos'), array_filter([
            'upload_phase' => 'finish',
            'upload_session_id' => $session,
            'title' => mb_substr($video['title'], 0, 255),
            'description' => mb_substr($video['description'], 0, 5000),
            'published' => $video['publishAt'] ? 'false' : 'true',
            'scheduled_publish_time' => $video['publishAt']?->getTimestamp(),
            'appsecret_proof' => $this->proof($app, $token),
        ], fn ($v) => $v !== null && $v !== '')), self::NO_VIDEOS);
        if ($done->json('success') === false) {
            throw new RuntimeException('Facebook did not keep the video. Try again in a moment.');
        }
    }

    /** Lets go of an upload that will not be finished. */
    public function cancelVideo(StreamDestination $destination, StreamApp $app, string $session): void
    {
        $token = (string) $destination->access_token;
        $this->send(fn () => $this->as($app, $token)->asForm()->post($this->videoUrl($destination->external_id.'/videos'), [
            'upload_phase' => 'cancel',
            'upload_session_id' => $session,
            'appsecret_proof' => $this->proof($app, $token),
        ]));
    }

    /**
     * Where a posted video is at.
     *
     * @return array{status: string, url: ?string, publishAt: ?int, error: ?string} status: processing | scheduled | published | failed | deleted
     */
    public function videoState(StreamDestination $destination, StreamApp $app, string $videoId): array
    {
        $token = (string) $destination->access_token;
        try {
            $response = $this->http()->withToken($token)->get($this->url($videoId), [
                'fields' => 'status,published,scheduled_publish_time,permalink_url',
                'appsecret_proof' => $this->proof($app, $token),
            ]);
        } catch (ConnectionException) {
            throw new RuntimeException('Facebook did not answer. Try again in a moment.');
        }
        $error = (array) $response->json('error');
        if (($error['code'] ?? null) === 100 && in_array((int) ($error['error_subcode'] ?? 0), [33, 1363026], true)) {
            return ['status' => 'deleted', 'url' => null, 'publishAt' => null, 'error' => null];
        }
        $video = $this->send(fn () => $response);
        $state = (string) $video->json('status.video_status');
        $link = $video->json('permalink_url');
        $url = is_string($link) && str_starts_with($link, '/') ? 'https://www.facebook.com'.$link : (is_string($link) && str_starts_with($link, 'https://') ? $link : null);
        $at = $video->json('scheduled_publish_time');
        $at = is_numeric($at) ? (int) $at : (is_string($at) ? (strtotime($at) ?: null) : null);

        return match (true) {
            $state === 'error' => ['status' => 'failed', 'url' => $url, 'publishAt' => $at, 'error' => 'Facebook could not process the video. Post it again.'],
            $state === 'expired' => ['status' => 'failed', 'url' => $url, 'publishAt' => $at, 'error' => 'The upload ran out of time on Facebook. Post it again.'],
            (bool) $video->json('published') => ['status' => 'published', 'url' => $url, 'publishAt' => $at, 'error' => null],
            $at !== null => ['status' => 'scheduled', 'url' => $url, 'publishAt' => $at, 'error' => null],
            default => ['status' => 'processing', 'url' => $url, 'publishAt' => $at, 'error' => null],
        };
    }

    /** Moves a scheduled video to another time. */
    public function rescheduleVideo(StreamDestination $destination, StreamApp $app, string $videoId, \DateTimeInterface $at): void
    {
        $token = (string) $destination->access_token;
        $this->send(fn () => $this->as($app, $token)->asForm()->post($this->url($videoId), [
            'published' => 'false',
            'scheduled_publish_time' => $at->getTimestamp(),
            'appsecret_proof' => $this->proof($app, $token),
        ]), self::NO_VIDEOS);
    }

    /** Takes a video off the Page (a scheduled one never goes up). */
    public function deleteVideo(StreamDestination $destination, StreamApp $app, string $videoId): void
    {
        $token = (string) $destination->access_token;
        $this->send(fn () => $this->as($app, $token)->delete($this->url($videoId).'?'.http_build_query(['appsecret_proof' => $this->proof($app, $token)])), self::NO_VIDEOS);
    }

    /** The video's own picture (JPG or PNG). */
    public function videoThumbnail(StreamDestination $destination, StreamApp $app, string $videoId, string $bytes, string $mime): void
    {
        $token = (string) $destination->access_token;
        $this->send(fn () => $this->as($app, $token)->timeout(30)
            ->attach('source', $bytes, $mime === 'image/png' ? 'thumbnail.png' : 'thumbnail.jpg', ['Content-Type' => $mime])
            ->post($this->url($videoId.'/thumbnails'), [
                'is_preferred' => 'true',
                'appsecret_proof' => $this->proof($app, $token),
            ]), self::NO_VIDEOS);
    }

    /**
     * Facebook's scheduled live videos take their start time (unix) in event_params
     * (planned_start_time was retired in 2021).
     *
     * @param  callable(array<string, int>): Response  $call
     */
    private function withStartTime(int $at, callable $call): Response
    {
        return $this->send(fn () => $call(['event_params' => $at]));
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

    /** Video files go to Graph's own host for them. */
    private function videoUrl(string $path): string
    {
        return 'https://graph-video.facebook.com/'.$this->version().'/'.$path;
    }

    private function picture(mixed $url): ?string
    {
        return is_string($url) && str_starts_with($url, 'https://') && strlen($url) <= 1000 ? $url : null;
    }

    /**
     * @param  callable(): Response  $call
     * @param  ?string  $noPermission  what to say when Facebook refuses for want of a permission
     */
    private function send(callable $call, ?string $noPermission = null): Response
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
            throw new RuntimeException('Facebook signed LemonJuice out of this Page. Connect Facebook again in Settings › Live streaming.');
        }
        if (in_array($code, [4, 17, 32, 613], true)) {
            throw new RuntimeException('Facebook says LemonJuice asked too often. It tries again in a minute.');
        }
        if (($code === 10 || ($code >= 200 && $code < 300)) && $noPermission !== null) {
            throw new RuntimeException($noPermission);
        }
        if ($code === 10 || ($code >= 200 && $code < 300)) {
            throw new RuntimeException('Facebook did not give permission to go live on this Page. Connect Facebook again in Settings › Live streaming and allow everything it asks.'.($said !== '' ? ' Facebook said: '.mb_substr($said, 0, 200) : ''));
        }

        throw new RuntimeException($said !== '' ? 'Facebook said: '.mb_substr($said, 0, 300) : 'Facebook had a problem ('.$response->status().'). Try again in a moment.');
    }
}
