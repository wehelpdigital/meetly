<?php

namespace Tests\Feature\Billing;

use App\Models\HourCredit;
use App\Models\StorageBoost;
use App\Models\User;
use App\Services\Usage\StorageBoosts;
use App\Services\Usage\UsageMeter;
use App\Support\Plans;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class StorageBoostsTest extends TestCase
{
    use RefreshDatabase;

    private const MB = 1024 * 1024;

    protected function setUp(): void
    {
        parent::setUp();
        config(['meetly.mother.url' => null, 'meetly.mother.token' => null]);
        Plans::forget();
    }

    public function test_free_has_500_mb_and_starter_1_gb(): void
    {
        $meter = app(UsageMeter::class);

        $this->assertSame(500 * self::MB, $meter->storageCapBytes(User::factory()->create()));
        $this->assertSame(1024 * self::MB, $meter->storageCapBytes(User::factory()->onPlan('starter')->create()));
    }

    public function test_a_starter_account_adds_storage_with_credits(): void
    {
        $user = User::factory()->onPlan('starter')->create();
        $this->lot($user, 10, now()->addYear());

        $this->actingAs($user)->post(route('billing.storage'), ['pack' => '5gb', 'auto_renew' => '1'])
            ->assertRedirect(route('billing.index').'#storage')
            ->assertSessionHas('status', '+5 GB added until '.now()->addDays(30)->format('M j, Y').'.');

        $meter = app(UsageMeter::class);
        $this->assertSame((1024 + 5120) * self::MB, $meter->storageCapBytes($user));
        $this->assertSame(7 * 60, $meter->creditMinutesLeft($user));
        $boost = StorageBoost::sole();
        $this->assertTrue($boost->auto_renew);
        $this->assertSame(180, $boost->minutes);

        $this->actingAs($user)->get(route('billing.index'))->assertOk()
            ->assertSee('+5 GB')->assertSee('Renews')->assertSee('6 GB');
    }

    public function test_auto_renew_is_off_unless_asked_for(): void
    {
        $user = User::factory()->onPlan('starter')->create();
        $this->lot($user, 10, now()->addYear());

        $this->actingAs($user)->post(route('billing.storage'), ['pack' => '5gb', 'auto_renew' => '0'])->assertSessionHas('status');

        $this->assertFalse(StorageBoost::sole()->auto_renew);
        $this->travelTo(StorageBoost::sole()->expires_at->copy()->subMinutes(5));
        $this->assertSame(0, app(StorageBoosts::class)->renewDue());
    }

    public function test_not_enough_credits_buys_nothing(): void
    {
        $user = User::factory()->onPlan('starter')->create();
        $this->lot($user, 5, now()->addYear());

        $this->actingAs($user)->post(route('billing.storage'), ['pack' => '20gb'])
            ->assertSessionHas('error', 'You need 10 credits for 20 GB. Buy more credits first.');

        $this->assertSame(0, StorageBoost::count());
        $this->assertSame(0, HourCredit::sole()->used_minutes);
    }

    public function test_free_accounts_cannot_add_storage(): void
    {
        $user = User::factory()->create();
        $this->lot($user, 10, now()->addYear());

        $this->actingAs($user)->post(route('billing.storage'), ['pack' => '5gb'])
            ->assertSessionHas('error', 'More storage comes with the Starter plan.');

        $this->assertSame(0, StorageBoost::count());
        $this->actingAs($user)->get(route('billing.index'))->assertOk()->assertSee('More storage comes with Starter');
    }

    public function test_packs_spend_the_credits_meetings_have_not_already_used(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-02-10 10:00'));
        $user = User::factory()->create(['plan' => 'starter', 'plan_started_at' => '2026-02-01 00:00', 'plan_ends_at' => '2027-02-01 00:00']);
        $soon = $this->lot($user, 2, '2026-06-01');
        $later = $this->lot($user, 10, '2027-01-01');
        $this->attend($user, '2026-02-08 10:00', 100);   // a big room this cycle: 100 of the first lot's 120 minutes

        $meter = app(UsageMeter::class);
        $this->assertSame(620, $meter->creditMinutesLeft($user));

        $this->assertTrue(app(StorageBoosts::class)->buy($user, '5gb')['ok']);

        $this->assertSame(440, $meter->creditMinutesLeft($user));
        $this->assertSame(20, $soon->fresh()->used_minutes);
        $this->assertSame(160, $later->fresh()->used_minutes);

        // Next cycle the meeting is settled into the lots and nothing is charged twice.
        $this->travelTo(CarbonImmutable::parse('2026-03-02 10:00'));
        $this->assertSame(440, $meter->creditMinutesLeft($user));
        $this->assertSame(120, $soon->fresh()->used_minutes);
    }

    public function test_packs_renew_from_credits_or_end(): void
    {
        $user = User::factory()->onPlan('starter', 365)->create();
        $this->lot($user, 7, now()->addYear());
        $boosts = app(StorageBoosts::class);
        $first = $boosts->buy($user, '5gb', true)['boost'];
        $ending = $first->expires_at->copy();

        $this->travelTo($ending->copy()->subMinutes(30));
        $this->assertSame(1, $boosts->renewDue());
        $this->assertNotNull($first->fresh()->renewed_at);
        $next = StorageBoost::query()->whereKeyNot($first->id)->sole();
        $this->assertTrue($next->starts_at->equalTo($ending));
        $this->assertSame(0, $boosts->renewDue(), 'A pack renews once.');

        // After the first pack ends the renewal carries on; 1 credit left can't pay for another.
        $this->travelTo($ending->copy()->addMinute());
        $this->assertSame(5120, StorageBoosts::activeMb($user));
        $this->travelTo($next->expires_at->copy()->addMinute());
        $this->assertSame(0, $boosts->renewDue());
        $this->assertFalse($next->fresh()->auto_renew);
        $this->assertSame(1024 * self::MB, app(UsageMeter::class)->storageCapBytes($user));
    }

    public function test_auto_renew_can_be_turned_off_only_by_the_owner(): void
    {
        $user = User::factory()->onPlan('starter')->create();
        $this->lot($user, 5, now()->addYear());
        $boost = app(StorageBoosts::class)->buy($user, '5gb', true)['boost'];

        $this->actingAs(User::factory()->onPlan('starter')->create())
            ->put(route('billing.storage.renewal', $boost), ['auto_renew' => '0'])->assertNotFound();
        $this->assertTrue($boost->fresh()->auto_renew);

        $this->actingAs($user)->put(route('billing.storage.renewal', $boost), ['auto_renew' => '0'])
            ->assertRedirect(route('billing.index').'#storage');
        $this->assertFalse($boost->fresh()->auto_renew);

        $this->travelTo($boost->expires_at->copy()->subMinutes(10));
        $this->assertSame(0, app(StorageBoosts::class)->renewDue());
    }

    private function lot(User $user, int $credits, mixed $expiresAt): HourCredit
    {
        return HourCredit::create(['user_id' => $user->id, 'minutes' => $credits * 60, 'expires_at' => $expiresAt, 'source' => 'payment', 'note' => 'Credits']);
    }

    private function attend(User $user, string $joinedAt, int $minutes): void
    {
        $roomId = DB::table('meet_rooms')->insertGetId([
            'usersId' => $user->id, 'code' => Str::lower(Str::random(10)), 'title' => 'Big room', 'engine' => 'livekit',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('meet_participants')->insert([
            'roomId' => $roomId, 'engine' => 'livekit', 'peerId' => (string) Str::uuid(), 'secretHash' => str_repeat('0', 64),
            'name' => 'Guest', 'status' => 'left', 'joinedAt' => $joinedAt, 'seconds' => $minutes * 60, 'livekitSeconds' => $minutes * 60,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
