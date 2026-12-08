<?php

namespace Tests\Feature\Account;

use App\Http\Controllers\App\SupportController;
use App\Mail\SupportReplyMail;
use App\Models\SupportMessage;
use App\Models\SupportTicket;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\InteractsWithAxis;
use Tests\TestCase;

class SupportThreadTest extends TestCase
{
    use InteractsWithAxis;
    use RefreshDatabase;

    private const EVENTS = '/api/axis/v1/events';

    private User $user;

    private SupportTicket $ticket;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->linkAxis();
        $this->user = User::factory()->create(['name' => 'Lia Santos', 'email' => 'lia@example.ph']);
        $this->ticket = SupportTicket::create([
            'user_id' => $this->user->id, 'name' => 'Lia Santos', 'email' => 'lia@example.ph', 'category' => 'technical',
            'subject' => 'Recording has no sound', 'message' => 'My recording from today is silent.', 'status' => 'sent', 'number' => 'MTL-000007',
        ]);
    }

    /** @param  array<string, mixed>  $over */
    private function staffMessage(int $id = 31, array $over = []): array
    {
        return ['id' => 'evt_msg_'.$id, 'type' => 'ticket.message', 'occurredAt' => now()->toIso8601String(), 'data' => array_replace([
            'ref' => $this->user->axisRef(), 'ticketId' => 7, 'number' => 'MTL-000007', 'subject' => 'Recording has no sound',
            'name' => 'Lia Santos', 'email' => 'lia@example.ph', 'category' => 'technical', 'status' => 'answered',
            'firstMessage' => 'My recording from today is silent.',
            'message' => ['id' => $id, 'author' => 'staff', 'name' => 'Ana', 'body' => "Hi Lia,\nPlease update Chrome and record again.", 'createdAt' => now()->toIso8601String()],
        ], $over)];
    }

    public function test_a_staff_reply_from_ds_axis_is_kept_once_and_emailed(): void
    {
        $this->fakeAxis();

        $this->axisPost(self::EVENTS, $this->staffMessage())->assertOk()->assertJson(['ok' => true]);
        $this->axisPost(self::EVENTS, $this->staffMessage())->assertOk()->assertJson(['duplicate' => true]);
        // The same message under a new event id (a resend) is still kept once.
        $this->axisPost(self::EVENTS, ['id' => 'evt_resend'] + $this->staffMessage())->assertOk();

        $reply = SupportMessage::query()->sole();
        $this->assertSame(['staff', 'Ana', 31, $this->ticket->id], [$reply->author, $reply->name, $reply->axis_id, $reply->support_ticket_id]);
        $this->ticket->refresh();
        $this->assertSame(['answered', 7], [$this->ticket->status, $this->ticket->axis_id]);
        $this->assertNotNull($this->ticket->replied_at);

        Mail::assertQueued(SupportReplyMail::class, 1);
        Mail::assertQueued(SupportReplyMail::class, function (SupportReplyMail $mail) {
            $html = $mail->render();
            $this->assertStringContainsString('Please update Chrome and record again.', $html);
            $this->assertStringContainsString(route('support.index', ['ticket' => $this->ticket->id]), $html);

            return $mail->hasTo('lia@example.ph');
        });

        // The customer sees the thread on the Help page.
        $this->actingAs($this->user)->get(route('support.index', ['ticket' => $this->ticket->id]))->assertOk()
            ->assertSee('Please update Chrome and record again.')->assertSee('Answered')->assertSee('Send reply');
    }

    public function test_a_reply_on_a_ticket_meetly_never_had_makes_the_ticket(): void
    {
        $this->fakeAxis();

        $this->axisPost(self::EVENTS, $this->staffMessage(40, ['ticketId' => 9, 'number' => 'MTL-000009', 'subject' => 'Lost ticket']))->assertOk();

        $ticket = SupportTicket::query()->where('number', 'MTL-000009')->sole();
        $this->assertSame([$this->user->id, 9, 'Lost ticket', 'answered'], [$ticket->user_id, $ticket->axis_id, $ticket->subject, $ticket->status]);
        Mail::assertQueued(SupportReplyMail::class, fn (SupportReplyMail $mail) => $mail->hasTo('lia@example.ph'));
    }

    public function test_a_status_from_ds_axis_is_applied(): void
    {
        $this->fakeAxis();

        $this->axisPost(self::EVENTS, ['id' => 'evt_st', 'type' => 'ticket.status', 'data' => ['ref' => $this->user->axisRef(), 'ticketId' => 7, 'number' => 'MTL-000007', 'status' => 'closed']])
            ->assertOk();
        $this->assertSame('closed', $this->ticket->fresh()->status);
        Mail::assertNothingQueued();
    }

    public function test_the_customer_replies_and_it_goes_to_ds_axis(): void
    {
        $this->fakeAxis(['/support/MTL-000007/messages' => Http::response(['data' => ['id' => 55, 'ticketId' => 7, 'status' => 'open']])]);

        $this->actingAs($this->user)->post(route('support.reply', $this->ticket), ['body' => 'It happened again today.'])
            ->assertRedirect(route('support.index', ['ticket' => $this->ticket->id]).'#ticket-'.$this->ticket->id)
            ->assertSessionHas('success');

        $message = SupportMessage::query()->sole();
        $this->assertSame(['customer', 'sent', 55], [$message->author, $message->status, $message->axis_id]);
        $this->assertSame([7, 'open'], [$this->ticket->fresh()->axis_id, $this->ticket->fresh()->status]);
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/support/MTL-000007/messages')
            && $request['ref'] === $this->user->axisRef() && $request['body'] === 'It happened again today.' && $request['email'] === 'lia@example.ph');
    }

    public function test_a_reply_waits_when_ds_axis_is_away_and_is_sent_later(): void
    {
        $this->fakeAxis(['/support/MTL-000007/messages' => Http::sequence()->push(['message' => 'Down'], 503)->push(['data' => ['id' => 56, 'ticketId' => 7]])]);

        $this->actingAs($this->user)->post(route('support.reply', $this->ticket), ['body' => 'Any news?'])
            ->assertSessionHas('success', 'Reply saved. It goes to our team as soon as we can reach them.');
        $this->assertSame('queued', SupportMessage::query()->sole()->status);

        $this->assertSame(1, app(SupportController::class)->sendQueued());
        $this->assertSame(['sent', 56], [SupportMessage::query()->sole()->status, SupportMessage::query()->sole()->axis_id]);
    }

    public function test_only_the_owner_can_reply_and_the_reply_is_checked(): void
    {
        $this->fakeAxis();

        $this->actingAs(User::factory()->create())->post(route('support.reply', $this->ticket), ['body' => 'Not mine'])->assertNotFound();
        $this->actingAs($this->user)->post(route('support.reply', $this->ticket), ['body' => ''])->assertSessionHasErrors('body', null, 'reply'.$this->ticket->id);
        auth()->logout();
        $this->post(route('support.reply', $this->ticket), ['body' => 'Hello'])->assertRedirect(route('login'));
        $this->assertSame(0, SupportMessage::query()->count());
    }
}
