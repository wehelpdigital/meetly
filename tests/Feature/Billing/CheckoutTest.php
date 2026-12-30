<?php

namespace Tests\Feature\Billing;

use App\Models\HourCredit;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\InteractsWithAxis;
use Tests\TestCase;

class CheckoutTest extends TestCase
{
    use InteractsWithAxis;
    use RefreshDatabase;

    public function test_the_billing_page_shows_the_plans_webinar_time_storage_and_usage(): void
    {
        $this->linkAxis();
        $this->fakeAxis();

        $this->actingAs(User::factory()->create())->get(route('billing.index'))
            ->assertOk()
            ->assertSeeInOrder(['This month', '600', 'minutes left', 'Upgrade to Starter'])
            ->assertSee('₱199')
            ->assertSee('₱150 for 2 hours')
            ->assertSee('name="packs"', false)
            ->assertSee('₱26 for 30 days')
            ->assertSeeInOrder(['+5 GB', 'GCash only', '+20 GB', 'GCash only', '+50 GB'])
            ->assertSee('5 GB and 20 GB with GCash only')
            ->assertDontSee('Upgrade to Pro')
            ->assertDontSee('Business')
            // the AI credits are explained, but bought only on a paid plan
            ->assertSee('AI credits')->assertSee('AI clips and AI captions come with a paid plan')
            ->assertDontSee('name="aiPacks"', false);
    }

    public function test_the_webinar_time_left_is_listed_and_the_link_fills_in_how_much_to_buy(): void
    {
        $this->linkAxis();
        $this->fakeAxis();
        $user = User::factory()->create();
        HourCredit::create(['user_id' => $user->id, 'minutes' => 240, 'used_minutes' => 90, 'expires_at' => now()->addMonths(11), 'source' => 'payment', 'note' => 'Meetly webinar time']);

        $this->actingAs($user)->get(route('billing.index', ['packs' => 3]))
            ->assertOk()
            ->assertSee('2 hr 30 min left', false)
            ->assertSee('Use it by '.now()->addMonths(11)->format('M j, Y'))
            ->assertSee('packs: 3,', false)
            ->assertSee('₱450');

        $this->actingAs($user)->get(route('billing.index', ['packs' => 999]))->assertSee('packs: 50,', false);
    }

    public function test_a_free_account_buys_webinar_time(): void
    {
        $this->linkAxis();
        $user = User::factory()->create();
        $data = $this->axisPayment($user, ['item' => ['type' => 'hours', 'packs' => 2, 'hours' => 4, 'validDays' => 365], 'title' => 'Meetly webinar time — 4 hours', 'amount' => 300]);
        $this->fakeAxis(['/checkouts' => Http::response(['data' => $data], 201)]);

        foreach ([1, 2] as $try) {
            $this->actingAs($user)->post(route('billing.checkout'), ['type' => 'hours', 'packs' => 2])->assertRedirect(route('pay.show', $data['token']));
        }

        $payment = Payment::sole();
        $this->assertSame(['hours', 2, 4], [$payment->item_type, $payment->packs, $payment->hours]);
        $this->assertCount(1, Http::recorded(fn (Request $request) => str_ends_with($request->url(), '/api/meetly/v1/checkouts')
            && $request['item'] === ['type' => 'hours', 'packs' => 2]), 'An open checkout for the same thing is reused.');

        $this->actingAs($user)->get(route('pay.show', $data['token']))
            ->assertOk()
            ->assertSee('4 hours of webinars with up to 200 people');
    }

    public function test_a_free_account_buys_storage(): void
    {
        $this->linkAxis();
        $user = User::factory()->create();
        $data = $this->axisPayment($user, ['item' => ['type' => 'storage', 'pack' => '20gb', 'mb' => 20480, 'validDays' => 30], 'title' => 'Meetly extra storage — 20 GB for 30 days', 'amount' => 100]);
        $this->fakeAxis(['/checkouts' => Http::response(['data' => $data], 201)]);

        $this->actingAs($user)->post(route('billing.checkout'), ['type' => 'storage', 'pack' => '20gb'])->assertRedirect(route('pay.show', $data['token']));

        $payment = Payment::sole();
        $this->assertSame(['storage', '20gb', 20480], [$payment->item_type, $payment->storage_pack, $payment->storage_mb]);
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/checkouts') && $request['item'] === ['type' => 'storage', 'pack' => '20gb']);
        $this->actingAs($user)->get(route('pay.show', $data['token']))->assertOk()->assertSee('20 GB more for your library');
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function refusedItems(): array
    {
        return [
            'no packs' => [['type' => 'hours'], 'packs'],
            'no pack at all' => [['type' => 'hours', 'packs' => 0], 'packs'],
            'more than one checkout takes' => [['type' => 'hours', 'packs' => 51], 'packs'],
            'an unknown storage pack' => [['type' => 'storage', 'pack' => '1tb'], 'pack'],
            'credits' => [['type' => 'credits', 'credits' => 50], 'type'],
            'a retired plan' => [['type' => 'plan', 'plan' => 'pro'], 'plan'],
            'the other retired plan' => [['type' => 'plan', 'plan' => 'business'], 'plan'],
            'the free plan' => [['type' => 'plan', 'plan' => 'free'], 'plan'],
            'an unknown plan' => [['type' => 'plan', 'plan' => 'platinum'], 'plan'],
        ];
    }

    /** @param array<string, mixed> $item */
    #[DataProvider('refusedItems')]
    public function test_what_is_not_for_sale_cannot_be_bought(array $item, string $field): void
    {
        $this->linkAxis();
        $this->fakeAxis();

        $this->actingAs(User::factory()->create())->post(route('billing.checkout'), $item)->assertSessionHasErrors($field);
        $this->assertSame(0, Payment::count());
    }

    public function test_webinar_time_taken_off_sale_cannot_be_bought(): void
    {
        $this->linkAxis();
        $this->fakeAxis(site: ['hourPack' => ['enabled' => false]]);
        $user = User::factory()->create();

        $this->actingAs($user)->get(route('billing.index'))->assertOk()->assertSee('Webinar time is not on sale just now.');
        $this->actingAs($user)->from(route('billing.index'))->post(route('billing.checkout'), ['type' => 'hours', 'packs' => 1])->assertSessionHas('error');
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
