<?php

namespace Tests\Feature\Account;

use App\Models\SupportTicket;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\InteractsWithAxis;
use Tests\TestCase;

class SupportTest extends TestCase
{
    use InteractsWithAxis;
    use RefreshDatabase;

    public function test_the_help_page_renders(): void
    {
        Http::fake();

        $this->actingAs(User::factory()->create())->get(route('support.index'))
            ->assertOk()
            ->assertSee('Open a ticket')
            ->assertDontSee('data-tickets', false);
    }

    public function test_a_message_goes_to_the_axis_support_desk(): void
    {
        $this->linkAxis();
        $this->fakeAxis(['/support' => Http::response(['data' => ['number' => 'MT-1001']], 201)]);
        $user = User::factory()->create();

        $this->actingAs($user)->post(route('support.store'), [
            'category' => 'billing',
            'subject' => 'GCash payment',
            'message' => 'I paid with GCash but my plan has not started yet.',
        ])->assertRedirect()->assertSessionHas('success', 'Ticket #MT-1001 is open. We usually answer within one business day, here and by e-mail.');

        $ticket = SupportTicket::firstOrFail();
        $this->assertSame('sent', $ticket->status);
        $this->assertSame('MT-1001', $ticket->number);
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/support') && $request['ref'] === $user->axisRef());

        // the ticket is listed first on the Help page, with its number and status
        $this->get(route('support.index'))->assertOk()
            ->assertSeeInOrder(['Your tickets', 'GCash payment', 'Ticket #MT-1001', 'Open', 'Open a ticket']);
    }

    public function test_a_message_is_kept_when_axis_is_down(): void
    {
        $this->linkAxis();
        $this->fakeAxis(['/support' => Http::response(['message' => 'Down'], 500)]);

        $this->actingAs(User::factory()->create())->post(route('support.store'), [
            'category' => 'technical',
            'subject' => 'No sound',
            'message' => 'Nobody can hear me in meetings.',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame('queued', SupportTicket::firstOrFail()->status);
    }

    public function test_visitors_can_use_the_contact_form_and_bots_are_ignored(): void
    {
        $this->linkAxis();
        $this->fakeAxis(['/support' => Http::response(['data' => ['number' => 'MT-1002']], 201)]);

        $this->post(route('contact.send'), [
            'name' => 'Visitor', 'email' => 'visitor@example.com', 'category' => 'sales',
            'subject' => 'Team plan', 'message' => 'Do you have plans for 300 people?',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(1, SupportTicket::count());

        $this->post(route('contact.send'), [
            'name' => 'Bot', 'email' => 'bot@example.com', 'category' => 'sales',
            'subject' => 'Buy now', 'message' => 'Cheap links for your website', 'website' => 'http://spam.example',
        ])->assertRedirect();
        $this->assertSame(1, SupportTicket::count());
    }
}
