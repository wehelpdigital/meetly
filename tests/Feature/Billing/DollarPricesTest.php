<?php

namespace Tests\Feature\Billing;

use App\Console\Commands\PhilippineIps;
use App\Models\Payment;
use App\Models\User;
use App\Support\Currency;
use App\Support\PhilippineIpRanges;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\InteractsWithAxis;
use Tests\TestCase;

/**
 * Outside the Philippines LemonJuice is priced in US dollars (Starter US$6.99 a month, webinar time
 * US$4.99 for 2 hours) and paid with PayPal only; in the Philippines, and for search engines, in pesos.
 */
class DollarPricesTest extends TestCase
{
    use InteractsWithAxis;
    use RefreshDatabase;

    private const ABROAD = ['CF-IPCountry' => 'US'];

    private function offers(TestResponse $response): array
    {
        preg_match_all('/<script type="application\/ld\+json">(.*?)<\/script>/s', $response->getContent(), $blocks);
        foreach ($blocks[1] as $json) {
            $data = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
            foreach ($data['@graph'] ?? [$data] as $node) {
                if (($node['@type'] ?? null) === 'SoftwareApplication') {
                    return array_map(fn (array $o) => [(float) $o['price'], $o['priceCurrency']], $node['offers']);
                }
            }
        }
        $this->fail('The page has no SoftwareApplication.');
    }

    public function test_visitors_outside_the_philippines_see_dollar_prices(): void
    {
        $abroad = $this->get(route('pricing'), self::ABROAD)->assertOk()
            ->assertSee('US$6.99')
            ->assertSee('US$69.99')
            ->assertSee('US$4.99 for 2 hours')
            ->assertSee('Prices in US dollars (US$), paid with PayPal.')
            ->assertSee('US$2.49')
            ->assertDontSee('₱199')
            ->assertDontSee('GCash only')
            ->assertDontSee('in pesos');
        $this->assertSame([[0.0, 'USD'], [6.99, 'USD'], [4.99, 'USD']], $this->offers($abroad));

        $home = $this->get(route('pricing'), ['CF-IPCountry' => 'PH'])->assertOk()
            ->assertSee('₱199')
            ->assertSee('₱150 for 2 hours')
            ->assertSee('Prices in Philippine pesos (₱).')
            ->assertDontSee('US$6.99');
        $this->assertSame([[0.0, 'PHP'], [199.0, 'PHP'], [150.0, 'PHP']], $this->offers($home));

        $this->get(route('home'), self::ABROAD)->assertOk()->assertSee('US$6.99/month')->assertSee('US$0.24 a day');
    }

    public function test_without_the_edge_country_the_address_decides(): void
    {
        $philippine = long2ip(PhilippineIpRanges::V4[0][0] + 1);

        $this->withServerVariables(['REMOTE_ADDR' => '8.8.8.8'])->get(route('pricing'))->assertSee('US$6.99');
        $this->withServerVariables(['REMOTE_ADDR' => $philippine])->get(route('pricing'))->assertSee('₱199')->assertDontSee('US$6.99');
        $this->withServerVariables(['REMOTE_ADDR' => '10.1.2.3'])->get(route('pricing'))->assertSee('₱199');
        $this->withServerVariables(['REMOTE_ADDR' => '8.8.8.8'])->get(route('pricing'), ['CF-IPCountry' => 'PH'])->assertSee('₱199');

        $this->assertTrue(Currency::inPhilippines($philippine));
        $this->assertFalse(Currency::inPhilippines('8.8.8.8'));
        $this->assertTrue(Currency::inPhilippines('2001:d18::1'));
        $this->assertFalse(Currency::inPhilippines('2001:4860:4860::8888'));
        $this->assertFalse(Currency::inPhilippines('not an address'));
    }

    public function test_the_apnic_list_gives_the_philippine_ranges_merged(): void
    {
        $list = implode("\n", [
            '2|apnic|20261230|3|19830613|20261229|+1000',
            'apnic|PH|ipv4|1.37.0.0|65536|20110331|allocated',
            'apnic|PH|ipv4|1.38.0.0|256|20110331|assigned',
            'apnic|JP|ipv4|1.0.16.0|4096|20110412|allocated',
            'apnic|PH|ipv4|5.5.5.0|256|20110412|reserved',
            'apnic|PH|ipv6|2001:d18::|32|20020801|allocated',
            'apnic|*|ipv4|*|5|summary',
        ]);

        [$v4, $v6] = PhilippineIps::parse($list);

        $this->assertSame([[ip2long('1.37.0.0'), ip2long('1.38.0.255')]], $v4);
        $this->assertSame([['20010d18000000000000000000000000', 32]], $v6);
    }

