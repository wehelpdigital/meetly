<?php

namespace Tests\Feature\Billing;

use App\Models\User;
use App\Support\Plans;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * Pro and Business are retired for good: rooms over 10 people use credits.
 * Even when DS AXIS's saved settings still say they are on, Meetly never
 * shows, sells or hands them out.
 */
class RetiredPlansTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::put('meetly.mother.site', ['plans' => [
            'pro' => ['active' => true, 'price' => 899],
            'business' => ['active' => true, 'price' => 2499],
        ]], 600);
    }

    public function test_ds_axis_cannot_switch_a_retired_plan_back_on(): void
    {
        $this->assertFalse(Plans::get('pro')['active']);
        $this->assertFalse(Plans::get('business')['active']);
        $this->assertSame(['starter'], array_keys(Plans::purchasable()));
        $this->assertSame(['free', 'starter'], array_keys(Plans::onSale()));
    }

    public function test_the_pricing_page_shows_only_free_and_starter(): void
    {
        $this->get(route('pricing'))
            ->assertOk()
            ->assertSee('Starter')
            ->assertDontSee('>Pro<', false)
            ->assertDontSee('>Business<', false)
            ->assertDontSee('₱899')
            ->assertDontSee('₱2,499');
    }

    public function test_a_retired_plan_in_the_sign_up_link_is_ignored(): void
    {
        $this->get(route('register', ['plan' => 'pro']))->assertOk()->assertSessionMissing('signup.plan');
        $this->get(route('register', ['plan' => 'starter']))->assertOk()->assertSessionHas('signup.plan', 'starter');
    }

    public function test_a_retired_plan_cannot_be_bought(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->post(route('billing.checkout'), ['type' => 'plan', 'plan' => 'pro', 'months' => 1])
            ->assertSessionHasErrors('plan');
    }

    public function test_an_admin_cannot_give_a_retired_plan(): void
    {
        $admin = User::factory()->admin()->create();
        $client = User::factory()->create();

        $this->actingAs($admin)
            ->post(route('admin.clients.plan', $client), ['plan' => 'business', 'ends_at' => now()->addMonth()->toDateString(), 'reason' => 'Big event'])
            ->assertSessionHasErrors(['plan' => 'Choose Free or Starter. Rooms over 10 people use credits.'], null, 'plan');

        $this->assertSame('free', $client->fresh()->planKey());
    }

    public function test_starter_is_the_top_plan_so_more_storage_comes_from_packs(): void
    {
        $this->assertTrue(Plans::hasUpgradeFrom('free'));
        $this->assertFalse(Plans::hasUpgradeFrom('starter'));

        $this->actingAs(User::factory()->create())->get(route('recordings.index'))->assertOk()->assertSee('More storage')->assertDontSee('Add storage');
        $this->actingAs(User::factory()->onPlan('starter')->create())->get(route('recordings.index'))->assertOk()->assertDontSee('More storage')->assertSee('Add storage');
    }
}
