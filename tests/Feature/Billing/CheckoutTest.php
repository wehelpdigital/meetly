<?php

namespace Tests\Feature\Billing;

use App\Models\HourCredit;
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
            ->assertSee('₱200')
            ->assertSee('This month')
            ->assertSee('Credits')
            ->assertSee('id="billing-calc-people"', false)
            ->assertSee('Get Starter first')
            ->assertDontSee('Upgrade to Pro')
            ->assertDontSee('Business')
            ->assertDontSee('name="credits"', false);
    }

    public function test_a_starter_user_sees_their_credits_and_the_buy_form_prefilled_from_the_link(): void
    {
        $this->linkAxis();
        $this->fakeAxis();
        $user = User::factory()->onPlan('starter')->create();
        HourCredit::create(['user_id' => $user->id, 'minutes' => 45 * 60, 'expires_at' => now()->addMonths(11), 'source' => 'payment', 'note' => 'Meetly credits × 45']);

        $this->actingAs($user)->get(route('billing.index', ['credits' => 37]))
            ->assertOk()
            ->assertSee('45.0')
            ->assertSee('Expires '.now()->addMonths(11)->format('M j, Y'))
            ->assertSee('name="credits"', false)
            ->assertSee('value="37"', false)
            ->assertDontSee('Get Starter first');

        $this->actingAs($user)->get(route('billing.index', ['credits' => 3]))
            ->assertSee('value="'.config('plans.credits.min').'"', false);
    }

    public function test_a_starter_user_can_buy_credits(): void
    {
        $this->linkAxis();
        $user = User::factory()->onPlan('starter')->create();
        $data = $this->axisPayment($user, ['item' => ['type' => 'credits', 'credits' => 120], 'title' => 'Meetly credits × 120', 'amount' => 1200]);
        $this->fakeAxis(['/checkouts' => Http::response(['data' => $data], 201)]);

        $this->actingAs($user)->post(route('billing.checkout'), ['type' => 'credits', 'credits' => 120])
            ->assertRedirect(route('pay.show', $data['token']));
        $this->actingAs($user)->post(route('billing.checkout'), ['type' => 'credits', 'credits' => 120])
            ->assertRedirect(route('pay.show', $data['token']));

        $payment = Payment::firstOrFail();
        $this->assertSame('credits', $payment->item_type);
        $this->assertSame(120, $payment->credits);
        $this->assertSame(1, Payment::count(), 'An open checkout for the same amount is reused.');
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/api/meetly/v1/checkouts')
            && $request['item'] === ['type' => 'credits', 'credits' => 120]);

        $this->actingAs($user)->get(route('pay.show', $data['token']))
            ->assertOk()
            ->assertSee('120 credits for webinars of more than 10 people');
    }

    public function test_credits_need_a_paid_plan_and_an_amount_within_the_limits(): void
    {
        $this->linkAxis();
        $this->fakeAxis();
        $free = User::factory()->create();
        $starter = User::factory()->onPlan('starter')->create();

        $this->actingAs($free)->from(route('billing.index'))
            ->post(route('billing.checkout'), ['type' => 'credits', 'credits' => 50])
            ->assertRedirect(route('billing.index'))
            ->assertSessionHas('error', 'Credits come with a paid plan. Get Starter first, then add credits.');

        $this->actingAs($starter)->post(route('billing.checkout'), ['type' => 'credits', 'credits' => config('plans.credits.min') - 1])->assertSessionHasErrors('credits');
        $this->actingAs($starter)->post(route('billing.checkout'), ['type' => 'credits', 'credits' => config('plans.credits.max') + 1])->assertSessionHasErrors('credits');
        $this->actingAs($starter)->post(route('billing.checkout'), ['type' => 'credits'])->assertSessionHasErrors('credits');

        config(['plans.credits.enabled' => false]);
        $this->actingAs($starter)->from(route('billing.index'))
            ->post(route('billing.checkout'), ['type' => 'credits', 'credits' => 50])
            ->assertSessionHas('error');

        $this->assertSame(0, Payment::count());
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

    public function test_retired_plans_and_hour_packs_are_no_longer_sold(): void
    {
        $this->linkAxis();
        $this->fakeAxis();
        $user = User::factory()->onPlan('starter')->create();

        $this->actingAs($user)->post(route('billing.checkout'), ['type' => 'plan', 'plan' => 'pro'])->assertSessionHasErrors('plan');
        $this->actingAs($user)->post(route('billing.checkout'), ['type' => 'plan', 'plan' => 'business'])->assertSessionHasErrors('plan');
        $this->actingAs($user)->post(route('billing.checkout'), ['type' => 'hours', 'packs' => 1])->assertSessionHasErrors('type');
        $this->assertSame(0, Payment::count());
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
