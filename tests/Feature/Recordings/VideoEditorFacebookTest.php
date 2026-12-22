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
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * A video made in the video editor, posted on the person's own Facebook Page
 * (editor.facebook), now or at a set time, on every plan. The Page's token
 * stays on the server, so the browser's pieces pass through Meetly to
 * Facebook's chunked upload; the post goes into the post calendar.
 */
class VideoEditorFacebookTest extends TestCase
{
    use RefreshDatabase;

    private const UPLOAD = 'fb_k3x9w2a1';

    private const VIDEOS = 'graph-video.facebook.com/v27.0/*/videos';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->travelTo(CarbonImmutable::parse('2026-12-23 09:00', 'Asia/Manila'));
    }

    public function test_guests_are_sent_to_log_in(): void
    {
        $this->postJson(route('editor.facebook'), ['step' => 'pages'])->assertUnauthorized();
    }

    public function test_the_editor_names_the_connected_pages_without_their_tokens(): void
    {
        $page = $this->page(['name' => 'Lia Bakes']);
        $this->page(['name' => 'Another Page'], $page->user);
        $this->page(['name' => 'Somebody else’s Page']);

        $response = $this->actingAs($page->user)->get(route('editor', ['frame' => 1]))->assertOk();
        $config = $response->viewData('config');

        $this->assertSame(['Another Page', 'Lia Bakes'], array_column($config['facebook'], 'name'));
        $this->assertSame(route('editor.facebook'), $config['routes']['facebook']);
        $this->assertSame(route('posts.index'), $config['routes']['posts']);
        $this->assertSame(route('streaming.index').'#facebook', $config['routes']['connectFacebook']);
        $response->assertDontSee($page->access_token, false);
    }

    public function test_a_free_plan_video_passes_through_meetly_to_the_page_and_is_kept_in_the_calendar(): void
    {
        $page = $this->page(['name' => 'Lia Bakes']);
        $this->assertFalse($page->user->isPaying());
        Http::fake([self::VIDEOS => fn (Request $r) => match ($r->isMultipart() ? 'transfer' : $r['upload_phase']) {
            'start' => Http::response(['video_id' => '7001', 'upload_session_id' => 'sess1', 'start_offset' => '0', 'end_offset' => '3']),
            'transfer' => Http::response(['start_offset' => '5', 'end_offset' => '5']),
            'finish' => Http::response(['success' => true]),
        }]);

        $this->actingAs($page->user)->postJson(route('editor.facebook'), array_merge($this->start($page), ['title' => 'Ube cake <recipe>', 'description' => 'Step by step']))
            ->assertOk()
            ->assertJsonPath('data', ['kind' => 'relay', 'where' => 'Facebook', 'name' => 'Lia Bakes', 'start' => 0, 'end' => 3, 'piece' => 4 * 1024 * 1024]);
        Http::assertSent(fn (Request $r) => $r['upload_phase'] === 'start' && (int) $r['file_size'] === 5
            && $r->url() === 'https://graph-video.facebook.com/v27.0/'.$page->external_id.'/videos'
            && $r->hasHeader('Authorization', 'Bearer '.$page->access_token));

        $this->call('POST', route('editor.facebook', ['step' => 'piece', 'upload' => self::UPLOAD, 'start' => 0]), [], [], [], ['CONTENT_TYPE' => 'application/octet-stream', 'HTTP_ACCEPT' => 'application/json'], 'hello')
            ->assertOk()->assertJsonPath('data', ['start' => 5, 'end' => 5]);
        Http::assertSent(fn (Request $r) => $r->isMultipart() && collect($r->data())->contains(fn ($part) => $part['name'] === 'video_file_chunk' && $part['contents'] === 'hello')
            && collect($r->data())->contains(fn ($part) => $part['name'] === 'upload_session_id' && $part['contents'] === 'sess1'));

        $this->postJson(route('editor.facebook'), ['step' => 'done', 'upload' => self::UPLOAD])
            ->assertOk()
            ->assertJsonPath('message', 'It’s on your Facebook Page.')
            ->assertJsonPath('data.cloud.url', 'https://www.facebook.com/'.$page->external_id.'/videos/7001/')
            ->assertJsonPath('data.cloud.publishAt', null);
        Http::assertSent(fn (Request $r) => ! $r->isMultipart() && $r['upload_phase'] === 'finish' && $r['published'] === 'true' && $r['title'] === 'Ube cake <recipe>' && ! isset($r['scheduled_publish_time']));

        $post = SocialPost::sole();
        $this->assertSame([$page->user_id, $page->id, 'facebook', 'video', '7001', 'processing', 'Lia Bakes'], [$post->user_id, $post->destination_id, $post->platform, $post->kind, $post->external_id, $post->status, $post->where_name]);

        $this->postJson(route('editor.facebook'), ['step' => 'done', 'upload' => self::UPLOAD])
            ->assertStatus(422)->assertJsonPath('message', 'Start posting the video first.');
    }

    public function test_a_video_can_go_up_later(): void
    {
        $page = $this->page();
        Http::fake([self::VIDEOS => fn (Request $r) => Http::response($r['upload_phase'] === 'start'
            ? ['video_id' => '7002', 'upload_session_id' => 'sess2', 'start_offset' => '0', 'end_offset' => '5']
            : ['success' => true])]);

        $this->actingAs($page->user)->postJson(route('editor.facebook'), $this->start($page) + ['publishAt' => '2026-12-24T18:30:00+08:00'])->assertOk();
        $this->postJson(route('editor.facebook'), ['step' => 'done', 'upload' => self::UPLOAD])
            ->assertOk()
            ->assertJsonPath('message', 'It goes up on Facebook on Thu, Dec 24 · 6:30 PM.')
            ->assertJsonPath('data.cloud.publishAt', 'Thu, Dec 24 · 6:30 PM');

        Http::assertSent(fn (Request $r) => $r['upload_phase'] === 'finish' && $r['published'] === 'false'
            && (int) $r['scheduled_publish_time'] === CarbonImmutable::parse('2026-12-24 18:30', 'Asia/Manila')->getTimestamp());
        $post = SocialPost::sole();
        $this->assertSame('scheduled', $post->status);
        $this->assertTrue($post->publish_at->equalTo(CarbonImmutable::parse('2026-12-24 10:30', 'UTC')));
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function badTimes(): array
    {
        return [
            'too soon' => ['2026-12-23T09:05:00+08:00', 'Pick a time at least 10 minutes from now, or post it now.'],
            'too far' => ['2027-02-01T09:00:00+08:00', 'Facebook takes a scheduled video at most 30 days ahead.'],
            'not a time' => ['tomorrow-ish', 'Pick the date and time it goes up.'],
        ];
    }

    #[DataProvider('badTimes')]
    public function test_a_time_facebook_would_not_take_is_refused_before_anything_is_sent(string $publishAt, string $message): void
    {
        $page = $this->page();

        $this->actingAs($page->user)->postJson(route('editor.facebook'), $this->start($page) + ['publishAt' => $publishAt])
            ->assertStatus(422)->assertJsonPath('message', $message);
        Http::assertNothingSent();
    }

    public function test_a_piece_is_passed_on_only_inside_an_upload_this_person_started(): void
    {
        $page = $this->page();
        $other = $this->page();
        Http::fake([self::VIDEOS => Http::response(['video_id' => '7003', 'upload_session_id' => 'sess3', 'start_offset' => '0', 'end_offset' => '5'])]);
        $this->actingAs($page->user)->postJson(route('editor.facebook'), $this->start($page))->assertOk();

        $piece = fn (int $start, string $bytes) => $this->call('POST', route('editor.facebook', ['step' => 'piece', 'upload' => self::UPLOAD, 'start' => $start]), [], [], [], ['CONTENT_TYPE' => 'application/octet-stream', 'HTTP_ACCEPT' => 'application/json'], $bytes);

        $this->assertSame('That piece of the video does not fit. Start the upload again.', $piece(3, 'too long')->assertStatus(422)->json('message'));
        $this->actingAs($other->user);
        $this->assertSame('Start posting the video first.', $piece(0, 'hello')->assertStatus(422)->json('message'));
        Http::assertSentCount(1);
    }

    public function test_letting_go_of_an_upload_tells_facebook(): void
    {
        $page = $this->page();
        Http::fake([self::VIDEOS => Http::response(['video_id' => '7004', 'upload_session_id' => 'sess4', 'start_offset' => '0', 'end_offset' => '5'])]);
        $this->actingAs($page->user)->postJson(route('editor.facebook'), $this->start($page))->assertOk();

        $this->postJson(route('editor.facebook'), ['step' => 'failed', 'upload' => self::UPLOAD, 'error' => 'The connection dropped'])->assertOk();

        Http::assertSent(fn (Request $r) => $r['upload_phase'] === 'cancel' && $r['upload_session_id'] === 'sess4');
        $this->assertSame(0, SocialPost::count());
    }

    public function test_facebook_refusing_for_want_of_the_video_permission_says_how_to_fix_it(): void
    {
        $page = $this->page();
        Http::fake([self::VIDEOS => Http::response(['error' => ['code' => 200, 'message' => '(#200) Permissions error']], 403)]);

        $this->actingAs($page->user)->postJson(route('editor.facebook'), $this->start($page))
            ->assertStatus(422)->assertJsonPath('message', 'Facebook did not let Meetly post videos on this Page. Add the publish_video permission to your Facebook app (Settings › Live streaming, step 4), then press Connect more Pages once and allow everything Facebook asks.');
    }

    public function test_a_posted_video_gets_its_thumbnail(): void
    {
        $page = $this->page();
        $post = SocialPost::factory()->create(['destination_id' => $page->id, 'external_id' => '7005']);
        Http::fake(['graph.facebook.com/v27.0/7005/thumbnails' => Http::response(['success' => true])]);
        $jpeg = "\xFF\xD8\xFF\xE0".str_repeat('x', 100);

        $this->actingAs($page->user)->call('POST', route('editor.facebook', ['step' => 'thumbnail', 'post' => $post->id]), [], [], [], ['CONTENT_TYPE' => 'application/octet-stream', 'HTTP_ACCEPT' => 'application/json'], $jpeg)
            ->assertOk()->assertJsonPath('message', 'The thumbnail is on.');
        Http::assertSent(fn (Request $r) => $r->isMultipart() && collect($r->data())->contains(fn ($part) => $part['name'] === 'source' && $part['contents'] === $jpeg));

        $this->call('POST', route('editor.facebook', ['step' => 'thumbnail', 'post' => $post->id]), [], [], [], ['CONTENT_TYPE' => 'application/octet-stream', 'HTTP_ACCEPT' => 'application/json'], 'GIF89a...')
            ->assertStatus(422)->assertJsonPath('message', 'Choose a JPG or PNG picture for the thumbnail.');
        $this->actingAs(User::factory()->create())->call('POST', route('editor.facebook', ['step' => 'thumbnail', 'post' => $post->id]), [], [], [], ['CONTENT_TYPE' => 'application/octet-stream', 'HTTP_ACCEPT' => 'application/json'], $jpeg)
            ->assertStatus(422)->assertJsonPath('message', 'That video is not one of yours on a connected Page or channel.');
        Http::assertSentCount(1);
    }

    public function test_only_the_persons_own_connected_page_takes_a_video(): void
    {
        $user = User::factory()->create();
        StreamApp::factory()->create(['user_id' => $user->id, 'platform' => 'facebook']);
        $strangers = $this->page();

        $this->actingAs($user)->postJson(route('editor.facebook'), $this->start($strangers))
            ->assertStatus(422)->assertJsonPath('message', 'That Facebook Page is not connected any more. Connect it again in Settings › Live streaming.');
        Http::assertNothingSent();
    }

    public function test_an_account_on_hold_posts_nothing(): void
    {
        $page = $this->page([], User::factory()->suspended()->create());

        $this->actingAs($page->user)->postJson(route('editor.facebook'), $this->start($page))->assertForbidden();
        Http::assertNothingSent();
    }

    /**
     * A Facebook Page connected through its owner's own app.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function page(array $attributes = [], ?User $user = null): StreamDestination
    {
        $user ??= User::factory()->create();
        StreamApp::firstOrCreate(['user_id' => $user->id, 'platform' => 'facebook'], StreamApp::factory()->make(['user_id' => $user->id])->only(['client_id', 'client_secret']));

        return StreamDestination::factory()->facebookPage()->create(['user_id' => $user->id] + $attributes);
    }

    /** @return array<string, mixed> */
    private function start(StreamDestination $page): array
    {
        return ['step' => 'start', 'upload' => self::UPLOAD, 'page' => $page->id, 'bytes' => 5, 'title' => 'Ube cake'];
    }
}
