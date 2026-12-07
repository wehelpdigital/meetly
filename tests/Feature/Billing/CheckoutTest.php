<?php

namespace Tests\Feature\Billing;

use App\Models\Payment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\InteractsWithAxis;
use Tests\TestCase;

class CheckoutTest extends TestCase
{
    use InteractsWithAxis;
    use RefreshDatabase;

    public function test_the_billing_page_shows_the_plans_and_usage(): void
    {
        $this->linkAxis();
        $this->fakeAxis();
        $user = User::factory()->create();

        $this->actingAs($user)->get(route('billing.index'))
            ->assertOk()
            ->assertSee('Starter')
            ->assertSee('Pro')
            ->assertSee('Business')
            ->assertSee('₱200')
            ->assertSee('This month');
    }

    public function test_the_billing_page_says_so_when_payments_are_not_linked(): void
    {
        config(['meetly.mother.url' => null, 'meetly.mother.token' => null]);
        $user = User::factory()->create();

        $this->actingAs($user)->get(route('billing.index'))
            ->assertOk()
            ->assertSee('Online payments are being switched on');
    }

    public function test_buying_a_plan_asks_axis_for_a_checkout_and_opens_it(): void
    {
        $this->linkAxis();
        $user = User::factory()->create();
        $data = $this->axisPayment($user);
        $this->fakeAxis(['/checkouts' => Http::response(['data' => $data], 201)]);

        $this->actingAs($user)
            ->post(route('billing.checkout'), ['type' => 'plan', 'plan' => 'starter', 'months' => 1])
            ->assertRedirect(route('pay.show', $data['token']));

        $payment = Payment::where('token', $data['token'])->firstOrFail();
        $this->assertSame($user->id, $payment->user_id);
        $this->assertSame('starter', $payment->plan);
        $this->assertSame('pending', $payment->status);

        Http::assertSent(function (Request $request) use ($user) {
            return str_ends_with($request->url(), '/api/meetly/v1/checkouts')
                && $request['ref'] === $user->axisRef()
                && $request['item'] === ['type' => 'plan', 'plan' => 'starter', 'months' => 1]
                && $request->hasHeader('X-Meetly-Signature')
                && $request->hasHeader('Authorization', 'Bearer '.$this->axisSecret);
        });
    }

    public function test_an_open_checkout_is_reused_instead_of_making_another(): void
    {
        $this->linkAxis();
        $user = User::factory()->create();
        $data = $this->axisPayment($user);
        $this->fakeAxis(['/checkouts' => Http::response(['data' => $data], 201)]);

        $this->actingAs($user)->post(route('billing.checkout'), ['type' => 'plan', 'plan' => 'starter', 'months' => 1]);
        $this->actingAs($user)->post(route('billing.checkout'), ['type' => 'plan', 'plan' => 'starter', 'months' => 1])
            ->assertRedirect(route('pay.show', $data['token']));

        Http::assertSentCount(1 + $this->sentOtherThanCheckouts());
        $this->assertSame(1, Payment::count());
    }

    public function test_free_and_unknown_plans_cannot_be_bought(): void
    {
        $this->linkAxis();
        $this->fakeAxis();
        $user = User::factory()->create();

        $this->actingAs($user)->post(route('billing.checkout'), ['type' => 'plan', 'plan' => 'free'])->assertSessionHasErrors('plan');
        $this->actingAs($user)->post(route('billing.checkout'), ['type' => 'plan', 'plan' => 'platinum'])->assertSessionHasErrors('plan');
        $this->assertSame(0, Payment::count());
    }

    public function test_hour_packs_are_only_for_pro_and_business(): void
    {
        $this->linkAxis();
        $this->fakeAxis();
        $starter = User::factory()->onPlan('starter')->create();

        $this->actingAs($starter)->from(route('billing.index'))
            ->post(route('billing.checkout'), ['type' => 'hours', 'packs' => 1])
            ->assertRedirect(route('billing.index'))
            ->assertSessionHas('error');
    }

    public function test_a_pro_user_can_buy_hour_packs(): void
    {
        $this->linkAxis();
        $user = User::factory()->onPlan('pro')->create();
        $data = $this->axisPayment($user, ['item' => ['type' => 'hours', 'packs' => 2, 'hours' => 100], 'title' => '100 large-room hours', 'amount' => 798]);
        $this->fakeAxis(['/checkouts' => Http::response(['data' => $data], 201)]);

        $this->actingAs($user)->post(route('billing.checkout'), ['type' => 'hours', 'packs' => 2])
            ->assertRedirect(route('pay.show', $data['token']));

        $this->assertSame(100, Payment::firstOrFail()->hours);
    }

    public function test_a_suspended_account_cannot_buy(): void
    {
        $this->linkAxis();
        $this->fakeAxis();
        $user = User::factory()->suspended()->create();

        $this->actingAs($user)->from(route('billing.index'))
            ->post(route('billing.checkout'), ['type' => 'plan', 'plan' => 'starter'])
            ->assertSessionHas('error');
        $this->assertSame(0, Payment::count());
    }

    public function test_axis_refusing_the_checkout_shows_its_message(): void
    {
        $this->linkAxis();
        $this->fakeAxis(['/checkouts' => Http::response(['message' => 'Payments are paused for maintenance.'], 503)]);
        $user = User::factory()->create();

        $this->actingAs($user)->from(route('billing.index'))
            ->post(route('billing.checkout'), ['type' => 'plan', 'plan' => 'starter'])
            ->assertRedirect(route('billing.index'))
            ->assertSessionHas('error', 'Payments are paused for maintenance.');
    }

    /** Calls other than POST /checkouts (the /site read and the client sync). */
    private function sentOtherThanCheckouts(): int
    {
        return Http::recorded(fn (Request $request) => ! str_ends_with($request->url(), '/checkouts'))->count();
    }
}
