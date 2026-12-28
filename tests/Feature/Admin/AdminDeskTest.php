<?php

namespace Tests\Feature\Admin;

use App\Models\AdminAction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\FakesAxisAdmin;
use Tests\Concerns\InteractsWithAxis;
use Tests\TestCase;

/**
 * The parts of /admin that read and act on DS AXIS: orders (receipt proxied
 * here), support tickets and the sales report.
 */
class AdminDeskTest extends TestCase
{
    use FakesAxisAdmin;
    use InteractsWithAxis;
    use RefreshDatabase;

    private User $admin;

    private User $client;

    protected function setUp(): void
    {
        parent::setUp();
        $this->linkAxis();
        $this->fakeAxisAdmin();
        $this->admin = User::factory()->admin()->create(['name' => 'Mia Reyes', 'email' => 'mia@meetly.test']);
        $this->client = User::factory()->create();
    }

    public function test_orders_are_read_from_ds_axis_and_the_receipt_is_proxied(): void
    {
        $this->actingAs($this->admin)->get(route('admin.orders.index', ['status' => 'review', 'q' => 'Lia']))->assertOk()
            ->assertSee('Meetly Starter — 1 month')->assertSee('Lia Santos');
        Http::assertSent(fn (Request $request) => str_contains($request->url(), '/api/meetly/v1/admin/payments?')
            && $request->hasHeader('X-Meetly-Signature') && str_contains($request->url(), 'status=review') && str_contains($request->url(), 'q=Lia'));

        $this->actingAs($this->admin)->get(route('admin.orders.show', $this->orderToken))->assertOk()
            ->assertSee('The name is hard to read.')->assertSee('Amount matches')->assertSee(route('admin.orders.receipt', $this->orderToken));

        $receipt = $this->actingAs($this->admin)->get(route('admin.orders.receipt', $this->orderToken))->assertOk();
        $receipt->assertHeader('Content-Type', 'image/jpeg');
        $receipt->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringContainsString('no-store', (string) $receipt->headers->get('Cache-Control'));
        $this->assertSame('JPEGDATA', $receipt->getContent());
    }

    public function test_a_bank_transfer_shows_the_account_it_was_sent_to(): void
    {
        $this->orderOverrides = ['method' => 'bank', 'reference' => 'IP 889900', 'senderNumber' => null, 'senderName' => 'Lia Santos',
            'payAccount' => ['method' => 'bank', 'bankName' => 'BDO', 'accountName' => 'Meetly PH Inc.', 'accountNumber' => '001234567890']];

        $this->actingAs($this->admin)->get(route('admin.orders.show', $this->orderToken))->assertOk()
            ->assertSee('Bank transfer')->assertSee('Bank transfer receipt')
            ->assertSee('BDO · 001234567890 (Meetly PH Inc.)')->assertSee('Sent by')
            ->assertDontSee('Paid from')->assertSee(route('admin.orders.receipt', $this->orderToken));
    }

    public function test_approve_reject_and_recheck_go_to_ds_axis_and_are_audited(): void
    {
        $back = route('admin.orders.show', $this->orderToken);

        $this->actingAs($this->admin)->post(route('admin.orders.approve', $this->orderToken), ['admin_note' => 'Called the buyer.'])
            ->assertRedirect($back)->assertSessionHas('success');
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/admin/payments/'.$this->orderToken.'/approve')
            && $request['by'] === ['name' => 'Mia Reyes', 'email' => 'mia@meetly.test'] && $request['adminNote'] === 'Called the buyer.');
        $approved = AdminAction::query()->where('action', 'order.approved')->sole();
        $this->assertSame([$this->admin->id, $this->orderToken], [$approved->admin_id, $approved->details['token'] ?? null]);

        $this->actingAs($this->admin)->post(route('admin.orders.reject', $this->orderToken), [])->assertSessionHasErrors('note');
        $this->actingAs($this->admin)->post(route('admin.orders.reject', $this->orderToken), ['note' => 'The amount is short.'])->assertSessionHas('success');
        $this->assertSame('The amount is short.', AdminAction::query()->where('action', 'order.rejected')->sole()->details['note']);

        $this->actingAs($this->admin)->post(route('admin.orders.recheck', $this->orderToken))->assertSessionHas('success');
        $this->assertSame(1, AdminAction::query()->where('action', 'order.rechecked')->count());

