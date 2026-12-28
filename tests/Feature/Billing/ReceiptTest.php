<?php

namespace Tests\Feature\Billing;

use App\Models\Payment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ReceiptTest extends TestCase
{
    use RefreshDatabase;

    private User $buyer;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        $this->buyer = User::factory()->create(['name' => 'Ana Lim', 'email' => 'ana@example.ph', 'phone' => '09171234567']);
    }

    private function payment(array $over = []): Payment
    {
        return Payment::forceCreate(array_replace([
            'user_id' => $this->buyer->id,
            'token' => 'pay'.str_repeat('a', 29),
            'item_type' => 'plan',
            'plan' => 'starter',
            'months' => 12,
            'title' => 'Meetly Starter, 12 months',
            'amount' => 1990,
            'currency' => 'PHP',
            'status' => 'paid',
            'method' => 'gcash',
            'reference' => '1023 796 539709',
            'paid_at' => '2026-12-20 09:15:00',
        ], $over));
    }

    public function test_a_paid_payment_has_a_receipt_to_print(): void
    {
        $payment = $this->payment();

        $this->actingAs($this->buyer)->get(route('billing.receipt', $payment->token))->assertOk()
            ->assertSee('Payment receipt')
            ->assertSee('MTL-R-2026-'.str_pad((string) $payment->id, 6, '0', STR_PAD_LEFT))
            ->assertSee('Ana Lim')->assertSee('ana@example.ph')
            ->assertSee('Meetly Starter, 12 months')->assertSee('months (1 year)')
            ->assertSee('₱1,990')
            ->assertSee('GCash Ref No.')->assertSee('1023 796 539709')
            ->assertSee('December 20, 2026')
            ->assertSee('Dragon Scale Web Company')
            ->assertSee('Print or save as PDF')
            ->assertHeader('X-Robots-Tag');
    }

    public function test_a_bank_transfer_receipt_says_so(): void
    {
        $payment = $this->payment(['method' => 'bank', 'reference' => 'IP 889900']);

        $this->actingAs($this->buyer)->get(route('billing.receipt', $payment->token))->assertOk()
            ->assertSee('Bank transfer')->assertSee('Transfer reference')->assertSee('IP 889900')->assertDontSee('GCash Ref No.');
        $this->actingAs($this->buyer)->get(route('billing.index'))->assertOk()->assertSee('Bank transfer');
    }

    public function test_the_billing_page_links_the_receipts_of_paid_payments_only(): void
    {
        $paid = $this->payment();
        $open = $this->payment(['token' => 'pay'.str_repeat('b', 29), 'status' => 'pending', 'paid_at' => null]);

        $this->actingAs($this->buyer)->get(route('billing.index'))->assertOk()
            ->assertSee(route('billing.receipt', $paid->token))
            ->assertDontSee(route('billing.receipt', $open->token));
    }

    public function test_only_the_buyer_and_admins_open_it(): void
    {
        $payment = $this->payment();

        $this->get(route('billing.receipt', $payment->token))->assertRedirect(route('login'));
        $this->actingAs(User::factory()->create())->get(route('billing.receipt', $payment->token))->assertNotFound();
        $this->actingAs(User::factory()->admin()->create())->get(route('billing.receipt', $payment->token))->assertOk()->assertSee('Ana Lim');
    }

    public function test_unpaid_payments_have_no_receipt(): void
    {
        foreach (['pending', 'review', 'rejected', 'cancelled', 'expired'] as $i => $status) {
            $payment = $this->payment(['token' => 'pay'.str_repeat((string) $i, 29), 'status' => $status]);
            $this->actingAs($this->buyer)->get(route('billing.receipt', $payment->token))->assertNotFound();
        }
    }

    public function test_it_says_what_webinar_time_and_storage_were_bought(): void
    {
        $hours = $this->payment(['token' => 'pay'.str_repeat('h', 29), 'item_type' => 'hours', 'plan' => null, 'months' => null, 'hours' => 4, 'title' => 'Webinar time', 'method' => 'paypal', 'reference' => '8AB12345CD678901E']);
        $storage = $this->payment(['token' => 'pay'.str_repeat('s', 29), 'item_type' => 'storage', 'plan' => null, 'months' => null, 'storage_pack' => '50gb', 'storage_mb' => 51200, 'title' => 'Extra storage']);

        $this->actingAs($this->buyer)->get(route('billing.receipt', $hours->token))->assertSee('4 hours of webinar time')->assertSee('PayPal')->assertDontSee('GCash Ref No.');
        $this->get(route('billing.receipt', $storage->token))->assertSee('of extra storage');
    }
}
