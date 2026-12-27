<?php

namespace Tests\Feature\Selling;

use App\Models\LiveComment;
use App\Models\LiveStream;
use App\Models\MeetRegistration;
use App\Models\MeetRoom;
use App\Models\Product;
use App\Models\ProductEvent;
use App\Models\StreamApp;
use App\Models\StreamDestination;
use App\Models\User;
use App\Services\Selling\ProductReports;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Meet\MakesMeetings;
use Tests\TestCase;

/**
 * Products › Reports: a product's link goes to a shop elsewhere, so Meetly keeps no orders; it reports what it
 * can see instead: clicks on a product's button and codes typed in a chat or a comment, by day, product, where
 * they came from and meeting, and who did it when Meetly knows them (with a spreadsheet).
 */
class ProductReportsTest extends TestCase
{
    use MakesMeetings;
    use RefreshDatabase;

    private User $seller;

    private MeetRoom $room;

    private Product $shoes;

    private Product $bag;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->seller = User::factory()->onPlan('starter')->create();
        $this->room = $this->meetRoom($this->seller, ['title' => 'Friday live sale']);
        $this->shoes = Product::factory()->for($this->seller)->create(['code' => 'SHOES1', 'name' => 'Running shoes', 'link' => 'https://shop.example.com/shoes']);
        $this->bag = Product::factory()->for($this->seller)->create(['code' => 'BAG1', 'name' => 'Woven bag', 'link' => 'https://shop.example.com/bag']);
    }

    /** @param  array<string, mixed>  $attributes */
    private function event(Product $product, array $attributes = [], ?Carbon $at = null): ProductEvent
    {
        $event = ProductEvent::create($attributes + ['product_id' => $product->id, 'user_id' => $product->user_id, 'kind' => 'click', 'source' => 'link', 'visitor' => 'v-'.uniqid()]);
        if ($at) {
            $event->forceFill(['created_at' => $at])->save();
        }

        return $event;
    }

    /**
     * Bea clicks the shoes in the meeting and types their code; Carla, who registered, clicks the bag in a
     * reminder e-mail; somebody clicks the shoes' reply on Facebook; and one click is from 40 days ago.
     */
    private function sell(): void
    {
        $bea = $this->joinAsGuest($this->room, 'Bea');
        $this->get(route('go', ['token' => $this->shoes->token, 's' => 'stage', 'r' => $this->room->code, 'p' => $bea['peerId']]))->assertRedirect($this->shoes->link);
        $this->postJson(route('meet-api.chat'), ['body' => 'mine SHOES1'], $this->peerHeaders($bea))->assertOk();
        $carla = MeetRegistration::create(['roomId' => $this->room->id, 'token' => MeetRegistration::newToken(), 'name' => 'Carla Cruz', 'email' => 'carla@example.com']);
        $this->get(route('go', ['token' => $this->bag->token, 's' => 'email', 'r' => $this->room->code, 'e' => $carla->token]))->assertRedirect($this->bag->link);
        $this->get(route('go', ['token' => $this->shoes->token, 's' => 'facebook']))->assertRedirect($this->shoes->link);
        $this->event($this->shoes, ['source' => 'stage', 'room_id' => $this->room->id], now()->subDays(40));
    }

    private function report(array $query = [], ?User $as = null)
    {
        return $this->actingAs($as ?? $this->seller)->get(route('products.reports', $query))->assertOk();
    }

    public function test_the_report_counts_clicks_and_codes_by_day_product_source_and_meeting(): void
    {
        $this->sell();

        $page = $this->report();
        $report = $page->viewData('report');
        $this->assertSame(['clicks' => 3, 'people' => 1, 'codes' => 1, 'known' => 2], $report['totals']); // one browser here, counted once
        $this->assertSame([['Running shoes', 2, 1], ['Woven bag', 1, 0]], array_map(fn ($p) => [$p['name'], $p['clicks'], $p['codes']], $report['products']));
        $this->assertEqualsCanonicalizing([['In the meeting', 1], ['E-mail', 1], ['Facebook', 1]], array_map(fn ($s) => [$s['name'], $s['n']], $report['sources']['clicks']));
        $this->assertSame([['LemonJuice chat', 1]], array_map(fn ($s) => [$s['name'], $s['n']], $report['sources']['codes']));
        $this->assertSame([['Friday live sale', 2, 1], ['Outside a meeting (a shared link)', 1, 0]], array_map(fn ($r) => [$r['title'], $r['clicks'], $r['codes']], $report['rooms']));
        $this->assertSame(1, $report['anonymous']);
        $this->assertCount(30, $report['series']);
        $this->assertSame(['clicks' => 3, 'codes' => 1], array_intersect_key(end($report['series']), ['clicks' => 0, 'codes' => 0]));
        $page->assertSee('Clicks and codes by day')->assertSee('Running shoes')->assertSee('Friday live sale')->assertSee('Carla Cruz');

        $all = $this->report(['range' => 'all'])->viewData('report');
        $this->assertSame(4, $all['totals']['clicks']);
        $this->assertNull($all['before']);
        $this->assertGreaterThanOrEqual(41, count($all['series']));
    }

    public function test_each_number_is_compared_with_the_same_time_just_before(): void
    {
        foreach (range(1, 3) as $n) {
            $this->event($this->shoes);
        }
        $this->event($this->shoes, ['kind' => 'code', 'source' => 'chat']);
        $this->event($this->shoes, [], now()->subDays(10));

        $page = $this->report(['range' => '7']);
        $this->assertSame(1, $page->viewData('report')['before']['clicks']);
        $page->assertSee('200% more than the 7 days before')->assertSee('None in the 7 days before');
        $this->assertSame(['text' => '50% fewer than the 7 days before', 'tone' => 'down'], ProductReports::change(2, 4, '7 days'));
    }

    public function test_a_product_or_a_meeting_narrows_everything_and_another_accounts_ids_are_ignored(): void
    {
        $this->sell();

        $bag = $this->report(['product' => $this->bag->id])->viewData('report');
        $this->assertSame(['clicks' => 1, 'codes' => 0], array_intersect_key($bag['totals'], ['clicks' => 0, 'codes' => 0]));
        $this->assertSame(['Woven bag'], array_column($bag['products'], 'name'));

        $room = $this->report(['room' => $this->room->id])->viewData('report');
        $this->assertSame(2, $room['totals']['clicks']);
        $this->assertSame(['Friday live sale'], array_column($room['rooms'], 'title'));

        $other = User::factory()->onPlan('starter')->create();
        $theirs = Product::factory()->for($other)->create();
        $theirRoom = $this->meetRoom($other);
        $page = $this->report(['product' => $theirs->id, 'room' => $theirRoom->id, 'range' => 'nonsense']);
        $this->assertSame(['range' => '30', 'product' => null, 'room' => null], $page->viewData('filters'));
        $this->assertSame(3, $page->viewData('report')['totals']['clicks']);
    }

    public function test_who_clicked_is_one_row_per_person_and_product_and_downloads_as_a_spreadsheet(): void
    {
        $this->sell();
        $sly = MeetRegistration::create(['roomId' => $this->room->id, 'token' => MeetRegistration::newToken(), 'name' => '=HYPERLINK("x")', 'email' => 'sly@example.com']);
        $this->get(route('go', ['token' => $this->bag->token, 's' => 'email', 'r' => $this->room->code, 'e' => $sly->token]));

        $people = $this->report()->viewData('people');
        $rows = collect($people->items())->map(fn ($r) => [$r['name'], $r['product']['name'], $r['clicks'], $r['codes'], $r['where']])->all();
        $this->assertSame([
            ['=HYPERLINK("x")', 'Woven bag', 1, 0, ['E-mail']],
            ['Carla Cruz', 'Woven bag', 1, 0, ['E-mail']],
            ['Bea', 'Running shoes', 1, 1, ['LemonJuice chat', 'In the meeting']],
        ], $rows);

        $csv = $this->actingAs($this->seller)->get(route('products.reports.export'))->assertOk()->assertHeader('content-type', 'text/csv; charset=utf-8')->streamedContent();
        $this->assertStringContainsString('Name,E-mail,Product,Code,Clicks,"Typed the code",Where,Meeting', $csv);
        $this->assertStringContainsString('"Carla Cruz",carla@example.com,"Woven bag",BAG1,1,0,E-mail,"Friday live sale"', $csv);
        $this->assertStringContainsString("\"'=HYPERLINK(\"\"x\"\")\"", $csv);
    }

    public function test_nobody_sees_another_accounts_clicks(): void
    {
        $this->sell();
        $other = User::factory()->onPlan('starter')->create();

        $report = $this->report([], $other)->assertDontSee('Carla Cruz')->assertDontSee('Running shoes')->assertSee('No clicks or codes')->viewData('report');
        $this->assertSame(0, $report['totals']['clicks']);
        $this->assertSame(0, $this->report([], $other)->viewData('people')->total());
        $this->assertStringNotContainsString('Carla', $this->actingAs($other)->get(route('products.reports.export'))->streamedContent());
    }

    public function test_a_free_account_keeps_its_report_and_is_shown_the_plans(): void
    {
        $this->sell();
        $this->seller->forceFill(['plan' => 'free', 'plan_ends_at' => null])->save();

        $this->report([], $this->seller->fresh())->assertSee('Selling is on the Starter plan')->assertSee('Running shoes');
    }

    public function test_codes_are_counted_for_the_reports_and_no_orders_list_is_kept(): void
    {
        $bea = $this->joinAsGuest($this->room, 'Bea');
        $this->postJson(route('meet-api.chat'), ['body' => 'SHOES1 po'], $this->peerHeaders($bea))->assertOk();

        $this->assertSame(1, ProductEvent::where('kind', 'code')->count());
        $this->assertSame(0, DB::table('orders')->count());
        $this->actingAs($this->seller)->get('/products/orders')->assertNotFound();
        $this->actingAs($this->seller)->get(route('products.index'))->assertOk()->assertSee(route('products.reports'))->assertDontSee('Orders');
    }

    public function test_every_comment_that_asks_counts_even_when_no_replies_are_left(): void
    {
        StreamApp::factory()->for($this->seller)->youtube()->create();
        $channel = StreamDestination::factory()->for($this->seller)->youtubeChannel()->create();
        LiveStream::factory()->for($this->seller)->to($channel)->create(['room_id' => $this->room->id]);
        $messages = array_map(fn (int $n) => [
            'id' => 'm'.$n,
            'snippet' => ['type' => 'textMessageEvent', 'displayMessage' => 'mine SHOES1', 'publishedAt' => '2026-12-22T10:00:00Z'],
            'authorDetails' => ['displayName' => 'Viewer '.$n, 'channelId' => 'UCviewer'.str_pad((string) $n, 16, '0', STR_PAD_LEFT), 'isChatOwner' => false],
        ], range(1, 10));
        Http::fake([
            'www.googleapis.com/youtube/v3/liveBroadcasts*' => Http::response(['items' => [['id' => 'video-1', 'snippet' => ['liveChatId' => 'chat-1']]]]),
            'www.googleapis.com/youtube/v3/liveChat/messages*' => fn (Request $r) => $r->method() === 'POST'
                ? Http::response(['id' => 'reply'])
                : Http::response(['pollingIntervalMillis' => 5000, 'items' => $messages]),
            'www.googleapis.com/youtube/v3/videos*' => Http::response(['items' => []]),
        ]);

        $this->actingAs($this->seller)->getJson(route('meet.comments', ['code' => $this->room->code]))->assertOk();

        $this->assertSame(10, ProductEvent::where('kind', 'code')->where('source', 'youtube')->count());
        $this->assertSame(2, LiveComment::where('product_code', 'SHOES1')->whereNull('sent')->count()); // the ones past the replies this read allows
        $this->assertSame(10, $this->report()->viewData('report')['totals']['codes']);
    }

    public function test_a_meeting_report_links_to_its_product_charts(): void
    {
        $this->joinAsGuest($this->room, 'Bea'); // the meeting ran
        $this->event($this->shoes, ['room_id' => $this->room->id, 'source' => 'stage']);

        $this->actingAs($this->seller)->get(route('meetings.show', $this->room->id))->assertOk()
            ->assertSee(route('products.reports', ['room' => $this->room->id, 'range' => 'all']));
    }

    public function test_axis_steps_are_round_numbers(): void
    {
        $this->assertSame([0, 1], ProductReports::ticks(0));
        $this->assertSame([0, 1, 2, 3], ProductReports::ticks(3));
        $this->assertSame([0, 2, 4, 6, 8], ProductReports::ticks(7));
        $this->assertSame([0, 5, 10, 15, 20, 25], ProductReports::ticks(23));
        $this->assertSame([0, 20, 40, 60], ProductReports::ticks(60));
        $this->assertSame([0, 2000, 4000, 6000, 8000], ProductReports::ticks(7200));
    }
}
