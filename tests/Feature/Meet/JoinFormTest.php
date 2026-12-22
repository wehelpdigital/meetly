<?php

namespace Tests\Feature\Meet;

use App\Mail\MeetRegisteredMail;
use App\Models\MeetParticipant;
use App\Models\MeetRegistration;
use App\Models\MeetRoom;
use App\Models\User;
use App\Services\Meet\MeetRooms;
use App\Services\Meet\MeetWebhooks;
use App\Support\PublicUrl;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * Join forms (paid plans): a room with one sends guests to the form first;
 * a scheduled meeting registers people ahead (cookie + personal link,
 * confirmation e-mail, thank-you link); a meeting with no date goes straight
 * in after the form; the live API refuses a join without a registration and
 * ties the visit to it. The webhook gets registration.created and
 * participant.joined, signed; a Free owner's stored form is skipped.
 */
class JoinFormTest extends TestCase
{
    use MakesMeetings;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        Mail::fake();
        MeetRooms::flush();
        $this->withoutDefer();
        PublicUrl::resolveUsing(fn () => ['93.184.216.34']);
    }

    protected function tearDown(): void
    {
        PublicUrl::resolveUsing(null);
        parent::tearDown();
    }

    /** @param  array<string, mixed>  $attributes */
    private function formRoom(User $owner, array $attributes = [], array $form = []): MeetRoom
    {
        return $this->meetRoom($owner, array_merge([
            'joinForm' => array_merge([
                'enabled' => true,
                'phone' => 'optional',
                'fields' => [
                    ['id' => 'company', 'label' => 'Company', 'type' => 'text', 'required' => true, 'options' => []],
                    ['id' => 'role', 'label' => 'Your role', 'type' => 'select', 'required' => false, 'options' => ['Owner', 'Staff']],
                ],
            ], $form),
        ], $attributes));
    }

    public function test_guests_fill_in_the_form_before_the_room(): void
    {
        $room = $this->formRoom(User::factory()->onPlan('starter')->create());

        $this->get(route('room', $room->code))->assertRedirect(route('room.register', $room->code));
        $this->get(route('room.register', $room->code))->assertOk()->assertSee('Company')->assertSee('Your role')->assertSee('Mobile number');
    }

    public function test_the_form_works_on_free_too(): void
    {
        $room = $this->formRoom(User::factory()->create());

        $this->get(route('room', $room->code))->assertRedirect(route('room.register', $room->code));
    }

    public function test_registering_for_a_scheduled_meeting_remembers_the_guest_and_e_mails_their_link(): void
    {
        $room = $this->formRoom(User::factory()->onPlan('starter')->create(), ['scheduledAt' => now()->addDays(2), 'durationMinutes' => 60]);

        $response = $this->post(route('room.register.store', $room->code), [
            'name' => 'Ana Santos', 'email' => 'Ana@Example.com', 'phone' => '0917 123 4567', 'tz' => 'America/Los_Angeles',
            'answers' => ['company' => 'Acme', 'role' => 'Owner'],
        ]);

        $registration = MeetRegistration::sole();
        $response->assertRedirect(route('room.registered', ['code' => $room->code, 'token' => $registration->token]))
            ->assertCookie('meetly_reg_'.$room->id, $registration->token);
        $this->assertSame('ana@example.com', $registration->email);
        $this->assertSame('America/Los_Angeles', $registration->timezone);
        $this->assertSame(['Company' => 'Acme', 'Your role' => 'Owner'], $registration->answerList());
        Mail::assertSent(MeetRegisteredMail::class, fn ($mail) => $mail->hasTo('ana@example.com'));

        $this->get(route('room.registered', ['code' => $room->code, 'token' => $registration->token]))
            ->assertOk()->assertSee('You’re registered', false)->assertSee($registration->joinUrl(), false)->assertSee('calendar.google.com', false);
        $this->get(route('room.registered.ics', ['code' => $room->code, 'token' => $registration->token]))
            ->assertOk()->assertHeader('Content-Type', 'text/calendar; charset=utf-8')->assertSee('BEGIN:VEVENT');
    }

    public function test_the_same_e_mail_updates_its_registration_instead_of_adding_another(): void
    {
        $room = $this->formRoom(User::factory()->onPlan('starter')->create(), ['scheduledAt' => now()->addDays(2)]);
        $body = ['name' => 'Ana', 'email' => 'ana@example.com', 'answers' => ['company' => 'Acme']];

        $this->post(route('room.register.store', $room->code), $body);
        $this->post(route('room.register.store', $room->code), ['name' => 'Ana Santos'] + $body);

        $this->assertSame(1, MeetRegistration::count());
        $this->assertSame('Ana Santos', MeetRegistration::sole()->name);
        Mail::assertSent(MeetRegisteredMail::class, 1);
    }

    public function test_required_questions_and_a_bot_trap(): void
    {
        $room = $this->formRoom(User::factory()->onPlan('starter')->create(), [], ['phone' => 'required']);

        $this->post(route('room.register.store', $room->code), ['name' => 'Ana', 'email' => 'ana@example.com'])
            ->assertSessionHasErrors(['phone', 'answers.company']);
        $this->post(route('room.register.store', $room->code), ['name' => 'Ana', 'email' => 'ana@example.com', 'phone' => '0917', 'answers' => ['company' => 'Acme', 'role' => 'Hacker']])
            ->assertSessionHasErrors(['answers.role']);
        $this->post(route('room.register.store', $room->code), ['name' => 'Bot', 'email' => 'bot@example.com', 'phone' => '1', 'answers' => ['company' => 'x'], 'website' => 'spam.example'])
            ->assertRedirect(route('room.register', $room->code));

        $this->assertSame(0, MeetRegistration::count());
    }

    public function test_a_meeting_with_no_date_goes_straight_in_after_the_form(): void
    {
        $room = $this->formRoom(User::factory()->onPlan('starter')->create(), [], ['redirectUrl' => 'https://example.com/thanks']);

        $response = $this->post(route('room.register.store', $room->code), ['name' => 'Ana', 'email' => 'ana@example.com', 'answers' => ['company' => 'Acme']]);

        $registration = MeetRegistration::sole();
        $response->assertRedirect(route('room', ['code' => $room->code, 'r' => $registration->token]));
        Mail::assertNothingSent();

        $page = $this->get(route('room', ['code' => $room->code, 'r' => $registration->token]))->assertOk();
        $this->assertStringContainsString($registration->token, (string) $page->getContent());
    }

    public function test_the_thank_you_link_is_used_for_a_meeting_days_away(): void
    {
        $room = $this->formRoom(User::factory()->onPlan('starter')->create(), ['scheduledAt' => now()->addDays(3)], ['redirectUrl' => 'https://example.com/thanks']);

        $this->post(route('room.register.store', $room->code), ['name' => 'Ana', 'email' => 'ana@example.com', 'answers' => ['company' => 'Acme']])
            ->assertRedirect('https://example.com/thanks');
    }

    public function test_on_another_website_the_form_shows_its_mistakes_without_a_session_then_the_room(): void
    {
        $room = $this->formRoom(User::factory()->onPlan('starter')->create());

        $this->get(route('room.embed', $room->code))->assertOk()->assertSee(route('room.embed.register', $room->code), false);
        $this->post(route('room.embed.register', $room->code), ['name' => 'Ana', 'email' => 'not-an-email'])
            ->assertStatus(422)->assertSee('Please check the form below.')->assertSee('value="Ana"', false);
        $this->assertSame(0, MeetRegistration::count());

        $response = $this->post(route('room.embed.register', $room->code), ['name' => 'Ana', 'email' => 'ana@example.com', 'answers' => ['company' => 'Acme']]);

        $registration = MeetRegistration::sole();
        $response->assertRedirect(route('room', ['code' => $room->code, 'r' => $registration->token, 'embed' => 1]));
    }

    public function test_on_another_website_a_meeting_days_away_says_you_are_registered(): void
    {
        $room = $this->formRoom(User::factory()->onPlan('starter')->create(), ['scheduledAt' => now()->addDays(3)]);

        $this->post(route('room.embed.register', $room->code), ['name' => 'Ana', 'email' => 'ana@example.com', 'answers' => ['company' => 'Acme']])
            ->assertRedirect(route('room.registered', ['code' => $room->code, 'token' => MeetRegistration::sole()->token, 'embed' => 1]));
        Mail::assertSent(MeetRegisteredMail::class, 1);
    }

    public function test_on_another_website_a_room_without_a_form_opens_straight_away(): void
    {
        $room = $this->meetRoom(User::factory()->create());

        $this->get(route('room.embed', $room->code))->assertRedirect(route('room', ['code' => $room->code, 'embed' => 1]));
    }

    public function test_the_live_api_needs_a_registration_and_ties_the_visit_to_it(): void
    {
        $room = $this->formRoom(User::factory()->onPlan('starter')->create());
        $registration = MeetRegistration::create(['roomId' => $room->id, 'token' => MeetRegistration::newToken(), 'name' => 'Ana', 'email' => 'ana@example.com']);

        $this->join($room, 'Ana')->assertForbidden()->assertJsonPath('success', false);
        $this->join($room, 'Ana', ['registration' => 'not-a-real-token-at-all-not-a-real-token'])->assertForbidden();

        $joined = $this->joinAsGuest($room, 'Ana', ['registration' => $registration->token]);

        $participant = MeetParticipant::where('peerId', $joined['peerId'])->sole();
        $this->assertSame($registration->id, $participant->registrationId);
        $this->assertNotNull($registration->fresh()->joinedAt);
        $this->joinAsHost($room); // the owner never fills the form in
    }

    public function test_the_webhook_gets_registrations_and_joins_signed(): void
    {
        $owner = User::factory()->onPlan('starter')->create();
        $room = $this->formRoom($owner, [], ['fields' => []]);
        $room->forceFill(['webhookUrl' => 'https://hooks.example.com/meetly', 'webhookSecret' => 'test-secret'])->save();

        $this->post(route('room.register.store', $room->code), ['name' => 'Ana', 'email' => 'ana@example.com']);
        $registration = MeetRegistration::sole();
        $this->joinAsGuest($room, 'Ana', ['registration' => $registration->token]);

        $sent = collect(Http::recorded())->map(fn ($pair) => $pair[0])->filter(fn (HttpRequest $r) => $r->url() === 'https://hooks.example.com/meetly')->values();
        $this->assertSame(['registration.created', 'participant.joined'], $sent->map(fn (HttpRequest $r) => $r->header('X-Meetly-Event')[0])->all());
        $joined = $sent[1];
        $this->assertSame('sha256='.hash_hmac('sha256', $joined->header('X-Meetly-Timestamp')[0].'.'.$joined->body(), 'test-secret'), $joined->header('X-Meetly-Signature')[0]);
        $this->assertSame('ana@example.com', $joined['registration']['email']);
        $this->assertSame($room->code, $joined['meeting']['code']);
        $this->assertTrue($room->fresh()->webhookLog['ok']);
    }

    public function test_no_webhook_for_an_owner_on_hold(): void
    {
        $room = $this->meetRoom(User::factory()->suspended()->create(), ['webhookUrl' => 'https://hooks.example.com/meetly', 'webhookSecret' => 'secret']);

        MeetWebhooks::send($room, 'participant.joined', []);

        Http::assertNotSent(fn (HttpRequest $r) => str_contains($r->url(), 'hooks.example.com'));
    }

    public function test_webhook_addresses_must_be_public_https(): void
    {
        PublicUrl::resolveUsing(fn (string $host) => $host === 'internal.example.com' ? ['10.0.0.5'] : ['93.184.216.34']);

        $this->assertFalse(PublicUrl::check('http://hooks.example.com')['ok']);
        $this->assertFalse(PublicUrl::check('https://127.0.0.1/hook')['ok']);
        $this->assertFalse(PublicUrl::check('https://169.254.169.254/latest/meta-data')['ok']);
        $this->assertFalse(PublicUrl::check('https://internal.example.com/hook')['ok']);
        $this->assertFalse(PublicUrl::check('https://user:pass@hooks.example.com')['ok']);
        $this->assertFalse(PublicUrl::check('https://localhost/hook')['ok']);
        $this->assertTrue(PublicUrl::check('https://hooks.example.com/meetly')['ok']);
    }

    public function test_the_join_screens_wear_the_hosts_brand_when_they_want_it(): void
    {
        $brand = ['name' => 'Acme Coaching', 'primary' => '#0B6BCB', 'accent' => '#22C3B5', 'pageStyle' => 'brand', 'joinPages' => true];
        $branded = $this->formRoom(User::factory()->create(['brand' => $brand]));
        $plain = $this->meetRoom(User::factory()->create(['brand' => ['joinPages' => false] + $brand]));

        $this->get(route('room.register', $branded->code))->assertOk()->assertSee('Acme Coaching')->assertSee('--brand: #0B6BCB', false);
        $registration = MeetRegistration::create(['roomId' => $branded->id, 'token' => MeetRegistration::newToken(), 'name' => 'Ana', 'email' => 'ana@example.com']);
        $this->get(route('room', ['code' => $branded->code, 'r' => $registration->token]))->assertOk()->assertSee('mt-branded', false)->assertSee('Acme Coaching');

        $this->get(route('room', $plain->code))->assertOk()->assertDontSee('mt-branded', false);
    }
}
