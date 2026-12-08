<?php

namespace Tests\Feature\Usage;

use App\Models\HourCredit;
use App\Models\User;
use App\Services\Usage\UsageMeter;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class UsageMeterTest extends TestCase
{
    use RefreshDatabase;

    private UsageMeter $meter;

    protected function setUp(): void
    {
        parent::setUp();
        $this->meter = app(UsageMeter::class);
    }

    public function test_cycles_run_monthly_from_the_plan_start(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-03-20 10:00'));
        $user = User::factory()->create(['plan' => 'pro', 'plan_started_at' => '2026-01-05 09:00', 'plan_ends_at' => '2026-12-05 09:00']);

        [$start, $end] = $this->meter->cycle($user);

        $this->assertSame('2026-03-05', $start->toDateString());
        $this->assertSame('2026-04-05', $end->toDateString());
    }

    public function test_large_room_minutes_count_only_time_spent_on_livekit_this_cycle(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-03-20 10:00'));
        $user = User::factory()->create(['plan' => 'pro', 'plan_started_at' => '2026-03-01 00:00', 'plan_ends_at' => '2026-04-01 00:00']);
        $room = $this->room($user, 'livekit');

        $this->attend($room, '2026-03-10 10:00', 30 * 60, 'livekit');
        $this->attend($room, '2026-03-10 10:00', 90, 'livekit');            // 1.5 min → rounds up overall
        $this->attend($room, '2026-02-25 10:00', 60 * 60, 'livekit');       // last cycle
        $this->attend($this->room($user, 'p2p'), '2026-03-10 10:00', 600, 'p2p'); // small rooms are free
        // A room that moved to LiveKit for 10 of this person's 40 minutes: only those 10 count.
        $this->attend($room, '2026-03-11 10:00', 40 * 60, 'p2p', 10 * 60);

        $large = $this->meter->largeRoom($user);

        $this->assertSame(42, $large['used']);
        $this->assertSame((int) config('plans.plans.pro.largeRoomMinutes'), $large['cap']);
        $this->assertSame($large['cap'] - 42, $large['left']);
    }

    public function test_starter_large_rooms_are_paid_with_credits_and_carry_over(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-02-10 10:00'));
        $user = User::factory()->create(['plan' => 'starter', 'plan_started_at' => '2026-02-01 00:00', 'plan_ends_at' => '2027-02-01 00:00']);
        $this->lot($user, 100, '2027-02-01');

        $room = $this->room($user, 'livekit');
        $this->attend($room, '2026-02-12 10:00', 30 * 60, 'livekit');   // 12 people × 2.5 h would be 30 credits;
        $this->attend($room, '2026-02-12 10:00', 45 * 60, 'livekit');   // here: 75 attendee-minutes

        $this->assertSame(100 * 60 - 75, $this->meter->creditMinutesLeft($user));
        $this->assertSame(98.7, $this->meter->creditsLeft($user));
        $this->assertSame($this->meter->creditMinutesLeft($user), $this->meter->largeRoomMinutesLeft($user));

        // Next cycle: February's use is settled into the lot once, and still counts.
        $this->travelTo(CarbonImmutable::parse('2026-03-05 10:00'));
        $this->assertSame(100 * 60 - 75, $this->meter->creditMinutesLeft($user));
        $this->assertSame(75, HourCredit::firstOrFail()->used_minutes);
        $this->meter->creditMinutesLeft($user);
        $this->assertSame(75, HourCredit::firstOrFail()->used_minutes, 'Settling twice must not charge twice.');
    }

    public function test_credits_are_spent_oldest_expiring_first_and_expired_lots_do_not_count(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-06-10 10:00'));
        $user = User::factory()->create(['plan' => 'starter', 'plan_started_at' => '2026-06-01 00:00', 'plan_ends_at' => '2026-07-01 00:00']);
        $late = $this->lot($user, 10, '2027-06-01');
        $soon = $this->lot($user, 2, '2026-08-01');
        $this->lot($user, 50, '2026-06-05');   // expired before this cycle's use: never counts

        $this->attend($this->room($user, 'livekit'), '2026-06-09 10:00', 3 * 3600, 'livekit');

        $large = $this->meter->largeRoom($user);
        $lots = collect($large['lots'])->keyBy('id');

        $this->assertSame(0, $lots[$soon->id]['left'], 'The lot expiring first is used up first.');
        $this->assertSame(10 * 60 - 60, $lots[$late->id]['left']);
        $this->assertSame(9 * 60, $large['creditLeft']);
        $this->assertCount(2, $large['lots'], 'Expired lots are not listed.');
    }

    public function test_a_lot_that_expires_mid_cycle_only_pays_for_use_before_it_expired(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-06-02 10:00'));
        $user = User::factory()->create(['plan' => 'starter', 'plan_started_at' => '2026-06-01 00:00', 'plan_ends_at' => '2026-07-01 00:00']);
        $expiring = $this->lot($user, 5, '2026-06-15');
        $fresh = $this->lot($user, 10, '2027-06-01');
        $room = $this->room($user, 'livekit');

        $this->attend($room, '2026-06-10 10:00', 60 * 60, 'livekit');   // before the first lot expires
        $this->attend($room, '2026-06-20 10:00', 120 * 60, 'livekit');  // after

        $this->travelTo(CarbonImmutable::parse('2026-06-25 10:00'));
        $this->assertSame(10 * 60 - 120, $this->meter->creditMinutesLeft($user));

        $this->travelTo(CarbonImmutable::parse('2026-07-02 10:00'));
        $this->meter->creditMinutesLeft($user);
        $this->assertSame(60, $expiring->fresh()->used_minutes);
        $this->assertSame(120, $fresh->fresh()->used_minutes);
    }

    public function test_only_paid_accounts_with_credits_and_livekit_can_use_credits(): void
    {
        config(['meetly.livekit.url' => '']);
        $paid = User::factory()->onPlan('starter')->create();
        $this->lot($paid, 20, now()->addYear()->toDateTimeString());

        $this->assertFalse($this->meter->canUseCredits($paid), 'LiveKit is not configured.');

        config(['meetly.livekit.url' => 'wss://example.livekit.cloud', 'meetly.livekit.api_key' => 'key', 'meetly.livekit.api_secret' => str_repeat('s', 32)]);
        $this->assertTrue($this->meter->canUseCredits($paid));
        $this->assertSame(20.0, $this->meter->creditsLeft($paid));

        $noCredits = User::factory()->onPlan('starter')->create();
        $this->assertFalse($this->meter->canUseCredits($noCredits));

        $lapsed = User::factory()->create(['plan' => 'starter', 'plan_started_at' => now()->subMonths(2), 'plan_ends_at' => now()->subDay()]);
        $this->lot($lapsed, 20, now()->addYear()->toDateTimeString());
        $this->assertFalse($this->meter->canUseCredits($lapsed), 'Credits stay, but need a running subscription.');
        $this->assertSame(20.0, $this->meter->creditsLeft($lapsed));

        config(['plans.credits.enabled' => false]);
        $this->assertFalse($this->meter->canUseCredits($paid));
    }

    public function test_summary_lists_credits_left_lots_and_use_this_cycle(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-06-10 10:00'));
        $user = User::factory()->create(['plan' => 'starter', 'plan_started_at' => '2026-06-01 00:00', 'plan_ends_at' => '2026-07-01 00:00']);
        $this->lot($user, 30, '2027-06-01');
        $this->attend($this->room($user, 'livekit'), '2026-06-09 10:00', 90 * 60, 'livekit');

        $credits = $this->meter->summary($user)['credits'];

        $this->assertTrue($credits['canBuy']);
        $this->assertSame(28.5, $credits['left']);
        $this->assertSame(1.5, $credits['used']);
        $this->assertCount(1, $credits['lots']);
        $this->assertSame(30.0, $credits['lots'][0]['credits']);
        $this->assertSame('2027-06-01', $credits['lots'][0]['expiresAt']->toDateString());
        $this->assertFalse($this->meter->summary(User::factory()->create())['credits']['canBuy']);
    }

    public function test_hour_credits_cover_overage_and_carry_over_between_cycles(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-02-10 10:00'));
        $user = User::factory()->create(['plan' => 'pro', 'plan_started_at' => '2026-02-01 00:00', 'plan_ends_at' => '2026-12-01 00:00']);
        $cap = (int) config('plans.plans.pro.largeRoomMinutes');
        $this->lot($user, 10, '2026-05-01');

        // February: 100 minutes over the monthly hours.
        $room = $this->room($user, 'livekit');
        $this->attend($room, '2026-02-12 10:00', ($cap + 100) * 60, 'livekit');

        $this->travelTo(CarbonImmutable::parse('2026-02-20 10:00'));
        $feb = $this->meter->largeRoom($user);
        $this->assertSame(0, max(0, $cap - $feb['used']));
        $this->assertSame(500, $feb['creditLeft'], 'Overage this cycle is taken from the credit for display.');

        // March: February's overage is settled into the credit once; March starts with the full monthly hours.
        $this->travelTo(CarbonImmutable::parse('2026-03-03 10:00'));
        $mar = $this->meter->largeRoom($user);
        $this->assertSame(0, $mar['used']);
        $this->assertSame(500, $mar['creditLeft']);
        $this->assertSame($cap + 500, $mar['left']);
        $this->assertSame(100, HourCredit::firstOrFail()->used_minutes);

        $this->meter->largeRoom($user);
        $this->assertSame(100, HourCredit::firstOrFail()->used_minutes, 'Settling twice must not charge twice.');
    }

    public function test_only_the_retired_pro_and_business_plans_include_large_rooms(): void
    {
        config(['meetly.livekit.url' => 'wss://example.livekit.cloud', 'meetly.livekit.api_key' => 'key', 'meetly.livekit.api_secret' => str_repeat('s', 32)]);

        $this->assertFalse($this->meter->canUseLargeRooms(User::factory()->create()));
        $this->assertFalse($this->meter->canUseLargeRooms(User::factory()->onPlan('starter')->create()));
        $this->assertTrue($this->meter->canUseLargeRooms(User::factory()->onPlan('pro')->create()));

        $business = User::factory()->onPlan('business')->create();
        $this->assertSame(10, $this->meter->maxPeople($business, 'p2p'));
        $this->assertSame((int) config('plans.plans.business.maxParticipants'), $this->meter->maxPeople($business, 'livekit'));
        $this->assertSame(3, $this->meter->maxPeople(User::factory()->create(), 'p2p'));
    }

    public function test_storage_quota_counts_live_files(): void
    {
        $user = User::factory()->create();
        $cap = $this->meter->storageCapBytes($user);

        DB::table('meet_media')->insert($this->media($user, 1024 * 1024));
        DB::table('meet_media')->insert($this->media($user, 5 * 1024 * 1024, 'deleted'));

        $this->assertSame(1024 * 1024, $this->meter->storageUsedBytes($user));
        $this->assertTrue($this->meter->canStore($user, $cap - 1024 * 1024));
        $this->assertFalse($this->meter->canStore($user, $cap));
    }

    private function room(User $user, string $engine): int
    {
        return DB::table('meet_rooms')->insertGetId([
            'usersId' => $user->id, 'code' => Str::lower(Str::random(10)), 'title' => 'Test room', 'engine' => $engine,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** One visit; $livekitSeconds defaults to all of it in a LiveKit room and none in a peer-to-peer one. */
    private function attend(int $roomId, string $joinedAt, int $seconds, string $engine, ?int $livekitSeconds = null): void
    {
        DB::table('meet_participants')->insert([
            'roomId' => $roomId, 'engine' => $engine, 'peerId' => (string) Str::uuid(), 'secretHash' => str_repeat('0', 64),
            'name' => 'Guest', 'status' => 'left', 'joinedAt' => $joinedAt, 'seconds' => $seconds,
            'livekitSeconds' => $livekitSeconds ?? ($engine === 'livekit' ? $seconds : 0),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function lot(User $user, int $credits, string $expiresAt): HourCredit
    {
        return HourCredit::create(['user_id' => $user->id, 'minutes' => $credits * 60, 'expires_at' => $expiresAt, 'source' => 'payment', 'note' => 'Credits']);
    }

    /** @return array<string, mixed> */
    private function media(User $user, int $bytes, string $deleteStatus = 'active'): array
    {
        $columns = DB::getSchemaBuilder()->getColumnListing('meet_media');
        $row = [
            'usersId' => $user->id, 'kind' => 'video', 'source' => 'record', 'name' => 'Clip', 'path' => 'media/'.$user->id.'/x.webm',
            'mime' => 'video/webm', 'sizeBytes' => $bytes, 'status' => 'ready', 'delete_status' => $deleteStatus,
            'created_at' => now(), 'updated_at' => now(),
        ];

        return array_intersect_key($row, array_flip($columns));
    }
}
