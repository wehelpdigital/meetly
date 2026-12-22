<?php

namespace Tests\Feature\Meet;

use App\Mail\MeetCustomMail;
use App\Mail\MeetRegisteredMail;
use App\Mail\MeetReminderMail;
use App\Models\MeetRegistration;
use App\Models\MeetRoom;
use App\Models\User;
use App\Services\Meet\MeetEmails;
use App\Services\Meet\MeetRooms;
use App\Support\EmailMarkup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * A meeting's e-mails in the host's own words: saved with reminder times
 * (presets and custom), the standard text kept as standard; the confirmation
 * and reminders filled in per person with merge fields, safely (no HTML or
 * scripts from anyone, no javascript: links, unknown fields empty); a preview
 * and a throttled test e-mail to the owner; only the owner gets in.
 */
class MeetEmailsTest extends TestCase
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
    }

    private function room(User $owner, array $attributes = []): MeetRoom
    {
        return $this->meetRoom($owner, $attributes + [
            'title' => 'Sales webinar',
            'mode' => 'webinar',
            'scheduledAt' => now('Asia/Manila')->addDays(3)->setTime(21, 0),
            'joinForm' => ['enabled' => true, 'phone' => 'off', 'fields' => [['id' => 'company', 'label' => 'Company', 'type' => 'text']]],
        ]);
    }

    public function test_the_owner_saves_their_own_e_mails_and_reminder_times(): void
    {
        $owner = User::factory()->onPlan('starter')->create();
        $room = $this->room($owner, ['reminders' => ['offsets' => [60], 'host' => true]]);
        $standard = MeetEmails::defaults($room, 'reminder');

        $this->actingAs($owner)->put(route('meetings.emails', $room->id), [
            'confirmation' => ['subject' => 'See you soon, {first_name}', 'body' => "Hi {first_name}!\r\n\r\n[[Join]]({join_link})"],
            'reminders' => [
                ['minutes' => 1440, 'subject' => $standard['subject'], 'body' => $standard['body']],
                ['minutes' => 90, 'subject' => '{title} in 90 minutes', 'body' => $standard['body']],
                ['minutes' => 90, 'subject' => 'A second one at the same time', 'body' => ''],
            ],
            'thanks' => ['on' => '1', 'hours' => 2, 'subject' => 'Thank you!', 'body' => ''],
            'missed' => ['hours' => 24, 'subject' => '', 'body' => ''],
        ])->assertSessionHasNoErrors()->assertRedirect(route('meetings.show', $room->id).'#emails');

        $room->refresh();
        $this->assertSame(['offsets' => [1440, 90], 'host' => true], $room->reminders, 'the host still gets theirs');
        $this->assertSame(['subject' => 'See you soon, {first_name}', 'body' => "Hi {first_name}!\n\n[[Join]]({join_link})"], $room->emails['confirmation']);
        $this->assertSame([['minutes' => 90, 'subject' => '{title} in 90 minutes', 'body' => null]], $room->emails['reminders'], 'standard texts stay standard');
        $this->assertSame(['on' => true, 'hours' => 2, 'subject' => 'Thank you!', 'body' => null], $room->emails['thanks']);
        $this->assertFalse($room->emails['missed']['on']);
        $this->assertSame(['thanks' => 2], MeetEmails::followUps($room));

        $this->actingAs($owner)->get(route('meetings.show', $room->id))->assertOk()
            ->assertSee('E-mails &amp; reminders', false)->assertSee('Sorry we missed you')->assertSee('Answer: Company')->assertSee('See you soon, {first_name}');
    }

    public function test_reminder_times_are_checked(): void
    {
        $owner = User::factory()->onPlan('starter')->create();
        $room = $this->room($owner);
        $seven = array_map(fn (int $m) => ['minutes' => $m], [10, 20, 30, 40, 50, 60, 70]);

        $this->actingAs($owner)->put(route('meetings.emails', $room->id), ['reminders' => [['minutes' => 2]]])
            ->assertSessionHasErrors(['reminders.0.minutes' => 'A reminder can go from 5 minutes to 30 days before the start.'], null, 'emails');
        $this->actingAs($owner)->put(route('meetings.emails', $room->id), ['reminders' => $seven])
            ->assertSessionHasErrors('reminders', null, 'emails');
        $this->actingAs($owner)->put(route('meetings.emails', $room->id), ['thanks' => ['on' => 1, 'hours' => 5]])
            ->assertSessionHasErrors('thanks.hours', null, 'emails');
    }

    public function test_only_the_owner_edits_them(): void
    {
        $room = $this->room(User::factory()->onPlan('starter')->create());
        $stranger = User::factory()->onPlan('starter')->create();

        $this->actingAs($stranger)->put(route('meetings.emails', $room->id), [])->assertNotFound();
        $this->actingAs($stranger)->postJson(route('meetings.emails.preview', $room->id), ['kind' => 'confirmation'])->assertNotFound();
        $this->actingAs($stranger)->postJson(route('meetings.emails.test', $room->id), ['kind' => 'confirmation'])->assertNotFound();
    }

    public function test_registering_sends_the_hosts_own_confirmation_filled_in(): void
    {
        $owner = User::factory()->onPlan('starter')->create(['name' => 'Coach Ben']);
        $room = $this->room($owner, ['emails' => ['confirmation' => [
            'subject' => 'You’re in, {first_name}! {nonsense}',
            'body' => "# Welcome {first_name}\n\nThanks for joining **{title}** on {date} at {time} ({timezone}).\nYour company: {answer:company}\n\n[[Join the webinar]]({join_link})\n\n- Bring questions\n- Add it to [your calendar]({calendar_link})\n\n{host_name}",
        ]]]);

        $this->post(route('room.register.store', $room->code), [
            'name' => 'Ana Santos', 'email' => 'ana@example.com', 'tz' => 'America/New_York', 'answers' => ['company' => 'Acme & Co'],
        ])->assertSessionHasNoErrors();

        $registration = MeetRegistration::sole();
        Mail::assertSent(MeetRegisteredMail::class, function (MeetRegisteredMail $mail) use ($registration) {
            $html = $mail->render();
            $this->assertSame('You’re in, Ana!', $mail->envelope()->subject, 'unknown fields are left out');
            $this->assertMatchesRegularExpression('#<h1[^>]*>Welcome Ana</h1>#', $html);
            $day = $registration->room->scheduledAt->copy()->timezone('America/New_York')->format('D, M j, Y'); // 9 PM in Manila is 8 AM in New York
            $this->assertMatchesRegularExpression('#Thanks for joining <strong[^>]*>Sales webinar</strong> on '.preg_quote($day, '#').' at 8:00 AM \(New York time\)\.<br>Your company: Acme &amp; Co#', $html);
            $this->assertMatchesRegularExpression('#<a href="'.preg_quote(e($registration->joinUrl()), '#').'" class="button button-primary"[^>]*>Join the webinar</a>#', $html);
            $this->assertMatchesRegularExpression('#<li[^>]*>Bring questions</li>#', $html);
            $this->assertStringContainsString('/r/'.$registration->token.'/ics', $html);
            $this->assertStringContainsString('Coach Ben', $html);

            return $mail->hasTo('ana@example.com');
        });
    }

    public function test_the_standard_e_mails_stay_as_they_were(): void
    {
        $room = $this->room(User::factory()->onPlan('starter')->create());
        $registration = MeetRegistration::create(['roomId' => $room->id, 'token' => MeetRegistration::newToken(), 'name' => 'Ana', 'email' => 'ana@example.com']);

        $confirmation = new MeetRegisteredMail($room, $registration);
        $reminder = new MeetReminderMail($room, 60, $registration);

        $this->assertSame('You’re registered: Sales webinar', $confirmation->envelope()->subject);
        $this->assertStringContainsString('This link is yours', $confirmation->render());
        $this->assertSame('Reminder: Sales webinar starts in 1 hour', $reminder->envelope()->subject);
        $this->assertSame('Reminder: Sales webinar starts in 90 minutes', (new MeetReminderMail($room, 90, $registration))->envelope()->subject);
        $this->assertSame('Reminder: Sales webinar starts in 2 days', (new MeetReminderMail($room, 2880, $registration))->envelope()->subject);
    }

    public function test_nothing_anyone_types_becomes_html_or_a_script(): void
    {
        $owner = User::factory()->onPlan('starter')->create();
        $room = $this->room($owner, ['emails' => ['confirmation' => [
            'subject' => 'Hi {first_name}',
            'body' => "<script>alert('host')</script> <img src=x onerror=alert(1)>\n\n[Click](javascript:alert(1)) [Mail](mailto:help@example.com) [Site](https://example.com/?a=1&b=2)\n\nHello {name}, {answer:company} {unknown_field}",
        ]]]);
        $registration = MeetRegistration::create([
            'roomId' => $room->id, 'token' => MeetRegistration::newToken(), 'name' => '**Ana** [x](https://evil.example)', 'email' => 'ana@example.com',
            'answers' => ['company' => ['label' => 'Company', 'value' => '<b>Acme</b> {first_name}']],
        ]);

        $html = (new MeetRegisteredMail($room, $registration))->render();

        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringNotContainsString('<img src=x', $html);
        $this->assertStringContainsString('&lt;script&gt;', $html);
        $this->assertStringNotContainsString('javascript:', $html);
        $this->assertStringContainsString('<a href="mailto:help@example.com"', $html);
        $this->assertStringContainsString('href="https://example.com/?a=1&amp;b=2"', $html);
        $this->assertStringContainsString('Hello **Ana** [x](https://evil.example), &lt;b&gt;Acme&lt;/b&gt; {first_name}', $html, 'values are plain text, never formatting or more fields');
        $this->assertStringNotContainsString('href="https://evil.example"', $html);
    }

    public function test_the_text_part_spells_links_out(): void
    {
        $text = EmailMarkup::text("# Hi {first_name}\n\n**Bold** and _slanted_ [our site](https://example.com)\n\n[[Join now]]({join_link})\n- one\n- two", [
            'first_name' => 'Ana', 'join_link' => 'https://meetly.test/m/abc?r=xyz',
        ]);

        $this->assertSame("Hi Ana\n\nBold and slanted our site (https://example.com)\n\nJoin now: https://meetly.test/m/abc?r=xyz\n\n- one\n- two", $text);
        $this->assertSame(['first_name', 'join_link'], EmailMarkup::fieldsIn('{first_name} {join_link} {first_name}'));
    }

    public function test_the_owner_previews_an_e_mail_and_sends_themself_a_test(): void
    {
        $owner = User::factory()->onPlan('starter')->create(['email' => 'owner@example.com']);
        $room = $this->room($owner);
        $draft = ['kind' => 'reminder', 'minutes' => 120, 'subject' => '{first_name}, {title} starts {starts_in}', 'body' => "Hi {first_name}\n\n[[Join]]({join_link})"];

        $this->actingAs($owner)->postJson(route('meetings.emails.preview', $room->id), $draft)->assertOk()
            ->assertJsonPath('subject', 'Ana, Sales webinar starts in 2 hours')
            ->assertJson(fn ($json) => $json->where('html', fn (string $html) => str_contains($html, 'Hi Ana') && str_contains($html, 'r=sample'))->etc());

        $this->actingAs($owner)->postJson(route('meetings.emails.preview', $room->id), ['kind' => 'thanks'])->assertOk()
            ->assertJsonPath('subject', 'Thanks for coming to Sales webinar');

        $this->actingAs($owner)->postJson(route('meetings.emails.test', $room->id), $draft)->assertOk()
            ->assertJsonPath('message', 'Test sent to owner@example.com.');
        Mail::assertSent(MeetCustomMail::class, fn (MeetCustomMail $mail) => $mail->hasTo('owner@example.com') && $mail->test
            && $mail->envelope()->subject === '[Test] Ana, Sales webinar starts in 2 hours');

        foreach (range(1, 4) as $i) {
            $this->actingAs($owner)->postJson(route('meetings.emails.test', $room->id), $draft)->assertOk();
        }
        $this->actingAs($owner)->postJson(route('meetings.emails.test', $room->id), $draft)->assertTooManyRequests();
        Mail::assertSent(MeetCustomMail::class, 5);
    }

    public function test_a_custom_reminder_goes_in_the_hosts_words(): void
    {
        $room = $this->room(User::factory()->onPlan('starter')->create(), [
            'scheduledAt' => now()->addMinutes(80),
            'reminders' => ['offsets' => [90]],
            'emails' => ['reminders' => [['minutes' => 90, 'subject' => 'Almost time, {first_name}: {starts_in}', 'body' => 'See you at {time}.']]],
        ]);
        $registration = MeetRegistration::create(['roomId' => $room->id, 'token' => MeetRegistration::newToken(), 'name' => 'Ana', 'email' => 'ana@example.com']);
        $registration->forceFill(['created_at' => now()->subDay()])->save();

        $this->artisan('meet:reminders')->assertSuccessful();

        Mail::assertSent(MeetReminderMail::class, fn (MeetReminderMail $mail) => $mail->offset === 90 && $mail->envelope()->subject === 'Almost time, Ana: in 90 minutes'
            && str_contains($mail->render(), 'See you at '.$room->scheduledAt->copy()->timezone('Asia/Manila')->format('g:i A').'.'));
    }
}
