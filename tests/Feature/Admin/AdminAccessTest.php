<?php

namespace Tests\Feature\Admin;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\FakesAxisAdmin;
use Tests\Concerns\InteractsWithAxis;
use Tests\TestCase;

class AdminAccessTest extends TestCase
{
    use FakesAxisAdmin;
    use InteractsWithAxis;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->linkAxis();
        $this->fakeAxisAdmin();
    }

    /** @return array<string, string> every admin page => a text it shows */
    private function pages(User $client): array
    {
        return [
            route('admin.dashboard') => 'Admin dashboard',
            route('admin.clients.index') => $client->email,
            route('admin.clients.show', $client) => $client->email,
            route('admin.subscriptions') => 'Subscriptions',
            route('admin.orders.index') => 'Meetly Starter — 1 month',
            route('admin.orders.show', $this->orderToken) => 'The name is hard to read.',
            route('admin.sales') => 'Starter plan',
            route('admin.tickets.index') => 'Recording has no sound',
            route('admin.tickets.show', 7) => 'Which browser do you use?',
            route('admin.admins.index') => 'Admins',
            route('admin.audit') => 'Audit log',
        ];
    }

    public function test_guests_are_sent_to_the_login_page(): void
    {
        $client = User::factory()->create();

        foreach (array_keys($this->pages($client)) as $url) {
            $this->get($url)->assertRedirect(route('login'));
        }
        $this->post(route('admin.clients.verify-email', $client))->assertRedirect(route('login'));
    }

    public function test_customers_are_refused_every_page_and_action(): void
    {
        $customer = User::factory()->create();
        $client = User::factory()->unverified()->create();

        foreach (array_keys($this->pages($client)) as $url) {
            $this->actingAs($customer)->get($url)->assertForbidden();
        }
        $this->actingAs($customer)->post(route('admin.clients.verify-email', $client))->assertForbidden();
        $this->actingAs($customer)->post(route('admin.clients.admin', $customer), ['make' => 1])->assertForbidden();
        $this->actingAs($customer)->delete(route('admin.clients.destroy', $client), ['confirm_email' => $client->email])->assertForbidden();
        $this->assertFalse($customer->fresh()->is_admin);
        $this->assertNull($client->fresh()->email_verified_at);
    }

    public function test_admins_see_every_page(): void
    {
        $admin = User::factory()->admin()->create();
        $client = User::factory()->create();

        foreach ($this->pages($client) as $url => $text) {
            $this->actingAs($admin)->get($url)->assertOk()->assertSee($text)->assertHeader('X-Robots-Tag');
        }
    }

    public function test_a_suspended_admin_is_shut_out(): void
    {
        $admin = User::factory()->admin()->suspended()->create();

        $this->actingAs($admin)->get(route('admin.dashboard'))->assertForbidden();
    }

    public function test_only_admins_see_the_admin_link_in_the_app_menu(): void
    {
        $this->actingAs(User::factory()->admin()->create())->get(route('support.index'))->assertOk()->assertSee(route('admin.dashboard'));
        $this->actingAs(User::factory()->create())->get(route('support.index'))->assertOk()->assertDontSee(route('admin.dashboard'));
    }

    public function test_pages_that_read_ds_axis_say_so_when_it_is_not_linked(): void
    {
        config(['meetly.mother.token' => null]);
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->get(route('admin.orders.index'))->assertOk()->assertSee('LemonJuice is not linked to DS AXIS');
        $this->actingAs($admin)->get(route('admin.tickets.index'))->assertOk()->assertSee('LemonJuice is not linked to DS AXIS');
        $this->actingAs($admin)->get(route('admin.dashboard'))->assertOk()->assertSee('Payment reviews and tickets are not shown.');
    }
}
