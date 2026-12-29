<?php

namespace Tests\Feature\Admin;

use App\Models\AdminAction;
use App\Models\User;
use App\Support\LiveList;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\FakesAxisAdmin;
use Tests\Concerns\InteractsWithAxis;
use Tests\TestCase;

/**
 * The admin area's lists (Clients, Subscriptions, Orders, Support tickets, Admins, Audit log): pages with "11–20 of
 * 57" links that keep the search and filters, and only the list sent back when the page's script asks for it
 * (App\Support\LiveList). Orders and tickets are cut into pages by DS AXIS.
 */
class AdminListsTest extends TestCase
{
    use FakesAxisAdmin;
    use InteractsWithAxis;
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->linkAxis();
        $this->admin = User::factory()->admin()->create(['name' => 'Mia Reyes']);
    }

    public function test_clients_come_25_a_page_and_only_the_list_when_the_page_asks(): void
    {
        $this->fakeAxisAdmin();
        User::factory()->count(30)->create();

        $this->actingAs($this->admin)->get(route('admin.clients.index'))
            ->assertOk()
            ->assertSee('1–25 of 31 accounts')
            ->assertSee('data-live-search', false);

        $response = $this->get(route('admin.clients.index', ['q' => 'Mia', 'admin' => '1']), [LiveList::HEADER => 'clients'])
            ->assertOk()
            ->assertHeader(LiveList::HEADER, 'clients')
            ->assertSee('Mia Reyes')
            ->assertSee('1 account');
        $this->assertStringNotContainsString('<html', $response->getContent());
        $this->assertStringNotContainsString('data-live-search', $response->getContent());
    }

    public function test_orders_are_paged_as_ds_axis_cuts_them_and_the_pages_keep_the_filters(): void
    {
        $this->fakeAxisAdmin(['/admin/payments*' => Http::response(['data' => [
            'items' => array_fill(0, 25, $this->axisOrder()), 'page' => 2, 'pages' => 3, 'total' => 60, 'counts' => ['review' => 4, 'paid' => 56],
        ]])]);

        $this->actingAs($this->admin)->get(route('admin.orders.index', ['status' => 'paid', 'q' => 'Lia', 'page' => 2]))
            ->assertOk()
            ->assertSee('26–50 of 60 orders')
            ->assertSee(route('admin.orders.index', ['status' => 'paid', 'q' => 'Lia', 'page' => 3]))
            ->assertSee(route('admin.orders.index', ['status' => 'paid', 'q' => 'Lia', 'page' => 1]));
        Http::assertSent(fn (Request $request) => str_contains($request->url(), '/admin/payments?')
            && $request['page'] === '2' && $request['status'] === 'paid' && $request['q'] === 'Lia');

        $response = $this->get(route('admin.orders.index', ['status' => 'paid']), [LiveList::HEADER => 'orders'])
            ->assertOk()
            ->assertHeader(LiveList::HEADER, 'orders')
            ->assertSee('Meetly Starter — 1 month');
        $this->assertStringNotContainsString('<html', $response->getContent());
        // the tabs stay on the page, outside the list
        $this->assertStringNotContainsString('data-list-tabs', $response->getContent());
    }

    public function test_when_ds_axis_does_not_answer_the_list_says_so_in_place(): void
    {
        $this->fakeAxisAdmin();
        config(['meetly.mother.token' => null]);

        $this->actingAs($this->admin)->get(route('admin.tickets.index', ['q' => 'sound']), [LiveList::HEADER => 'tickets'])
            ->assertOk()
            ->assertHeader(LiveList::HEADER, 'tickets')
            ->assertSee('DS AXIS didn')
            ->assertDontSee('<html', false);
    }

    public function test_tickets_are_paged_and_listed_in_place(): void
    {
        $this->fakeAxisAdmin(['/admin/tickets*' => Http::response(['data' => [
            'items' => array_fill(0, 25, [
                'id' => 7, 'number' => 'MTL-000007', 'subject' => 'Recording has no sound', 'name' => 'Lia Santos', 'category' => 'technical',
                'status' => 'answered', 'replies' => 2, 'lastActivityAt' => now()->toIso8601String(), 'createdAt' => now()->toIso8601String(),
            ]), 'page' => 1, 'pages' => 2, 'total' => 30, 'counts' => ['open' => 3],
        ]])]);

        $this->actingAs($this->admin)->get(route('admin.tickets.index', ['status' => 'answered']), [LiveList::HEADER => 'tickets'])
            ->assertOk()
            ->assertHeader(LiveList::HEADER, 'tickets')
            ->assertSee('Recording has no sound')
            ->assertSee('1–25 of 30 tickets')
            ->assertSee(route('admin.tickets.index', ['status' => 'answered', 'page' => 2]));
    }

    public function test_free_is_a_plan_of_the_history_only(): void
    {
        $this->fakeAxisAdmin();
        User::factory()->onPlan('starter')->create(['name' => 'Paying Pia']);

        // picked in the History tab, Free stays chosen when another tab is picked: that tab shows every paid plan
        $this->actingAs($this->admin)->get(route('admin.subscriptions', ['view' => 'active', 'plan' => 'free']), [LiveList::HEADER => 'subscriptions'])
            ->assertOk()
            ->assertHeader(LiveList::HEADER, 'subscriptions')
            ->assertSee('Paying Pia')
            ->assertSee('1 account');

        $this->get(route('admin.subscriptions', ['view' => 'active', 'q' => 'nobody']))
            ->assertOk()
            ->assertSee('Nobody matches.')
            ->assertDontSee('Paying Pia');
    }

    public function test_the_audit_log_is_filtered_in_place(): void
    {
        $this->fakeAxisAdmin();
        $lia = User::factory()->create(['name' => 'Lia Santos']);
        $ben = User::factory()->create(['name' => 'Ben Cruz']);
        foreach ([$lia, $ben] as $target) {
            AdminAction::create(['admin_id' => $this->admin->id, 'action' => 'email.verified', 'target_user_id' => $target->id, 'target_email' => $target->email, 'details' => []]);
        }

        $this->actingAs($this->admin)->get(route('admin.audit', ['q' => 'Lia']), [LiveList::HEADER => 'audit'])
            ->assertOk()
            ->assertHeader(LiveList::HEADER, 'audit')
            ->assertSee('Lia Santos')
            ->assertDontSee('Ben Cruz');

        $this->get(route('admin.audit', ['q' => 'nobody']))->assertOk()->assertSee('Nothing matches.');
    }

    public function test_past_8_admins_get_a_search_and_the_last_admin_rule_counts_them_all(): void
    {
        $this->fakeAxisAdmin();
        $this->actingAs($this->admin)->get(route('admin.admins.index'))->assertOk()->assertDontSee('data-live-search', false);

        User::factory()->admin()->count(8)->create();
        User::factory()->admin()->create(['name' => 'Zed Ocampo']);

        $this->get(route('admin.admins.index'))->assertOk()->assertSee('data-live-search', false)->assertSee('10 admins');

        // found alone, Zed can still be revoked: there are other admins
        $this->get(route('admin.admins.index', ['q' => 'zed']), [LiveList::HEADER => 'admins'])
            ->assertOk()
            ->assertHeader(LiveList::HEADER, 'admins')
            ->assertSee('Zed Ocampo')
            ->assertDontSee('Mia Reyes')
            ->assertSee('Revoke');

        $this->get(route('admin.admins.index', ['q' => 'piano']))->assertOk()->assertSee('No admins match “piano”');
    }
}
