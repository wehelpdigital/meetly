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

    public function test_large_room_minutes_count_only_livekit_attendee_time_this_cycle(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-03-20 10:00'));
        $user = User::factory()->create(['plan' => 'pro', 'plan_started_at' => '2026-03-01 00:00', 'plan_ends_at' => '2026-04-01 00:00']);
        $room = $this->room($user, 'livekit');

        $this->attend($room, '2026-03-10 10:00', 30 * 60, 'livekit');
        $this->attend($room, '2026-03-10 10:00', 90, 'livekit');            // 1.5 min → rounds up overall
        $this->attend($room, '2026-02-25 10:00', 60 * 60, 'livekit');       // last cycle
        $this->attend($this->room($user, 'p2p'), '2026-03-10 10:00', 600, 'p2p'); // small rooms are free

        $large = $this->meter->largeRoom($user);

        $this->assertSame(32, $large['used']);
        $this->assertSame((int) config('plans.plans.pro.largeRoomMinutes'), $large['cap']);
        $this->assertSame($large['cap'] - 32, $large['left']);
    }

    public function test_hour_credits_cover_overage_and_carry_over_between_cycles(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-02-10 10:00'));
        $user = User::factory()->create(['plan' => 'pro', 'plan_started_at' => '2026-02-01 00:00', 'plan_ends_at' => '2026-12-01 00:00']);
        $cap = (int) config('plans.plans.pro.largeRoomMinutes');
        HourCredit::create(['user_id' => $user->id, 'minutes' => 600, 'expires_at' => '2026-05-01', 'source' => 'payment', 'note' => 'pack']);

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

    public function test_only_pro_and_business_get_large_rooms(): void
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

    private function attend(int $roomId, string $joinedAt, int $seconds, string $engine): void
    {
        DB::table('meet_participants')->insert([
            'roomId' => $roomId, 'engine' => $engine, 'peerId' => (string) Str::uuid(), 'secretHash' => str_repeat('0', 64),
            'name' => 'Guest', 'status' => 'left', 'joinedAt' => $joinedAt, 'seconds' => $seconds,
            'created_at' => now(), 'updated_at' => now(),
        ]);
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
