<?php

namespace Tests\Feature\Billing;

use App\Models\Payment;
use App\Models\User;
use App\Services\Billing\Subscriptions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\InteractsWithAxis;
use Tests\TestCase;

class PayPageTest extends TestCase
{
    use InteractsWithAxis;
    use RefreshDatabase;

    private User $user;

    /** @var array<string, mixed> */
    private array $data;

    protected function setUp(): void
    {
        parent::setUp();
        $this->linkAxis();
        $this->user = User::factory()->create();
        $this->data = $this->axisPayment($this->user);
        app(Subscriptions::class)->record($this->user, $this->data);
    }

    public function test_the_checkout_page_shows_the_amount_and_both_ways_to_pay(): void
    {
        $this->fakeAxis(['/checkouts/'.$this->data['token'] => Http::response(['data' => $this->data])]);

        $this->actingAs($this->user)->get(route('pay.show', $this->data['token']))
            ->assertOk()
            ->assertSee('₱200')
            ->assertSee('0917 000 0000')
            ->assertSee('Continue to PayPal')
            ->assertSee('Send receipt');
    }

    public function test_a_gcash_only_storage_pack_offers_no_paypal(): void
    {
        $data = array_replace($this->data, ['item' => ['type' => 'storage', 'pack' => '5gb', 'mb' => 5120, 'validDays' => 30],
            'title' => 'Meetly extra storage — 5 GB for 30 days', 'amount' => 7, 'paypalEnabled' => false, 'gcashOnly' => true]);
        $this->fakeAxis(['/checkouts/'.$this->data['token'] => Http::response(['data' => $data])]);

        $this->actingAs($this->user)->get(route('pay.show', $this->data['token']))
            ->assertOk()
            ->assertSee('₱7')
            ->assertSee('Not for this pack: pay with GCash')
            ->assertSee('Send receipt')
            ->assertDontSee('Continue to PayPal');
    }

    public function test_someone_elses_checkout_is_not_found(): void
    {
        $this->fakeAxis();
        $stranger = User::factory()->create();

        $this->actingAs($stranger)->get(route('pay.show', $this->data['token']))->assertNotFound();
        $this->actingAs($stranger)->getJson(route('pay.status', $this->data['token']))->assertNotFound();
    }

    public function test_the_page_still_opens_when_axis_is_unreachable(): void
    {
        $this->fakeAxis(['/checkouts/'.$this->data['token'] => Http::response(['message' => 'Down'], 500)]);

        $this->actingAs($this->user)->get(route('pay.show', $this->data['token']))
            ->assertOk()
            ->assertSee('The page will keep trying');
    }

