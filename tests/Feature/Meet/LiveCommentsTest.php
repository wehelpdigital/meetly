<?php

namespace Tests\Feature\Meet;

use App\Models\LiveComment;
use App\Models\LiveStream;
use App\Models\MeetMessage;
use App\Models\MeetRoom;
use App\Models\Product;
use App\Models\ProductEvent;
use App\Models\StreamApp;
use App\Models\StreamDestination;
use App\Models\User;
use App\Services\Streaming\FacebookLive;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The comments under a meeting's live video on YouTube and Facebook: read
 * while it is live and no more often than the platform allows, kept once,
 * banned words kept off the screen and out of the chat, shown in the
 * meeting's chat when the host wants, and a product's code answered with its
 * link once per person.
 */
class LiveCommentsTest extends TestCase
{
    use MakesMeetings;
    use RefreshDatabase;

    private User $host;

    private MeetRoom $room;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->host = User::factory()->onPlan('starter')->create();
        $this->room = $this->meetRoom($this->host);
    }

    private function liveOn(StreamDestination $destination, array $extra = []): LiveStream
    {
        return LiveStream::factory()->for($this->host)->to($destination)->create(['room_id' => $this->room->id] + $extra);
    }

    private function youtube(): StreamDestination
    {
        StreamApp::factory()->for($this->host)->youtube()->create();

        return StreamDestination::factory()->for($this->host)->youtubeChannel()->create(['name' => 'My channel']);
    }

    private function facebook(): StreamDestination
    {
        StreamApp::factory()->for($this->host)->create(['client_secret' => 'app-secret']);

        return StreamDestination::factory()->for($this->host)->facebookPage()->create(['name' => 'Bakery', 'external_id' => '555', 'access_token' => 'page-token']);
    }

    /** @param  list<array{0: string, 1: string, 2: string}>  $messages  [id, author, text] */
    private function fakeYouTubeChat(array $messages, int $viewers = 42): void
    {
        Http::fake([
            'www.googleapis.com/youtube/v3/liveBroadcasts*' => Http::response(['items' => [['id' => 'video-1', 'snippet' => ['liveChatId' => 'chat-1']]]]),
            'www.googleapis.com/youtube/v3/liveChat/messages*' => fn (Request $r) => $r->method() === 'POST'
                ? Http::response(['id' => 'mine'])
                : Http::response(['nextPageToken' => 'page-2', 'pollingIntervalMillis' => 5000, 'items' => array_map(fn ($m) => [
                    'id' => $m[0],
                    'snippet' => ['type' => 'textMessageEvent', 'displayMessage' => $m[2], 'publishedAt' => '2026-12-22T10:00:00Z'],
                    'authorDetails' => ['displayName' => $m[1], 'channelId' => 'UC-'.$m[1], 'profileImageUrl' => 'https://yt3.example.com/'.$m[1].'.jpg', 'isChatOwner' => false],
                ], $messages)]),
            'www.googleapis.com/youtube/v3/videos*' => Http::response(['items' => [['liveStreamingDetails' => ['concurrentViewers' => (string) $viewers]]]]),
        ]);
    }

    private function comments(int $after = 0)
    {
        return $this->actingAs($this->host)->getJson(route('meet.comments', ['code' => $this->room->code, 'after' => $after]));
    }

    /** @param  array<string, mixed>  $social */
    private function hostChooses(array $social): void
    {
        $this->room->forceFill(['scene' => json_encode(['layout' => 'auto', 'social' => $social])])->save();
    }

    public function test_youtube_comments_are_read_and_kept_once(): void
    {
        $this->liveOn($this->youtube());
        $this->fakeYouTubeChat([['m1', 'Ana', 'Hello from Cebu!'], ['m2', 'Ben', 'Great show']], viewers: 42);

        $this->comments()->assertOk()
            ->assertJsonPath('data.comments.*.body', ['Hello from Cebu!', 'Great show'])
            ->assertJsonPath('data.comments.0.platform', 'youtube')
            ->assertJsonPath('data.comments.0.picture', 'https://yt3.example.com/Ana.jpg')
            ->assertJsonPath('data.viewers.0', ['name' => 'My channel', 'platform' => 'youtube', 'now' => 42, 'peak' => 42]);

        // asked again at once: YouTube's turn has not come, so it is not asked
        $this->comments(LiveComment::max('id'))->assertOk()->assertJsonPath('data.comments', []);
        Http::assertSentCount(3);

        $this->travel(11)->seconds();
        $this->comments(LiveComment::max('id'))->assertOk()->assertJsonPath('data.comments', []);
        $this->assertSame(2, LiveComment::count());
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'liveChat/messages') && str_contains($r->url(), 'pageToken=page-2'));
    }

    public function test_facebook_comments_are_read_from_the_newest_back_to_the_last_one_read(): void
    {
        $this->liveOn($this->facebook());
        Http::fake([
            'graph.facebook.com/*/video-*/comments*' => Http::response(['data' => [
                ['id' => 'c2', 'message' => 'Second!', 'created_time' => '2026-12-22T10:00:05+0000', 'from' => ['id' => '77', 'name' => 'Cora']],
                ['id' => 'c1', 'message' => 'First', 'created_time' => '2026-12-22T10:00:01+0000'],
            ]]),
            'graph.facebook.com/*/video-*' => Http::response(['live_views' => 7]),
        ]);

        $this->comments()->assertOk()
            ->assertJsonPath('data.comments.*.body', ['First', 'Second!'])
            ->assertJsonPath('data.comments.*.name', ['Facebook user', 'Cora'])
            ->assertJsonPath('data.viewers.0.now', 7);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/comments') && $r['appsecret_proof'] === hash_hmac('sha256', 'page-token', 'app-secret'));
    }

    public function test_banned_words_keep_a_comment_off_the_screen_and_out_of_the_chat(): void
    {
        $this->hostChooses(['toChat' => true, 'banned' => ['Scam', 'buy followers']]);
        $this->liveOn($this->youtube());
        $this->fakeYouTubeChat([['m1', 'Ana', 'Hello everyone'], ['m2', 'Bot', 'this is a SCAM!'], ['m3', 'Bot2', 'Buy followers here'], ['m4', 'Dee', 'scampi for dinner']]);

        $this->comments()->assertOk()->assertJsonPath('data.comments.*.hidden', [false, true, true, false]);

        $this->assertSame(['Hello everyone', 'scampi for dinner'], MeetMessage::where('kind', 'social')->orderBy('id')->pluck('body')->all());
        $this->assertSame('youtube', MeetMessage::where('kind', 'social')->first()->toClient()['source']);

        // a word banned afterwards hides the comments that have it too
        $this->hostChooses(['toChat' => true, 'banned' => ['Scam', 'buy followers', 'dinner']]);
        $this->comments()->assertOk()->assertJsonPath('data.comments.*.hidden', [false, true, true, true]);
    }

    public function test_meetlys_starter_list_hides_comments_until_the_owner_changes_it(): void
    {
        $this->hostChooses(['toChat' => true]);
        $this->liveOn($this->youtube());
        $this->fakeYouTubeChat([['m1', 'Ana', 'Hello everyone'], ['m2', 'Troll', 'putangina mo'], ['m3', 'Bot', 'Free bitcoin here']]);

        $this->comments()->assertOk()->assertJsonPath('data.comments.*.hidden', [false, true, true]);
        $this->assertSame(['Hello everyone'], MeetMessage::where('kind', 'social')->pluck('body')->all());
    }

    public function test_the_owners_own_banned_words_and_the_rooms_count_together(): void
    {
        $this->host->forceFill(['chat_banned_words' => ['hello']])->save();
        $this->hostChooses(['toChat' => true, 'banned' => ['bitcoin']]);
        $this->liveOn($this->youtube());
        $this->fakeYouTubeChat([['m1', 'Ana', 'Hello everyone'], ['m2', 'Troll', 'putangina mo'], ['m3', 'Bot', 'Free bitcoin here']]);

        $this->comments()->assertOk()->assertJsonPath('data.comments.*.hidden', [true, false, true]);
        $this->assertSame(['putangina mo'], MeetMessage::where('kind', 'social')->pluck('body')->all());
    }

    public function test_comments_stay_out_of_the_chat_unless_the_host_wants_them_there(): void
    {
        $this->liveOn($this->youtube());
        $this->fakeYouTubeChat([['m1', 'Ana', 'Hello everyone']]);

        $this->comments()->assertOk()->assertJsonCount(1, 'data.comments');

        $this->assertSame(0, MeetMessage::where('kind', 'social')->count());
    }

    public function test_a_product_code_in_a_youtube_comment_gets_its_link_back_once_per_person(): void
    {
        $product = Product::factory()->for($this->host)->create(['code' => 'SHOES1', 'name' => 'Running shoes', 'price' => '₱999']);
        $this->liveOn($this->youtube());
        $this->fakeYouTubeChat([['m1', 'Ana', 'shoes1 please'], ['m2', 'Ana', 'SHOES1!!'], ['m3', 'Ben', 'I want SHOES1']]);

        $this->comments()->assertOk()->assertJsonPath('data.comments.*.sent', ['reply', 'again', 'reply']);

        $replies = Http::recorded(fn (Request $r) => $r->method() === 'POST' && str_contains($r->url(), 'liveChat/messages'))->values();
        $this->assertCount(2, $replies);
        $text = $replies[0][0]['snippet']['textMessageDetails']['messageText'];
        $this->assertStringStartsWith('@Ana Here’s the link for Running shoes (₱999): ', $text);
        $this->assertStringContainsString('/go/'.$product->token, $text);
        $this->assertSame(2, ProductEvent::where('kind', 'code')->where('source', 'youtube')->count());
    }

    public function test_facebook_answers_privately_and_else_under_the_comment(): void
    {
        Product::factory()->for($this->host)->create(['code' => 'CAKE']);
        $this->liveOn($this->facebook());
        Http::fake([
            'graph.facebook.com/*/555/messages' => Http::response(['error' => ['code' => 10, 'message' => 'No Messenger']], 403),
            'graph.facebook.com/*/c1/comments' => Http::response(['id' => 'r1']),
            'graph.facebook.com/*/video-*/comments*' => Http::response(['data' => [
                ['id' => 'c1', 'message' => 'cake please', 'created_time' => '2026-12-22T10:00:01+0000', 'from' => ['id' => '77', 'name' => 'Cora']],
            ]]),
            'graph.facebook.com/*/video-*' => Http::response(['live_views' => 3]),
        ]);

        $this->comments()->assertOk()->assertJsonPath('data.comments.0.sent', 'reply');

        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/555/messages') && json_decode($r['recipient'], true) === ['comment_id' => 'c1']);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/c1/comments') && str_starts_with($r['message'], '@Cora Here’s the link'));
        $this->assertSame('reply', ProductEvent::sole()->sent);
    }

    public function test_codes_are_not_answered_for_a_free_account(): void
    {
        $this->host->forceFill(['plan' => 'free', 'plan_ends_at' => null])->save();
        Product::factory()->for($this->host)->create(['code' => 'SHOES1']);
        $this->liveOn($this->youtube());
        $this->fakeYouTubeChat([['m1', 'Ana', 'SHOES1']]);

        $this->comments()->assertOk()->assertJsonPath('data.comments.0.code', null);
        Http::assertNotSent(fn (Request $r) => $r->method() === 'POST');
    }

    public function test_a_page_that_does_not_allow_reading_comments_says_why(): void
    {
        $this->liveOn($this->facebook());
        Http::fake(['graph.facebook.com/*' => Http::response(['error' => ['code' => 200, 'message' => 'Permissions error']], 403)]);

        $this->comments()->assertOk()->assertJsonPath('data.problems', ['Bakery (Facebook): '.FacebookLive::NO_COMMENTS]);
    }

    public function test_comments_are_not_read_once_the_live_video_ended(): void
    {
        $this->liveOn($this->youtube(), ['status' => 'ended', 'ended_at' => now()]);
        Http::fake();

        $this->comments()->assertOk()->assertJsonPath('data.stream.status', 'ended')->assertJsonPath('data.comments', []);
        Http::assertNothingSent();
    }

    public function test_only_the_rooms_owner_reads_its_comments(): void
    {
        $this->actingAs(User::factory()->create())->getJson(route('meet.comments', ['code' => $this->room->code]))->assertNotFound();
        $this->app['auth']->forgetGuards();
        $this->getJson(route('meet.comments', ['code' => $this->room->code]))->assertUnauthorized();
        $this->actingAs($this->host)->get(route('meet.comments.window', ['code' => $this->room->code]))->assertOk()->assertSee($this->room->title);
    }
}