        // DS AXIS can't be reached: an error, nothing audited.
        config(['meetly.mother.token' => null]);
        $this->actingAs($this->admin)->post(route('admin.orders.approve', $this->orderToken))->assertSessionHas('error');
        $this->assertSame(1, AdminAction::query()->where('action', 'order.approved')->count());
    }

    public function test_tickets_are_answered_through_ds_axis(): void
    {
        $this->actingAs($this->admin)->get(route('admin.tickets.index'))->assertOk()->assertSee('Recording has no sound')->assertSee('MTL-000007');
        $this->actingAs($this->admin)->get(route('admin.tickets.show', 7))->assertOk()
            ->assertSee('My recording from today is silent.')->assertSee('Which browser do you use?')->assertSee('Check the mic setting.');

        $this->actingAs($this->admin)->post(route('admin.tickets.reply', 7), ['body' => 'Please update Chrome.'])
            ->assertRedirect(route('admin.tickets.show', 7))->assertSessionHas('success');
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/admin/tickets/7/reply')
            && $request['body'] === 'Please update Chrome.' && $request['by']['name'] === 'Mia Reyes');
        $this->assertSame(1, AdminAction::query()->where('action', 'ticket.replied')->count());

        $this->actingAs($this->admin)->post(route('admin.tickets.status', 7), ['status' => 'closed', 'internal_notes' => 'Chrome bug'])->assertSessionHas('success');
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/admin/tickets/7/status')
            && $request['status'] === 'closed' && $request['internalNotes'] === 'Chrome bug');
        $this->assertSame(['status' => 'closed'], array_intersect_key(AdminAction::query()->where('action', 'ticket.updated')->sole()->details, ['status' => true]));

        $this->actingAs($this->admin)->post(route('admin.tickets.reply', 7), ['body' => ''])->assertSessionHasErrors('body', null, 'reply');
        $this->actingAs($this->admin)->post(route('admin.tickets.status', 7), ['status' => 'lost'])->assertSessionHasErrors('status', null, 'status');
    }

    public function test_the_sales_report_and_its_csv(): void
    {
        $this->actingAs($this->admin)->get(route('admin.sales'))->assertOk()
            ->assertSee('₱1,200')->assertSee('Webinar time')->assertSee('Starter plan')->assertSee('PayPal');

        $csv = $this->actingAs($this->admin)->get(route('admin.sales.export'))->assertOk();
        $this->assertStringStartsWith('text/csv', (string) $csv->headers->get('Content-Type'));
        $body = $csv->streamedContent();
        $rows = array_map('str_getcsv', array_values(array_filter(explode("\n", trim(preg_replace('/^\xEF\xBB\xBF/', '', $body))))));
        $this->assertCount(3, $rows);
        $this->assertSame('Date', $rows[0][0]);
        $this->assertContains("'=HYPERLINK(\"http://x.test\")", $rows[1]);
        $this->assertContains('Ben Cruz', $rows[2]);

        // DS AXIS down: the page says so; the CSV goes back with an error.
        config(['meetly.mother.token' => null]);
        $this->actingAs($this->admin)->get(route('admin.sales'))->assertOk()->assertSee('LemonJuice is not linked to DS AXIS');
        $this->actingAs($this->admin)->get(route('admin.sales.export'))->assertRedirect()->assertSessionHas('error');
    }

    public function test_clients_subscriptions_and_admins_pages_filter(): void
    {
        $paying = User::factory()->onPlan('starter')->create(['name' => 'Paying Pia']);
        User::factory()->create(['name' => 'Free Fred']);

        $this->actingAs($this->admin)->get(route('admin.clients.index', ['plan' => 'starter']))->assertOk()->assertSee('Paying Pia')->assertDontSee('Free Fred');
        $this->actingAs($this->admin)->get(route('admin.clients.index', ['q' => 'Fred']))->assertOk()->assertSee('Free Fred')->assertDontSee('Paying Pia');
        $this->actingAs($this->admin)->get(route('admin.clients.index', ['admin' => '1']))->assertOk()->assertSee('Mia Reyes')->assertDontSee('Free Fred');
        $this->actingAs($this->admin)->get(route('admin.clients.show', $paying))->assertOk()->assertSee('Paying Pia')->assertSee('Starter');
        $this->actingAs($this->admin)->get(route('admin.admins.index'))->assertOk()->assertSee('Mia Reyes')->assertDontSee('Paying Pia');
        $this->actingAs($this->admin)->get(route('admin.clients.show', 999999))->assertNotFound();
    }
}