    public function test_search_engines_and_link_previews_always_get_pesos(): void
    {
        foreach (['Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)', 'facebookexternalhit/1.1'] as $agent) {
            $this->get(route('pricing'), self::ABROAD + ['User-Agent' => $agent])
                ->assertSee('₱199')->assertDontSee('US$6.99');
        }
    }

    public function test_billing_abroad_sells_in_dollars_with_paypal_only(): void
    {
        $this->linkAxis();
        $this->fakeAxis();
        $user = User::factory()->create();
        Payment::create(['user_id' => $user->id, 'token' => 'usd'.str_repeat('B', 29), 'item_type' => 'plan', 'plan' => 'starter', 'months' => 1,
            'title' => 'LemonJuice Starter — 1 month', 'amount' => 6.99, 'currency' => 'USD', 'status' => 'paid']);

        $this->actingAs($user)->get(route('billing.index'), self::ABROAD)->assertOk()
            ->assertSee('US$6.99')
            ->assertSee('US$4.99 for 2 hours')
            ->assertSee('US$2.49 for 30 days')
            ->assertSee('Outside the Philippines you pay in US dollars, with PayPal.')
            ->assertSee('Pay with PayPal.')
            ->assertSee('+50 GB')
            ->assertDontSee('+5 GB')
            ->assertDontSee('GCash only')
            ->assertDontSee('Send the amount, upload the receipt screenshot');

        // The same payment, seen from the Philippines: still in the dollars it was paid in.
        $this->actingAs($user)->get(route('billing.index'))->assertOk()
            ->assertSee('₱199')->assertSee('+5 GB')->assertSee('US$6.99');
    }

    public function test_nothing_is_sold_abroad_while_paypal_is_off(): void
    {
        $this->linkAxis();
        $this->fakeAxis(site: ['paypal' => ['enabled' => false]]);

        $this->actingAs(User::factory()->create())->get(route('billing.index'), self::ABROAD)->assertOk()
            ->assertSee('Online payments are being switched on.');
    }

    public function test_a_checkout_from_abroad_asks_for_dollars_and_is_kept_apart_from_peso_ones(): void
    {
        $this->linkAxis();
        $user = User::factory()->create();
        $data = $this->axisPayment($user, ['amount' => 6.99, 'currency' => 'USD', 'gcash' => null, 'accounts' => ['gcash' => [], 'bank' => []], 'bankEnabled' => false]);
        $this->fakeAxis(['/checkouts' => Http::response(['data' => $data], 201)]);
        $sent = fn (?string $currency) => Http::recorded(fn (Request $request) => str_ends_with($request->url(), '/api/meetly/v1/checkouts')
            && ($request['item']['currency'] ?? null) === $currency)->count();

        foreach ([1, 2] as $try) {
            $this->actingAs($user)->post(route('billing.checkout'), ['type' => 'plan', 'plan' => 'starter', 'months' => 1], self::ABROAD)
                ->assertRedirect(route('pay.show', $data['token']));
        }
        $this->assertSame(1, $sent('USD'), 'The open dollar checkout is reused.');
        $this->assertSame(['USD', '6.99'], [Payment::sole()->currency, (string) (float) Payment::sole()->amount]);

        // From the Philippines the open dollar checkout is not reused: a peso one is asked for.
        $this->actingAs($user)->post(route('billing.checkout'), ['type' => 'plan', 'plan' => 'starter', 'months' => 1]);
        $this->assertSame(1, $sent(null));

        // Storage that is paid with GCash only is not sold abroad.
        $this->actingAs($user)->post(route('billing.checkout'), ['type' => 'storage', 'pack' => '5gb'], self::ABROAD)
            ->assertSessionHasErrors('pack');
    }

    public function test_a_dollar_payment_is_paid_with_paypal_only(): void
    {
        $this->linkAxis();
        $user = User::factory()->create();
        $data = $this->axisPayment($user, ['amount' => 6.99, 'currency' => 'USD', 'gcash' => null, 'accounts' => ['gcash' => [], 'bank' => []], 'bankEnabled' => false]);
        $this->fakeAxis(['/checkouts/'.$data['token'] => Http::response(['data' => $data])]);
        Payment::create(['user_id' => $user->id, 'token' => $data['token'], 'item_type' => 'plan', 'plan' => 'starter', 'months' => 1,
            'title' => $data['title'], 'amount' => 6.99, 'currency' => 'USD', 'status' => 'pending']);

        $this->actingAs($user)->get(route('pay.show', $data['token']))->assertOk()
            ->assertSee('US$6.99')
            ->assertSee('You\'re paying in US dollars, with PayPal.', false)
            ->assertSee('Continue to PayPal')
            ->assertDontSee('Send, then upload the receipt')
            ->assertDontSee('Send receipt')
            ->assertDontSee('₱');
    }
}
