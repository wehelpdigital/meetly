<?php

namespace Tests\Feature\Selling;

use App\Models\LiveStream;
use App\Models\MeetRoom;
use App\Models\Order;
use App\Models\Product;
use App\Models\StreamApp;
use App\Models\StreamDestination;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Meet\MakesMeetings;
use Tests\TestCase;

/**
 * The orders list of live selling: everyone who typed a product's code in the meeting's chat or in a YouTube
 * or Facebook comment, one row per person and product with how many times, marked paid, shipped or
 * cancelled by the seller (paid takes from the product's stock), and downloaded as a spreadsheet.
 */
class OrdersTest extends TestCase
{
    use MakesMeetings;
    use RefreshDatabase;

    private User $seller;

    private MeetRoom $room;

    private Product $shoes;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->seller = User::factory()->onPlan('starter')->create();
        $this->room = $this->meetRoom($this->seller, ['title' => 'Friday live sale']);
        $this->shoes = Product::factory()->for($this->seller)->create(['code' => 'SHOES1', 'name' => 'Running shoes', 'price' => '₱1,299', 'stock' => 5]);
    }

    private function chat(array $guest, string $body)
    {
        return $this->postJson(route('meet-api.chat'), ['body' => $body], $this->peerHeaders($guest))->assertOk();
    }

    private function order(?Product $product = null, array $attributes = []): Order
    {
        return Order::factory()->for($product ?? $this->shoes)->create(['room_id' => $this->room->id, 'user_id' => ($product ?? $this->shoes)->user_id] + $attributes);
    }

    private function update(Order $order, array $changes, ?User $as = null)
    {
        return $this->actingAs($as ?? $this->seller)->putJson(route('products.orders.update', $order->id), $changes);
    }

    public function test_codes_typed_in_the_chat_become_one_order_per_person_with_how_many_times(): void
    {
        $bea = $this->joinAsGuest($this->room, 'Bea');
        $carlo = $this->joinAsGuest($this->room, 'Carlo');

        $this->chat($bea, 'mine SHOES1');
        $this->chat($bea, 'shoes1 po, 2 pairs');
        $this->chat($carlo, 'SHOES1');

        $orders = Order::orderBy('id')->get();
        $this->assertSame([['Bea', 2, 'chat', 'shoes1 po, 2 pairs'], ['Carlo', 1, 'chat', 'SHOES1']], $orders->map(fn (Order $o) => [$o->name, $o->times, $o->source, $o->last_message])->all());
        $this->assertSame([1, 1], $orders->pluck('quantity')->all());
        $this->assertSame(['new', 'new'], $orders->pluck('status')->all());
        $this->assertSame($this->room->id, $orders[0]->room_id);
    }

    public function test_codes_make_no_orders_in_a_free_accounts_meeting(): void
    {
        $free = User::factory()->create();
        $room = $this->meetRoom($free);
        Product::factory()->for($free)->create(['code' => 'BAG1']);

        $this->chat($this->joinAsGuest($room, 'Bea'), 'BAG1');

        $this->assertSame(0, Order::count());
    }

    public function test_codes_in_youtube_comments_become_orders_with_a_link_to_the_channel(): void
    {
        StreamApp::factory()->for($this->seller)->youtube()->create();
        $channel = StreamDestination::factory()->for($this->seller)->youtubeChannel()->create();
        LiveStream::factory()->for($this->seller)->to($channel)->create(['room_id' => $this->room->id]);
        $message = fn (string $id, string $author, string $channelId, string $text) => [
            'id' => $id,
            'snippet' => ['type' => 'textMessageEvent', 'displayMessage' => $text, 'publishedAt' => '2026-12-22T10:00:00Z'],
            'authorDetails' => ['displayName' => $author, 'channelId' => $channelId, 'isChatOwner' => false],
        ];
        Http::fake([
            'www.googleapis.com/youtube/v3/liveBroadcasts*' => Http::response(['items' => [['id' => 'video-1', 'snippet' => ['liveChatId' => 'chat-1']]]]),
            'www.googleapis.com/youtube/v3/liveChat/messages*' => fn (Request $r) => $r->method() === 'POST'
                ? Http::response(['id' => 'mine'])
                : Http::response(['pollingIntervalMillis' => 5000, 'items' => [
                    $message('m1', 'Ana', 'UCanaChannel0000000000aa', 'mine SHOES1'),
                    $message('m2', 'Ana', 'UCanaChannel0000000000aa', 'SHOES1 again'),
                    $message('m3', 'Ben', 'UCbenChannel0000000000bb', 'shoes1'),
                ]]),
            'www.googleapis.com/youtube/v3/videos*' => Http::response(['items' => []]),
        ]);

        $this->actingAs($this->seller)->getJson(route('meet.comments', ['code' => $this->room->code]))->assertOk();

        $orders = Order::orderBy('id')->get();
        $this->assertSame([['Ana', 2, 'youtube'], ['Ben', 1, 'youtube']], $orders->map(fn (Order $o) => [$o->name, $o->times, $o->source])->all());
        $this->assertSame('https://www.youtube.com/channel/UCanaChannel0000000000aa', $orders[0]->profile_url);
    }

    public function test_marking_an_order_paid_takes_from_the_stock_and_undoing_it_puts_it_back(): void
    {
        $order = $this->order(null, ['quantity' => 2]);

        $this->update($order, ['status' => 'paid'])->assertOk()->assertJsonPath('data.status', 'paid')->assertJsonPath('data.product.stock', 3);
        $this->assertNotNull($order->fresh()->paid_at);

        $this->update($order, ['status' => 'shipped'])->assertOk()->assertJsonPath('data.product.stock', 3);
        $this->assertNotNull($order->fresh()->shipped_at);

        $this->update($order, ['quantity' => 4])->assertOk()->assertJsonPath('data.quantity', 4)->assertJsonPath('data.product.stock', 1);

        $this->update($order, ['status' => 'cancelled'])->assertOk()->assertJsonPath('data.product.stock', 5);
        $this->assertNull($order->fresh()->paid_at);
        $this->assertSame(0, $order->fresh()->stock_taken);
    }

    public function test_a_paid_order_never_takes_more_than_is_left(): void
    {
        $this->shoes->forceFill(['stock' => 1])->save();
        $order = $this->order(null, ['quantity' => 3]);

        $this->update($order, ['status' => 'paid'])->assertOk()->assertJsonPath('data.product.stock', 0);
        $this->assertSame(1, $order->fresh()->stock_taken);

        $this->update($order, ['status' => 'new'])->assertOk()->assertJsonPath('data.product.stock', 1);
    }

    public function test_a_product_without_a_stock_count_is_not_counted(): void
    {
        $bag = Product::factory()->for($this->seller)->create(['stock' => null]);
        $order = $this->order($bag);

        $this->update($order, ['status' => 'paid'])->assertOk()->assertJsonPath('data.product.stock', null);
        $this->assertNull($bag->fresh()->stock);
    }

    public function test_a_note_is_kept_and_cleared(): void
    {
        $order = $this->order();

        $this->update($order, ['note' => 'Size 8, blue. <b>Cebu</b>'])->assertOk()->assertJsonPath('data.note', 'Size 8, blue. Cebu');
        $this->update($order, ['note' => ''])->assertOk()->assertJsonPath('data.note', null);
    }

    /** @return array<string, array{0: array<string, mixed>}> */
    public static function badChanges(): array
    {
        return [
            'no such status' => [['status' => 'lost']],
            'none' => [['quantity' => 0]],
            'too many' => [['quantity' => 5000]],
            'a long note' => [['note' => str_repeat('a', 501)]],
        ];
    }

    #[DataProvider('badChanges')]
    public function test_a_change_that_makes_no_sense_is_refused(array $changes): void
    {
        $order = $this->order();

        $this->update($order, $changes)->assertStatus(422)->assertJsonPath('success', false);
        $this->assertSame(['new', 1], [$order->fresh()->status, $order->fresh()->quantity]);
    }

    public function test_nobody_changes_another_sellers_orders(): void
    {
        $theirs = $this->order(Product::factory()->create(['stock' => 3]));

        $this->update($theirs, ['status' => 'paid'])->assertNotFound();
        $this->actingAs($this->seller)->postJson(route('products.orders.bulk'), ['ids' => [$theirs->id], 'status' => 'paid'])->assertOk()->assertJsonPath('data', []);
        $this->assertSame('new', $theirs->fresh()->status);
        $this->actingAs($this->seller)->get(route('products.orders'))->assertOk()->assertDontSee($theirs->name);
    }

    public function test_several_orders_are_marked_at_once(): void
    {
        $a = $this->order(null, ['name' => 'Ana']);
        $b = $this->order(null, ['name' => 'Ben']);

        $this->actingAs($this->seller)->postJson(route('products.orders.bulk'), ['ids' => [$a->id, $b->id], 'status' => 'paid'])
            ->assertOk()->assertJsonPath('message', '2 orders saved.')->assertJsonPath('data.1.product.stock', 3);
        $this->assertSame(3, $this->shoes->fresh()->stock);
    }

    public function test_the_list_shows_orders_with_their_counts_and_filters(): void
    {
        $this->order(null, ['name' => 'Ana Reyes', 'status' => 'paid', 'quantity' => 2]);
        $this->order(null, ['name' => 'Ben Cruz']);
        $other = $this->meetRoom($this->seller, ['title' => 'Monday sale']);
        Order::factory()->for($this->shoes)->fromFacebook()->create(['room_id' => $other->id, 'user_id' => $this->seller->id, 'name' => 'Cora Lim']);

        $this->actingAs($this->seller)->get(route('products.orders'))->assertOk()
            ->assertSee('3 orders')->assertSee('Ana Reyes')->assertSee('Cora Lim')->assertSee('₱2,598');
        $this->actingAs($this->seller)->get(route('products.orders', ['status' => 'paid']))->assertOk()->assertSee('Ana Reyes')->assertDontSee('Ben Cruz');
        $this->actingAs($this->seller)->get(route('products.orders', ['room' => $other->id]))->assertOk()->assertSee('Cora Lim')->assertDontSee('Ana Reyes');
        $this->actingAs($this->seller)->get(route('products.orders', ['source' => 'facebook', 'q' => 'cora']))->assertOk()->assertSee('1 order');
    }

    public function test_a_free_account_still_sees_its_orders_with_the_plans(): void
    {
        $this->seller->forceFill(['plan' => 'free'])->save();
        $this->order(null, ['name' => 'Ana Reyes']);

        $this->actingAs($this->seller->fresh())->get(route('products.orders'))->assertOk()->assertSee('Selling is on the Starter plan')->assertSee('Ana Reyes');
    }

    public function test_the_list_downloads_as_a_spreadsheet_that_never_runs_a_formula(): void
    {
        $this->order(null, ['name' => '=HYPERLINK("x")', 'note' => 'Size 8', 'status' => 'shipped', 'quantity' => 2, 'last_message' => 'mine SHOES1']);

        $csv = $this->actingAs($this->seller)->get(route('products.orders.export'))->assertOk()->assertHeader('content-type', 'text/csv; charset=utf-8')->streamedContent();

        $lines = array_map('str_getcsv', array_filter(explode("\n", trim(ltrim($csv, "\xEF\xBB\xBF")))));
        $this->assertSame('Name', $lines[0][0]);
        $this->assertSame(["'=HYPERLINK(\"x\")", 'Running shoes', 'SHOES1', '₱1,299', '2', 'Shipped', 'Size 8', 'mine SHOES1', 'Friday live sale'], [
            $lines[1][0], $lines[1][4], $lines[1][5], $lines[1][6], $lines[1][7], $lines[1][9], $lines[1][10], $lines[1][11], $lines[1][12],
        ]);
    }

    public function test_the_meetings_report_links_to_its_orders(): void
    {
        $this->chat($this->joinAsGuest($this->room, 'Bea'), 'SHOES1');

        $this->actingAs($this->seller)->get(route('meetings.show', $this->room->id))->assertOk()
            ->assertSee(route('products.orders', ['room' => $this->room->id]), false)->assertSee('1 order');
    }
}
