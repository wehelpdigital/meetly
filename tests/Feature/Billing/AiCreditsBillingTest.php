<?php

namespace Tests\Feature\Billing;

use App\Models\AiClipRun;
use App\Models\AiCreditLot;
use App\Models\Payment;
use App\Models\User;
use App\Services\Ai\AiCredits;
use App\Services\Billing\Subscriptions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\InteractsWithAxis;
use Tests\TestCase;

/**
 * AI credits on Plan & billing: what is left (the plan's for the month and the
 * packs'), buying packs on a paid plan through DS AXIS, and a paid pack added once.
 */
class AiCreditsBillingTest extends TestCase
{
    use InteractsWithAxis;
    use RefreshDatabase;

    public function test_the_billing_page_shows_the_credits_left_and_the_packs(): void
    {
        $this->linkAxis();
        $this->fakeAxis();
        $user = User::factory()->onPlan('starter')->create();
        AiCreditLot::factory()->for($user)->create(['credits' => 100, 'used' => 30]);
        AiClipRun::factory()->for($user)->create(['minutes' => 25, 'answered' => 2]);

        $this->actingAs($user)->get(route('billing.index', ['ai' => 3]))->assertOk()
            ->assertSee('165')   // 95 of the plan's 120 + 70 bought
            ->assertSee('70 left')->assertSee('of 100 bought')
            ->assertSee('₱99 for 100 AI credits')
            ->assertSee('name="aiPacks"', false)
            ->assertSee('packs: 3,', false);
    }

    public function test_a_paid_account_buys_ai_credits(): void
    {
        $this->linkAxis();
        $user = User::factory()->onPlan('starter')->create();
        $data = $this->axisPayment($user, ['item' => ['type' => 'ai', 'packs' => 2, 'credits' => 200, 'validDays' => 365], 'title' => 'LemonJuice AI credits — 200 AI credits', 'amount' => 198]);
        $this->fakeAxis(['/checkouts' => Http::response(['data' => $data], 201)]);

        foreach ([1, 2] as $try) {
            $this->actingAs($user)->post(route('billing.checkout'), ['type' => 'ai', 'aiPacks' => 2])->assertRedirect(route('pay.show', $data['token']));
        }

        $payment = Payment::sole();
        $this->assertSame(['ai', 2, 200, 'ai-credits'], [$payment->item_type, $payment->packs, $payment->credits, $payment->billingSection()]);
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/checkouts') && $request['item'] === ['type' => 'ai', 'packs' => 2]);
        $this->actingAs($user)->get(route('pay.show', $data['token']))->assertOk()->assertSee('200 AI credits for AI clips and captions');
    }

    public function test_free_accounts_and_too_many_packs_are_refused(): void
    {
        $this->linkAxis();
        $this->fakeAxis();

        $this->actingAs(User::factory()->create())->from(route('billing.index'))->post(route('billing.checkout'), ['type' => 'ai', 'aiPacks' => 1])
            ->assertSessionHas('error', 'AI credits are for paid plans. Upgrade first.');
        $this->actingAs(User::factory()->onPlan('starter')->create())->post(route('billing.checkout'), ['type' => 'ai', 'aiPacks' => 21])->assertSessionHasErrors('aiPacks');
        $this->assertSame(0, Payment::count());
    }

    public function test_paid_ai_credits_become_one_pack_once(): void
    {
        Http::fake();
        $this->freezeSecond();
        $user = User::factory()->onPlan('starter')->create();
        $subscriptions = app(Subscriptions::class);
        $data = $this->axisPayment($user, ['status' => 'paid', 'item' => ['type' => 'ai', 'packs' => 2, 'credits' => 200, 'validDays' => 365],
            'title' => 'LemonJuice AI credits — 200 AI credits', 'amount' => 198, 'paidAt' => now()->toIso8601String()]);

        $payment = $subscriptions->sync($user, $data);
        $subscriptions->sync($user, $data);
        $subscriptions->apply($payment);

        $lot = AiCreditLot::sole();
        $this->assertSame([200, 0, 'payment', $data['token']], [$lot->credits, $lot->used, $lot->source, $lot->reference]);
        $this->assertTrue($lot->expires_at->equalTo(now()->addDays(365)));
        $this->assertSame(200, app(AiCredits::class)->bought($user));
    }
}