    public function test_a_gcash_receipt_is_sent_to_axis(): void
    {
        $this->fakeAxis(['/checkouts/'.$this->data['token'].'/gcash' => Http::response(['data' => array_replace($this->data, ['status' => 'review', 'method' => 'gcash'])])]);

        $this->actingAs($this->user)->post(route('pay.gcash', $this->data['token']), [
            'proof' => UploadedFile::fake()->image('receipt.png', 600, 1200),
            'reference' => '1234 567 890123',
            'senderNumber' => '0917 123 4567',
            'senderName' => 'Juan D.',
        ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.status', 'review')
            ->assertJsonPath('applied', false);

        $this->assertSame('review', Payment::firstOrFail()->status);
        Http::assertSent(function (Request $request) {
            if (! str_ends_with($request->url(), '/gcash')) {
                return false;
            }
            $payload = collect($request->data())->firstWhere('name', 'payload');

            return $payload && json_decode($payload['contents'], true)['senderNumber'] === '09171234567'
                && $request->hasHeader('X-Meetly-Signature');
        });
    }

    public function test_a_gcash_receipt_needs_a_picture_a_reference_and_a_ph_number(): void
    {
        $this->fakeAxis();

        $this->actingAs($this->user)->postJson(route('pay.gcash', $this->data['token']), ['reference' => '123', 'senderNumber' => '12345'])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Choose the screenshot of your GCash receipt.');

        $this->actingAs($this->user)->post(route('pay.gcash', $this->data['token']), [
            'proof' => UploadedFile::fake()->image('receipt.png'),
            'reference' => '1234567890',
            'senderNumber' => '12345',
        ], ['Accept' => 'application/json'])
            ->assertStatus(422)
            ->assertJsonPath('message', 'The number you sent from looks like 09XX XXX XXXX.');
    }

    public function test_a_closed_payment_takes_no_more_receipts(): void
    {
        $this->fakeAxis();
        Payment::firstOrFail()->forceFill(['status' => 'rejected'])->save();

        $this->actingAs($this->user)->post(route('pay.gcash', $this->data['token']), [
            'proof' => UploadedFile::fake()->image('receipt.png'),
            'reference' => '1234567890',
            'senderNumber' => '09171234567',
        ], ['Accept' => 'application/json'])->assertStatus(422);
    }

    public function test_polling_a_paid_checkout_starts_the_plan_once(): void
    {
        $paid = array_replace($this->data, ['status' => 'paid', 'method' => 'gcash', 'paidAt' => now()->toIso8601String()]);
        $this->fakeAxis(['/checkouts/'.$this->data['token'] => Http::response(['data' => $paid])]);

        $this->actingAs($this->user)->getJson(route('pay.status', $this->data['token']))
            ->assertOk()
            ->assertJsonPath('applied', true);
        $this->actingAs($this->user)->getJson(route('pay.status', $this->data['token']))->assertOk();

        $user = $this->user->fresh();
        $this->assertSame('starter', $user->planKey());
        $this->assertTrue($user->plan_ends_at->between(now()->addDays(27), now()->addDays(32)));
        $this->assertSame(1, $user->subscriptions()->count(), 'The same payment must never be applied twice.');
    }

    public function test_paypal_sends_the_buyer_to_paypal(): void
    {
        $this->fakeAxis(['/checkouts/'.$this->data['token'].'/paypal' => Http::response(['data' => $this->data, 'approveUrl' => 'https://www.sandbox.paypal.com/checkoutnow?token=5O190127TN364715T'])]);

        $this->actingAs($this->user)->postJson(route('pay.paypal', $this->data['token']))
            ->assertOk()
            ->assertJsonPath('approveUrl', 'https://www.sandbox.paypal.com/checkoutnow?token=5O190127TN364715T');
    }

    public function test_a_paypal_link_that_is_not_paypal_is_refused(): void
    {
        $this->fakeAxis(['/checkouts/'.$this->data['token'].'/paypal' => Http::response(['data' => $this->data, 'approveUrl' => 'https://evil.example.com/paypal.com/'])]);

        $this->actingAs($this->user)->postJson(route('pay.paypal', $this->data['token']))->assertStatus(502);
    }

    public function test_coming_back_from_paypal_captures_and_applies(): void
    {
        $paid = array_replace($this->data, ['status' => 'paid', 'method' => 'paypal', 'paidAt' => now()->toIso8601String()]);
        $this->fakeAxis(['/checkouts/'.$this->data['token'].'/paypal/capture' => Http::response(['data' => $paid])]);

        $this->actingAs($this->user)->get(route('pay.paypal.return', $this->data['token']).'?token=5O190127TN364715T')
            ->assertRedirect(route('pay.show', $this->data['token']).'?return=1');

        $this->assertSame('starter', $this->user->fresh()->planKey());
    }

    public function test_a_payment_paypal_holds_is_waiting_for_paypal_not_for_a_person(): void
    {
        $held = array_replace($this->data, ['status' => 'review', 'method' => 'paypal', 'note' => 'PayPal is still confirming your payment.']);
        $this->fakeAxis(['/checkouts/'.$this->data['token'].'/paypal/capture' => Http::response(['data' => $held])]);

        $this->actingAs($this->user)->get(route('pay.paypal.return', $this->data['token']).'?token=5O190127TN364715T')
            ->assertRedirect(route('pay.show', $this->data['token']));

        $this->assertSame('free', $this->user->fresh()->planKey());
        $this->assertSame('Waiting for PayPal', Payment::firstOrFail()->statusLabel());
        $this->assertSame('Being checked', Payment::firstOrFail()->forceFill(['method' => 'gcash'])->statusLabel());
    }

    public function test_a_pending_checkout_can_be_cancelled(): void
    {
        $this->fakeAxis(['/checkouts/'.$this->data['token'].'/cancel' => Http::response(['data' => array_replace($this->data, ['status' => 'cancelled'])])]);

        $this->actingAs($this->user)->post(route('pay.cancel', $this->data['token']))->assertRedirect(route('billing.index'));
        $this->assertSame('cancelled', Payment::firstOrFail()->status);
    }

    public function test_a_payment_for_another_client_is_not_applied(): void
    {
        $other = array_replace($this->data, ['status' => 'paid', 'ref' => 'u_999999']);
        $this->fakeAxis(['/checkouts/'.$this->data['token'] => Http::response(['data' => $other])]);

        $this->actingAs($this->user)->getJson(route('pay.status', $this->data['token']))->assertOk()->assertJsonPath('applied', false);
        $this->assertSame('free', $this->user->fresh()->planKey());
    }
}
