<?php

namespace Tests\Feature\App;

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
 * The post calendar (/posts): what Meetly posted or scheduled on the person's
 * Facebook Pages and YouTube channels, refreshed from the platforms when the
 * page opens, with scheduled videos moved or taken back.
 */
class PostCalendarTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->travelTo(CarbonImmutable::parse('2026-12-23 09:00', 'Asia/Manila'));
    }

    public function test_guests_are_sent_to_log_in(): void
    {
        $this->get(route('posts.index'))->assertRedirect(route('login'));
    }

    public function test_the_calendar_lists_only_the_persons_own_posts(): void
    {
        $page = $this->page();
        SocialPost::factory()->scheduled(now()->addDays(2))->create(['destination_id' => $page->id, 'title' => 'Ube cake']);
        SocialPost::factory()->create(['destination_id' => $page->id, 'title' => 'Leche flan']);
        SocialPost::factory()->create(['title' => 'Somebody else’s video']);

        $response = $this->actingAs($page->user)->get(route('posts.index'))->assertOk()
            ->assertSee('Post calendar')->assertDontSee('Somebody else’s video');

        $this->assertSame(['Ube cake', 'Leche flan'], array_column($response->viewData('posts'), 'title'));
        $this->assertSame(['Fri, Dec 25 · 9:00 AM', true], [$response->viewData('posts')[0]['whenLabel'], $response->viewData('posts')[0]['canChange']]);
        $this->assertTrue($response->viewData('connected'));
    }

    public function test_someone_with_nothing_connected_is_shown_where_to_connect(): void
    {
        $this->actingAs(User::factory()->create())->get(route('posts.index'))->assertOk()
            ->assertViewHas('connected', false)->assertSee(route('streaming.index'), false);
    }

    public function test_refresh_asks_each_platform_about_open_posts_and_keeps_what_it_says(): void
    {
        $page = $this->page();
        $channel = $this->channel($page->user);
        $fbDone = SocialPost::factory()->create(['destination_id' => $page->id, 'status' => 'processing', 'external_id' => '701']);
        $fbGone = SocialPost::factory()->scheduled(now()->addDay())->create(['destination_id' => $page->id, 'external_id' => '702']);
        $ytLater = SocialPost::factory()->create(['destination_id' => $channel->id, 'platform' => 'youtube', 'status' => 'processing', 'external_id' => 'yt1']);
        $ytGone = SocialPost::factory()->create(['destination_id' => $channel->id, 'platform' => 'youtube', 'status' => 'processing', 'external_id' => 'yt2']);
        $over = SocialPost::factory()->create(['destination_id' => $page->id, 'status' => 'published', 'external_id' => '703']);
        $oldLive = SocialPost::factory()->scheduled(now()->subDay())->create(['destination_id' => $page->id, 'kind' => 'live', 'external_id' => '704']);
        Http::fake([
            'graph.facebook.com/v27.0/701*' => Http::response(['status' => ['video_status' => 'ready'], 'published' => true, 'permalink_url' => '/liabakes/videos/701/']),
            'graph.facebook.com/v27.0/702*' => Http::response(['error' => ['code' => 100, 'error_subcode' => 33, 'message' => 'Unsupported get request.']], 400),
            'www.googleapis.com/youtube/v3/videos*' => Http::response(['items' => [
                ['id' => 'yt1', 'status' => ['uploadStatus' => 'processed', 'privacyStatus' => 'private', 'publishAt' => '2026-12-31T04:00:00Z']],
            ]]),
        ]);

        $this->actingAs($page->user)->postJson(route('posts.refresh'))->assertOk()->assertJsonPath('data.checked', 4);

        $this->assertSame(['published', 'https://www.facebook.com/liabakes/videos/701/'], [$fbDone->fresh()->status, $fbDone->fresh()->url]);
        $this->assertSame('deleted', $fbGone->fresh()->status);
        $this->assertSame(['scheduled', 'private'], [$ytLater->fresh()->status, $ytLater->fresh()->privacy]);
        $this->assertTrue($ytLater->fresh()->publish_at->equalTo(CarbonImmutable::parse('2026-12-31 12:00', 'Asia/Manila')));
        $this->assertSame('deleted', $ytGone->fresh()->status);
        $this->assertNull($over->fresh()->checked_at);
        $this->assertSame('published', $oldLive->fresh()->status);
        Http::assertSent(fn (Request $r) => str_starts_with($r->url(), 'https://www.googleapis.com/youtube/v3/videos') && $r['id'] === 'yt1,yt2');
        Http::assertSentCount(3);

        $this->postJson(route('posts.refresh'))->assertOk()->assertJsonPath('data.checked', 0);
        Http::assertSentCount(3);
    }

    public function test_a_scheduled_facebook_video_moves_to_another_time(): void
    {
        $page = $this->page();
        $post = SocialPost::factory()->scheduled(now()->addDay())->create(['destination_id' => $page->id, 'external_id' => '701']);
        Http::fake(['graph.facebook.com/v27.0/701*' => Http::response(['success' => true])]);

        $this->actingAs($page->user)->putJson(route('posts.update', $post), ['publishAt' => '2026-12-28T19:30:00+08:00'])
            ->assertOk()->assertJsonPath('message', 'Moved to Mon, Dec 28 · 7:30 PM.')->assertJsonPath('data.post.status', 'scheduled');

        Http::assertSent(fn (Request $r) => $r->method() === 'POST' && $r['published'] === 'false'
            && (int) $r['scheduled_publish_time'] === CarbonImmutable::parse('2026-12-28 19:30', 'Asia/Manila')->getTimestamp());
        $this->assertTrue($post->fresh()->publish_at->equalTo(CarbonImmutable::parse('2026-12-28 19:30', 'Asia/Manila')));
    }

    public function test_a_scheduled_youtube_video_moves_and_stays_private_until_then(): void
    {
        $channel = $this->channel();
        $post = SocialPost::factory()->scheduled(now()->addDay())->create(['destination_id' => $channel->id, 'platform' => 'youtube', 'external_id' => 'yt1', 'meta' => ['forKids' => true]]);
        Http::fake(['www.googleapis.com/youtube/v3/videos*' => Http::response(['id' => 'yt1'])]);

        $this->actingAs($channel->user)->putJson(route('posts.update', $post), ['publishAt' => '2027-03-01T10:00:00+08:00'])->assertOk();

        Http::assertSent(fn (Request $r) => $r->method() === 'PUT' && $r['id'] === 'yt1'
            && $r['status'] === ['privacyStatus' => 'private', 'publishAt' => '2027-03-01T02:00:00Z', 'selfDeclaredMadeForKids' => true, 'embeddable' => true]);
    }

    public function test_a_time_facebook_would_not_take_is_refused(): void
    {
        $page = $this->page();
        $post = SocialPost::factory()->scheduled(now()->addDay())->create(['destination_id' => $page->id]);

        $this->actingAs($page->user)->putJson(route('posts.update', $post), ['publishAt' => '2027-03-01T10:00:00+08:00'])
            ->assertStatus(422)->assertJsonPath('message', 'Facebook takes a scheduled video at most 30 days ahead.');
        $this->putJson(route('posts.update', $post), [])->assertStatus(422)->assertJsonPath('message', 'Pick the new date and time.');
        Http::assertNothingSent();
    }

    public function test_taking_back_a_facebook_video_removes_it_from_the_page(): void
    {
        $page = $this->page(['name' => 'Lia Bakes']);
        $post = SocialPost::factory()->scheduled(now()->addDay())->create(['destination_id' => $page->id, 'external_id' => '701']);
        Http::fake(['graph.facebook.com/v27.0/701*' => Http::response(['success' => true])]);

        $this->actingAs($page->user)->deleteJson(route('posts.destroy', $post))
            ->assertOk()->assertJsonPath('message', 'It won’t go up: the video is removed from “Lia Bakes”.');

        Http::assertSent(fn (Request $r) => $r->method() === 'DELETE' && str_starts_with($r->url(), 'https://graph.facebook.com/v27.0/701?'));
        $this->assertSame('cancelled', $post->fresh()->status);
    }

    public function test_taking_back_a_youtube_video_keeps_it_private(): void
    {
        $channel = $this->channel();
        $post = SocialPost::factory()->scheduled(now()->addDay())->create(['destination_id' => $channel->id, 'platform' => 'youtube', 'external_id' => 'yt1', 'where_name' => 'Lia Bakes TV']);
        Http::fake(['www.googleapis.com/youtube/v3/videos*' => Http::response(['id' => 'yt1'])]);

        $this->actingAs($channel->user)->deleteJson(route('posts.destroy', $post))
            ->assertOk()->assertJsonPath('message', 'It won’t go public: the video stays private on “Lia Bakes TV”.');

        Http::assertSent(fn (Request $r) => $r->method() === 'PUT' && $r['status']['privacyStatus'] === 'private' && ! isset($r['status']['publishAt']));
        $this->assertSame('cancelled', $post->fresh()->status);
    }

    public function test_a_posted_video_or_a_live_cannot_be_moved(): void
    {
        $page = $this->page();
        $posted = SocialPost::factory()->create(['destination_id' => $page->id]);
        $live = SocialPost::factory()->scheduled(now()->addDay())->create(['destination_id' => $page->id, 'kind' => 'live']);

        foreach ([$posted, $live] as $post) {
            $this->actingAs($page->user)->deleteJson(route('posts.destroy', $post))
                ->assertStatus(422)->assertJsonPath('message', 'Only a video waiting for its time can be changed.');
        }
        Http::assertNothingSent();
    }

    public function test_someone_elses_post_is_not_found(): void
    {
        $post = SocialPost::factory()->scheduled(now()->addDay())->create();

        $this->actingAs(User::factory()->create())->putJson(route('posts.update', $post), ['publishAt' => '2026-12-28T19:30:00+08:00'])->assertNotFound();
        $this->deleteJson(route('posts.destroy', $post))->assertNotFound();
        $this->assertSame('scheduled', $post->fresh()->status);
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

    private function channel(?User $user = null): StreamDestination
    {
        $user ??= User::factory()->create();
        StreamApp::factory()->youtube()->create(['user_id' => $user->id]);

        return StreamDestination::factory()->youtubeChannel()->create(['user_id' => $user->id]);
    }
}
