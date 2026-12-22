<?php

namespace Tests\Feature\Recordings;

use App\Models\SocialPost;
use App\Models\StreamApp;
use App\Models\StreamDestination;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The video editor's YouTube upload, with a time to go public (private until
 * then) and the video's own thumbnail; every upload is kept in the post
 * calendar.
 */
class VideoEditorYouTubeOptionsTest extends TestCase
{
    use RefreshDatabase;

    private const SESSION = 'https://www.googleapis.com/upload/youtube/v3/videos?uploadType=resumable&part=snippet,status&upload_id=YT9';

    private const VIDEO = 'dQw4w9WgXcQ';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->travelTo(CarbonImmutable::parse('2026-12-23 09:00', 'Asia/Manila'));
    }

    public function test_a_video_with_a_publish_time_stays_private_until_then_and_shows_in_the_calendar(): void
    {
        $channel = $this->channel();
        $this->fakeUpload($channel, 'private');

        $this->actingAs($channel->user)->postJson(route('editor.youtube'), $this->start($channel) + ['publishAt' => '2026-12-25T08:00:00+08:00'])->assertOk();
        Http::assertSent(fn (Request $r) => str_starts_with($r->url(), 'https://www.googleapis.com/upload/youtube/v3/videos')
            && $r['status']['privacyStatus'] === 'private' && $r['status']['publishAt'] === '2026-12-25T00:00:00Z');

        $this->postJson(route('editor.youtube'), ['step' => 'done', 'upload' => 'yt_a1', 'fileId' => self::VIDEO])
            ->assertOk()
            ->assertJsonPath('data.cloud.publishAt', 'Fri, Dec 25 · 8:00 AM');

        $post = SocialPost::sole();
        $this->assertSame(['youtube', 'video', self::VIDEO, 'scheduled', $channel->id], [$post->platform, $post->kind, $post->external_id, $post->status, $post->destination_id]);
        $this->assertTrue($post->publish_at->equalTo(CarbonImmutable::parse('2026-12-25 08:00', 'Asia/Manila')));
        $this->assertSame(['forKids' => false], $post->meta);
        $this->assertSame(['id' => $post->id, 'status' => 'scheduled', 'canChange' => true], array_intersect_key($this->actingAs($channel->user)->get(route('posts.index'))->viewData('posts')[0], array_flip(['id', 'status', 'canChange'])));
    }

    public function test_a_video_without_a_time_is_kept_as_posted_now(): void
    {
        $channel = $this->channel();
        $this->fakeUpload($channel, 'unlisted');

        $this->actingAs($channel->user)->postJson(route('editor.youtube'), array_merge($this->start($channel), ['privacy' => 'unlisted']))->assertOk();
        Http::assertSent(fn (Request $r) => str_starts_with($r->url(), 'https://www.googleapis.com/upload/youtube/v3/videos')
            && $r['status']['privacyStatus'] === 'unlisted' && ! isset($r['status']['publishAt']));
        $this->postJson(route('editor.youtube'), ['step' => 'done', 'upload' => 'yt_a1', 'fileId' => self::VIDEO])
            ->assertOk()->assertJsonPath('data.cloud.publishAt', null);

        $post = SocialPost::sole();
        $this->assertSame(['processing', 'unlisted'], [$post->status, $post->privacy]);
        $this->assertFalse($post->canChange());
    }

    public function test_a_time_too_soon_is_refused(): void
    {
        $channel = $this->channel();

        $this->actingAs($channel->user)->postJson(route('editor.youtube'), $this->start($channel) + ['publishAt' => '2026-12-23T09:03:00+08:00'])
            ->assertStatus(422)->assertJsonPath('message', 'Pick a time at least 10 minutes from now, or post it now.');
        Http::assertNothingSent();
    }

    public function test_the_thumbnail_goes_to_the_uploaded_video(): void
    {
        $channel = $this->channel();
        $post = SocialPost::factory()->create(['destination_id' => $channel->id, 'platform' => 'youtube', 'external_id' => self::VIDEO]);
        Http::fake(['www.googleapis.com/upload/youtube/v3/thumbnails/set*' => Http::response(['items' => [['default' => ['url' => 'https://i.ytimg.com/x.jpg']]]])]);
        $png = "\x89PNG\r\n\x1A\n".str_repeat('p', 64);

        $this->actingAs($channel->user)->call('POST', route('editor.youtube', ['step' => 'thumbnail', 'post' => $post->id]), [], [], [], ['CONTENT_TYPE' => 'application/octet-stream', 'HTTP_ACCEPT' => 'application/json'], $png)
            ->assertOk()->assertJsonPath('message', 'The thumbnail is on.');

        Http::assertSent(fn (Request $r) => $r->url() === 'https://www.googleapis.com/upload/youtube/v3/thumbnails/set?videoId='.self::VIDEO.'&uploadType=media'
            && $r->body() === $png && $r->hasHeader('Content-Type', 'image/png') && $r->hasHeader('Authorization', 'Bearer '.$channel->access_token));
        $this->assertTrue($post->fresh()->meta['thumbnail']);
    }

    public function test_a_channel_that_may_not_use_its_own_thumbnails_is_told_how(): void
    {
        $channel = $this->channel();
        $post = SocialPost::factory()->create(['destination_id' => $channel->id, 'platform' => 'youtube', 'external_id' => self::VIDEO]);
        Http::fake(['www.googleapis.com/upload/youtube/v3/thumbnails/set*' => Http::response(['error' => ['code' => 403, 'message' => 'The authenticated user doesn’t have permissions to upload and set custom video thumbnails.', 'errors' => [['reason' => 'forbidden']]]], 403)]);

        $this->actingAs($channel->user)->call('POST', route('editor.youtube', ['step' => 'thumbnail', 'post' => $post->id]), [], [], [], ['CONTENT_TYPE' => 'application/octet-stream', 'HTTP_ACCEPT' => 'application/json'], "\xFF\xD8\xFFjpeg")
            ->assertStatus(422)
            ->assertJsonPath('message', 'YouTube lets a channel use its own thumbnail once its phone number is verified (youtube.com/verify). The video is up: add the picture later in YouTube Studio.');
    }

    public function test_a_thumbnail_bigger_than_youtube_takes_is_refused(): void
    {
        $channel = $this->channel();
        $post = SocialPost::factory()->create(['destination_id' => $channel->id, 'platform' => 'youtube', 'external_id' => self::VIDEO]);

        $this->actingAs($channel->user)->call('POST', route('editor.youtube', ['step' => 'thumbnail', 'post' => $post->id]), [], [], [], ['CONTENT_TYPE' => 'application/octet-stream', 'HTTP_ACCEPT' => 'application/json'], "\xFF\xD8\xFF".str_repeat('x', 2 * 1024 * 1024))
            ->assertStatus(422)->assertJsonPath('message', 'The thumbnail can be 2 MB at most. Choose a smaller picture.');
        Http::assertNothingSent();
    }

    private function fakeUpload(StreamDestination $channel, string $privacy): void
    {
        Http::fake([
            'www.googleapis.com/upload/youtube/v3/videos*' => Http::response('', 200, ['Location' => self::SESSION]),
            'www.googleapis.com/youtube/v3/videos*' => Http::response(['items' => [[
                'id' => self::VIDEO,
                'snippet' => ['channelId' => $channel->external_id, 'title' => 'Christmas message'],
                'status' => ['uploadStatus' => 'uploaded', 'privacyStatus' => $privacy],
            ]]]),
        ]);
    }

    private function channel(): StreamDestination
    {
        $user = User::factory()->create();
        StreamApp::factory()->youtube()->create(['user_id' => $user->id]);

        return StreamDestination::factory()->youtubeChannel()->create(['user_id' => $user->id]);
    }

    /** @return array<string, mixed> */
    private function start(StreamDestination $channel): array
    {
        return ['step' => 'start', 'upload' => 'yt_a1', 'channel' => $channel->id, 'bytes' => 3000, 'title' => 'Christmas message', 'privacy' => 'public', 'forKids' => false];
    }
}
