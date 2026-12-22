<?php

namespace Tests\Feature\Billing;

use App\Models\StorageBoost;
use App\Models\User;
use App\Services\Billing\Subscriptions;
use App\Services\Usage\StorageBoosts;
use App\Services\Usage\UsageMeter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\InteractsWithAxis;
use Tests\TestCase;

/** Extra storage: what each plan has, and packs bought in pesos for 30 days on any plan. */
class StorageBoostsTest extends TestCase
{
    use InteractsWithAxis;
    use RefreshDatabase;

    private const MB = 1024 * 1024;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        $this->freezeSecond();
    }

    public function test_free_has_500_mb_and_starter_1_gb(): void
    {
        $meter = app(UsageMeter::class);

        $this->assertSame(500 * self::MB, $meter->storageCapBytes(User::factory()->create()));
        $this->assertSame(1024 * self::MB, $meter->storageCapBytes(User::factory()->onPlan('starter')->create()));
    }

    public function test_a_paid_pack_adds_its_space_for_30_days_once(): void
    {
        $user = User::factory()->create();
        $this->pay($user, '20gb', 20480, 'tok1');
        $this->pay($user, '20gb', 20480, 'tok1');

        $boost = StorageBoost::sole();
        $this->assertSame(['20gb', 20480, 'tok1'], [$boost->pack, $boost->mb, $boost->payment_token]);
        $this->assertSame((500 + 20480) * self::MB, app(UsageMeter::class)->storageCapBytes($user));
        $this->actingAs($user)->get(route('billing.index'))->assertOk()->assertSee('+20 GB')->assertSee('Until '.now()->addDays(30)->format('M j, Y'));

        $this->travel(30)->days();
        $this->travel(1)->minutes();
        $this->assertSame(500 * self::MB, app(UsageMeter::class)->storageCapBytes($user));
    }

    public function test_the_same_pack_again_carries_on_where_the_first_ends_and_another_size_adds_up(): void
    {
        $user = User::factory()->create();
        $this->pay($user, '5gb', 5120, 'tok1');
        $this->travel(20)->days();
        $this->pay($user, '5gb', 5120, 'tok2');
        $this->pay($user, '50gb', 51200, 'tok3');

        $this->assertSame(5120 + 51200, StorageBoosts::activeMb($user));
        [$first, $second] = StorageBoost::where('pack', '5gb')->orderBy('starts_at')->get();
        $this->assertTrue($second->starts_at->equalTo($first->expires_at));
        $this->assertTrue($second->expires_at->equalTo($first->expires_at->addDays(30)));
    }

    public function test_ds_axis_sets_the_prices_and_can_take_a_pack_off_sale(): void
    {
        Cache::put('meetly.mother.site', ['storagePacks' => [['key' => '5gb', 'price' => 45, 'mb' => 5120], ['key' => '50gb', 'price' => 0], ['key' => '9tb', 'price' => 1]]], 600);

        $packs = StorageBoosts::packs();

        $this->assertSame(['5gb', '20gb', '100gb', '250gb'], array_keys($packs));
        $this->assertSame([45.0, 26.0, 129.0, 322.0], array_column($packs, 'price'));
    }

    public function test_the_5_and_20_gb_packs_are_paid_with_gcash_only(): void
    {
        $packs = StorageBoosts::packs();

        $this->assertSame([true, true, false, false, false], array_column($packs, 'gcashOnly'));
        $this->assertSame('5 GB and 20 GB', StorageBoosts::gcashOnlyLabels());

        // DS AXIS has the last word.
        Cache::put('meetly.mother.site', ['storagePacks' => [['key' => '5gb', 'price' => 7, 'gcashOnly' => false], ['key' => '50gb', 'price' => 65, 'gcashOnly' => true]]], 600);
        $this->assertSame('20 GB and 50 GB', StorageBoosts::gcashOnlyLabels());
    }

    private function pay(User $user, string $pack, int $mb, string $token): void
    {
        app(Subscriptions::class)->sync($user, $this->axisPayment($user, [
            'token' => $token, 'status' => 'paid', 'item' => ['type' => 'storage', 'pack' => $pack, 'mb' => $mb, 'validDays' => 30],
            'title' => 'Meetly extra storage', 'amount' => 100, 'paidAt' => now()->toIso8601String(),
        ]));
    }
}
