<?php

namespace Tests\Feature\Meet;

use App\Models\MeetRoom;
use App\Models\MeetSession;
use App\Models\Product;
use App\Models\User;
use App\Services\Media\MediaStorage;
use App\Services\Meet\MeetRooms;
use App\Services\Meet\WebinarCast;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Recordings\MakesRecordings;
use Tests\TestCase;

/**
 * A pre-recorded webinar on auto-pilot: the owner sets products, calls to action, comments and banners at
 * moments of its video (the webinar's page, Auto-pilot tab), the list is made safe, and the audience's feed and
 * the owner's room page carry it with the products filled in. Paid plans only.
 */
class AutopilotTest extends TestCase
{
    use MakesMeetings;
    use MakesRecordings;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        Storage::fake(MediaStorage::diskName());
        MeetRooms::flush();
        $this->freezeSecond();
        $this->withoutDefer();
    }

    /** A Starter owner's webinar that plays a 600-second video, starting in $startsIn seconds. */
    private function recordedWebinar(int $startsIn = 60, ?User $owner = null): MeetRoom
    {
        $owner ??= User::factory()->onPlan('starter')->create();
        $video = $this->makeMedia($owner, ['name' => 'Launch talk.mp4', 'durationMs' => 600_000]);

        return $this->webinarRoom($owner, [
            'webinarKind' => 'recorded',
            'videoMediaId' => $video->id,
            'videoSeconds' => 600,
            'scheduledAt' => now()->addSeconds($startsIn),
            'durationMinutes' => 10,
        ]);
    }

    /** @return array<string, mixed> */
    private function feed(MeetRoom $room): array
    {
        $run = MeetSession::where('roomId', $room->id)->latest('id')->firstOrFail();

        return json_decode(MediaStorage::disk()->get(WebinarCast::FOLDER.'/'.$run->castKey.'/feed.json'), true);
    }

    public function test_the_owner_sets_moments_of_the_video_and_they_are_made_safe(): void
    {
        $room = $this->recordedWebinar();
        $owner = User::findOrFail($room->usersId);
        $shoes = Product::factory()->for($owner)->create(['name' => 'Cloud Runner Shoes', 'price' => '₱1,299', 'stock' => 12]);
        $theirs = Product::factory()->create();

        $this->actingAs($owner)->putJson(route('meetings.autopilot', $room->id), ['cues' => [
            ['id' => 'b1', 'k' => 'banner', 'at' => 120, 'dur' => 20, 'text' => '<b>20% off tonight only</b>', 'mode' => 'ticker'],
            ['id' => 'p1', 'k' => 'product', 'at' => 30.27, 'dur' => 45, 'pid' => $shoes->id, 'style' => 'tag', 'look' => 'neon', 'anim' => 'zoom', 'pos' => 'tl', 'size' => 'xl', 'showStock' => 0, 'stockAnim' => 'heartbeat', 'sale' => '₱999'],
            ['id' => 'p2', 'k' => 'product', 'at' => 40, 'dur' => 20, 'pid' => $theirs->id],
            ['id' => 'p1', 'k' => 'cta', 'at' => 9999, 'dur' => 99, 't' => 'follow', 'title' => 'Follow us', 'handle' => '@shoes'],
            ['id' => 'bad id!', 'k' => 'comment', 'at' => -5, 'dur' => 1, 'name' => '', 'body' => 'Love these! Where can I buy?', 'src' => 'youtube'],
            ['id' => 'c2', 'k' => 'comment', 'at' => 50, 'body' => '   '],
            ['id' => 'x1', 'k' => 'poll', 'at' => 10],
            'not a cue',
        ]])->assertOk()->assertJsonPath('message', 'Auto-pilot saved.');

        $cues = $room->fresh()->autopilot;
        $this->assertSame(['comment', 'product', 'banner', 'cta'], array_column($cues, 'k'), 'sorted by their moment; not theirs, empty and unknown left out');
        [$comment, $product, $banner, $cta] = $cues;

        $this->assertSame(['c5', 0.0, 3, 'Viewer', 'youtube', 'rise', 'bl'], [$comment['id'], (float) $comment['at'], $comment['dur'], $comment['name'], $comment['src'], $comment['anim'], $comment['pos']]);
        $this->assertSame(
            ['p1', 30.3, 45, $shoes->id, 'tag', 'light', 'zoom', 'tl', 'm', 0, 'heartbeat', '₱999'],
            [$product['id'], (float) $product['at'], $product['dur'], $product['pid'], $product['style'], $product['look'], $product['anim'], $product['pos'], $product['size'], $product['showStock'], $product['stockAnim'], $product['sale']],
        );
        $this->assertSame(['20% off tonight only', 'ticker'], [$banner['text'], $banner['mode']]);
        $this->assertSame(['p1x', 599.0, 30, 'follow', '@shoes', 'br'], [$cta['id'], (float) $cta['at'], $cta['dur'], $cta['t'], $cta['handle'], $cta['pos']], 'a second p1 gets an id of its own; past the end: its last second; a call to action stays 30 seconds at most');

        // all of them taken off
        $this->putJson(route('meetings.autopilot', $room->id), ['cues' => []])->assertOk()->assertJsonPath('message', 'Auto-pilot is off.');
        $this->assertNull($room->fresh()->autopilot);
    }

    /** @param  array<string, mixed>  $body */
    #[DataProvider('badSaves')]
    public function test_only_its_owner_on_a_paid_plan_sets_a_pre_recorded_webinars_moments(string $who, array $body, int $status, string $message): void
    {
        $room = $this->recordedWebinar(owner: $who === 'free' ? User::factory()->onPlan('free')->create() : null);
        if ($who === 'live webinar') {
            $room->forceFill(['webinarKind' => 'live', 'videoMediaId' => null, 'videoSeconds' => null])->save();
        }
        $user = $who === 'someone else' ? User::factory()->onPlan('starter')->create() : User::findOrFail($room->usersId);

        $response = $this->actingAs($user)->putJson(route('meetings.autopilot', $room->id), $body)->assertStatus($status);
        if ($message !== '') {
            $response->assertJsonPath('message', $message);
        }
        $this->assertNull($room->fresh()->autopilot);
    }

    /** @return array<string, array{string, array<string, mixed>, int, string}> */
    public static function badSaves(): array
    {
        $cue = ['id' => 'b1', 'k' => 'banner', 'at' => 5, 'dur' => 10, 'text' => 'Hello'];

        return [
            'someone else’s webinar' => ['someone else', ['cues' => [$cue]], 404, ''],
            'a free account' => ['free', ['cues' => [$cue]], 402, 'Pre-recorded webinars are on the Starter plan. Upgrade in Billing to use them.'],
            'a live webinar' => ['live webinar', ['cues' => [$cue]], 422, 'Auto-pilot is for pre-recorded webinars.'],
            'no list' => ['owner', [], 422, 'The cues field must be present.'],
            'too many' => ['owner', ['cues' => array_fill(0, 61, $cue)], 422, 'A webinar can have up to 60 moments.'],
        ];
    }

    public function test_the_audience_and_the_owners_stage_get_the_moments_with_the_products_filled_in(): void
    {
        $room = $this->recordedWebinar(startsIn: 0);
        $owner = User::findOrFail($room->usersId);
        $shoes = Product::factory()->for($owner)->create(['name' => 'Cloud Runner Shoes', 'price' => '₱1,299', 'old_price' => '₱1,599', 'button_text' => 'Get it', 'code' => 'SHOES1', 'stock' => 12]);
        $gone = Product::factory()->for($owner)->create();
        $room->forceFill(['autopilot' => [
            ['id' => 'p1', 'k' => 'product', 'at' => 30, 'dur' => 45, 'pid' => $shoes->id, 'style' => 'card', 'look' => 'light', 'anim' => 'slide', 'pos' => 'br', 'size' => 'm', 'showStock' => 1, 'stockAnim' => 'pulse', 'sale' => '₱999'],
            ['id' => 'p2', 'k' => 'product', 'at' => 40, 'dur' => 20, 'pid' => $gone->id, 'style' => 'card', 'look' => 'light', 'anim' => 'slide', 'pos' => 'br', 'size' => 'm', 'showStock' => 1, 'stockAnim' => 'pulse', 'sale' => ''],
            ['id' => 'b1', 'k' => 'banner', 'at' => 60, 'dur' => 20, 'text' => 'Free shipping tonight', 'mode' => 'bar'],
        ]])->save();
        $gone->delete();

        $this->joinAsGuest($room, 'Ana');
        $cues = $this->feed($room)['cues'];
        $this->assertSame(['p1', 'b1'], array_column($cues, 'id'), 'a product deleted since is left out');
        $this->assertSame(['Cloud Runner Shoes', '₱1,299', 'SHOES1', 12, '₱999'], [$cues[0]['name'], $cues[0]['price'], $cues[0]['code'], $cues[0]['stock'], $cues[0]['sale']]);
        $this->assertSame(['₱1,599', 1, 'Get it'], [$cues[0]['was'], $cues[0]['pct'], $cues[0]['btn']], 'the discount and the button words');
        $this->assertStringContainsString('/go/'.$shoes->token, $cues[0]['url']);
        $this->assertStringContainsString('r='.$room->code, $cues[0]['url']);

        $this->actingAs($owner)->get(route('room', $room->code))->assertOk()
            ->assertViewHas('config', fn (array $c) => array_column($c['webinar']['recorded']['cues'], 'id') === ['p1', 'b1']);

        // saved while it plays: the audience's feed has the new list within a few seconds
        $this->travel(5)->seconds();
        $this->putJson(route('meetings.autopilot', $room->id), ['cues' => [['id' => 'b2', 'k' => 'banner', 'at' => 90, 'dur' => 15, 'text' => 'Last chance']]])->assertOk();
        $this->assertSame(['b2'], array_column($this->feed($room)['cues'], 'id'));

        // the owner's plan no longer has them: they stop showing
        $owner->forceFill(['plan' => 'free', 'plan_ends_at' => null])->save();
        $this->travel(5)->seconds();
        $this->joinAsGuest($room, 'Ben');
        $this->travel(10)->seconds();
        $this->poll($this->joinAsGuest($room, 'Cara'))->assertOk();
        $this->assertSame([], $this->feed($room)['cues']);
    }

    public function test_a_pre_recorded_webinars_page_has_an_auto_pilot_tab(): void
    {
        $room = $this->recordedWebinar();
        $owner = User::findOrFail($room->usersId);
        Product::factory()->for($owner)->create(['name' => 'Cloud Runner Shoes']);

        $this->actingAs($owner)->get(route('meetings.show', $room->id))->assertOk()
            ->assertSee('data-tab="autopilot"', false)
            ->assertSee('Cloud Runner Shoes')
            ->assertViewHas('autopilot', fn (array $a) => $a['paid'] && $a['seconds'] === 600 && $a['save'] === route('meetings.autopilot', $room->id) && str_contains($a['video']['url'], (string) $room->videoMediaId));

        $live = $this->webinarRoom($owner, ['webinarKind' => 'live']);
        $this->get(route('meetings.show', $live->id))->assertOk()->assertDontSee('data-tab="autopilot"', false);
    }
}
