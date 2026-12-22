<?php

namespace Tests\Feature\Meet;

use App\Mail\CertificateMail;
use App\Models\Certificate;
use App\Models\CertificateDesign;
use App\Models\MeetParticipant;
use App\Models\MeetRegistration;
use App\Models\MeetRoom;
use App\Models\MeetSession;
use App\Models\User;
use App\Services\Meet\MeetRooms;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * A meeting's certificates of attendance (its page's Certificates tab and
 * meet:certificates): the owner turns them on with a design and a rule
 * (minutes or a share of the time), and once a session has ended every guest
 * who stayed long enough gets one, once, by e-mail when asked; hosts don't.
 * The owner also gives one by hand or for a past session, sends one again,
 * takes one back and prints them all.
 */
class MeetCertificatesTest extends TestCase
{
    use MakesMeetings;
    use RefreshDatabase;

    private int $peer = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        Mail::fake();
        MeetRooms::flush();
        $this->travelTo(Carbon::parse('2026-12-22 11:10', 'Asia/Manila'));
    }

    /**
     * A room giving certificates with a design of its owner's.
     *
     * @param  array<string, mixed>  $settings
     */
    private function givingRoom(array $settings = [], ?User $owner = null): MeetRoom
    {
        $owner ??= User::factory()->create();
        $design = CertificateDesign::factory()->create(['user_id' => $owner->id]);

        return $this->meetRoom($owner, ['title' => 'Online Selling 101', 'certificates' => $settings + [
            'on' => true, 'designId' => $design->id, 'rule' => 'minutes', 'minutes' => 30, 'percent' => 75, 'email' => true,
            'since' => Carbon::parse('2026-12-22 08:00', 'Asia/Manila')->toIso8601String(),
        ]]);
    }

    /** A session of the room, 10:00 to 11:00 Manila time unless said. */
    private function endedSession(MeetRoom $room, string $from = '2026-12-22 10:00', string $to = '2026-12-22 11:00'): MeetSession
    {
        return MeetSession::create(['roomId' => $room->id, 'usersId' => $room->usersId, 'engine' => 'p2p', 'startedAt' => Carbon::parse($from, 'Asia/Manila'), 'endedAt' => Carbon::parse($to, 'Asia/Manila')]);
    }

    /** @param  array<string, mixed>  $more */
    private function stayed(MeetSession $session, string $name, int $minutes, array $more = []): MeetParticipant
    {
        return MeetParticipant::create($more + [
            'roomId' => $session->roomId, 'sessionId' => $session->id, 'peerId' => 'p-'.(++$this->peer), 'secretHash' => hash('sha256', 'x'),
            'name' => $name, 'role' => 'guest', 'status' => 'left', 'seconds' => $minutes * 60,
        ]);
    }

    private function registered(MeetRoom $room, string $name, string $email): MeetRegistration
    {
        return MeetRegistration::create(['roomId' => $room->id, 'token' => MeetRegistration::newToken(), 'name' => $name, 'email' => $email]);
    }

    public function test_guests_who_stayed_long_enough_get_one_once_the_session_ends(): void
    {
        $room = $this->givingRoom();
        $session = $this->endedSession($room);
        $ana = $this->registered($room, 'Ana Reyes', 'ana@example.com');
        $carla = User::factory()->create(['email' => 'carla@example.com']);
        $this->stayed($session, 'Ana', 40, ['registrationId' => $ana->id]);
        $this->stayed($session, 'Ben', 20);
        $this->stayed($session, 'Carla', 18, ['usersId' => $carla->id]);
        $this->stayed($session, 'Carla', 15, ['usersId' => $carla->id]); // came back: the time adds up
        $this->stayed($session, '  ', 60);
        $this->stayed($session, 'Host', 60, ['role' => 'host', 'usersId' => $room->usersId]);
        $this->stayed($session, 'Cohost', 60, ['role' => 'cohost']);

        $this->artisan('meet:certificates')->expectsOutput('2 certificates given, 2 e-mailed.')->assertSuccessful();

        $given = Certificate::where('room_id', $room->id)->orderBy('name')->get();
        $this->assertSame(['Ana Reyes', 'Carla'], $given->pluck('name')->all());
        $this->assertSame([40, 33], $given->pluck('minutes')->all());
        $this->assertSame(['ana@example.com', 'carla@example.com'], $given->pluck('email')->all());
        $this->assertSame('Online Selling 101', $given[0]->event);
        $this->assertSame('2026-12-22', $given[0]->held_on->format('Y-m-d'));
        $this->assertMatchesRegularExpression('/^[A-Z2-9]{4}-[A-Z2-9]{4}-[A-Z2-9]{4}$/', $given[0]->code);
        $this->assertNotNull($given[0]->emailed_at);
        $this->assertNotNull($session->fresh()->certificatesAt);
        Mail::assertSent(CertificateMail::class, fn (CertificateMail $m) => $m->hasTo('ana@example.com') && str_contains($m->render(), $given[0]->url()));
        Mail::assertSent(CertificateMail::class, 2);

        // nobody gets two: not when it runs again, nor when the session is picked up again and ends later
        $this->travel(10)->minutes();
        $session->forceFill(['endedAt' => now()->subMinutes(4)])->save();
        $this->artisan('meet:certificates')->expectsOutput('0 certificates given, 0 e-mailed.');
        $this->assertSame(2, Certificate::count());
        Mail::assertSent(CertificateMail::class, 2);
    }

    public function test_the_share_of_the_time_rule(): void
    {
        $room = $this->givingRoom(['rule' => 'percent', 'percent' => 75]);
        $session = $this->endedSession($room);
        $this->stayed($session, 'Stayed 45 minutes', 45);
        $this->stayed($session, 'Stayed 44 minutes', 44);

        $this->artisan('meet:certificates');

        $this->assertSame(['Stayed 45 minutes'], Certificate::pluck('name')->all());
    }

    public function test_it_waits_a_few_minutes_and_leaves_sessions_from_before_it_was_on(): void
    {
        $room = $this->givingRoom(['email' => false]);
        $old = $this->endedSession($room, '2026-12-22 06:00', '2026-12-22 07:00');
        $this->stayed($old, 'Early bird', 60);
        $session = $this->endedSession($room, '2026-12-22 10:10', '2026-12-22 11:09');
        $this->stayed($session, 'Ana', 59);

        $this->artisan('meet:certificates')->expectsOutput('0 certificates given, 0 e-mailed.');

        $this->travel(3)->minutes();
        $this->artisan('meet:certificates')->expectsOutput('1 certificate given, 0 e-mailed.');
        $this->assertSame(['Ana'], Certificate::pluck('name')->all());
        $this->assertNull(Certificate::first()->emailed_at);
        Mail::assertNothingSent();
    }

    public function test_rooms_with_certificates_off_give_none(): void
    {
        $room = $this->givingRoom(['on' => false]);
        $this->stayed($this->endedSession($room), 'Ana', 60);

        $this->artisan('meet:certificates');

        $this->assertSame(0, Certificate::count());
    }

    public function test_the_owner_turns_them_on_with_a_design_and_a_rule(): void
    {
        $owner = User::factory()->create();
        $room = $this->meetRoom($owner);
        $design = CertificateDesign::factory()->create(['user_id' => $owner->id, 'name' => 'Seminar green']);
        $someoneElses = CertificateDesign::factory()->create();

        $this->actingAs($owner)->get(route('meetings.show', $room->id))
            ->assertOk()
            ->assertSee('data-tab="certificates"', false)
            ->assertSee('Seminar green')
            ->assertSee('Free on every plan');

        $this->actingAs($owner)->put(route('meetings.certificates', $room->id), ['on' => 1, 'designId' => $someoneElses->id, 'rule' => 'minutes', 'minutes' => 30])
            ->assertSessionHasErrorsIn('certificates', ['designId']);
        $this->actingAs($owner)->put(route('meetings.certificates', $room->id), ['on' => 1, 'rule' => 'minutes', 'minutes' => 30])
            ->assertSessionHasErrorsIn('certificates', ['designId']);
        $this->actingAs($owner)->put(route('meetings.certificates', $room->id), ['on' => 1, 'designId' => $design->id, 'rule' => 'percent'])
            ->assertSessionHasErrorsIn('certificates', ['percent']);

        $this->actingAs($owner)->put(route('meetings.certificates', $room->id), ['on' => 1, 'designId' => $design->id, 'rule' => 'percent', 'percent' => 80, 'email' => 0])
            ->assertRedirect(route('meetings.show', $room->id).'#certificates')
            ->assertSessionHas('success');
        $saved = $room->fresh()->certificates;
        $this->assertTrue($saved['on']);
        $this->assertSame($design->id, $saved['designId']);
        $this->assertSame(['percent', 80, false], [$saved['rule'], $saved['percent'], $saved['email']]);
        $this->assertTrue(now()->eq(Carbon::parse($saved['since'])));

        $this->actingAs(User::factory()->create())->put(route('meetings.certificates', $room->id), ['on' => 0, 'rule' => 'minutes', 'minutes' => 5])->assertNotFound();
    }

    public function test_the_owner_gives_one_by_hand_sends_it_again_and_takes_it_back(): void
    {
        $room = $this->givingRoom();
        $owner = User::find($room->usersId);

        $this->actingAs($owner)->post(route('meetings.certificates.give', $room->id), ['name' => 'Joy Santos', 'email' => 'Joy@Example.com', 'date' => '2026-12-20', 'send' => 1])
            ->assertRedirect(route('meetings.show', $room->id).'#certificates')
            ->assertSessionHas('success', 'Certificate given to Joy Santos and e-mailed.');
        $certificate = Certificate::sole();
        $this->assertSame(['Joy Santos', 'joy@example.com', '2026-12-20'], [$certificate->name, $certificate->email, $certificate->held_on->format('Y-m-d')]);
        Mail::assertSent(CertificateMail::class, 1);

        $this->actingAs($owner)->post(route('meetings.certificates.give', $room->id), ['name' => 'Joy Santos', 'email' => 'joy@example.com', 'date' => '2026-12-20'])
            ->assertSessionHas('error');
        $this->assertSame(1, Certificate::count());

        $this->actingAs($owner)->post(route('meetings.certificates.send', [$room->id, $certificate->id]))->assertSessionHas('success');
        Mail::assertSent(CertificateMail::class, 2);

        $this->actingAs($owner)->get(route('meetings.show', $room->id))
            ->assertOk()
            ->assertSee('Joy Santos')
            ->assertSee($certificate->code);

        $this->actingAs($owner)->delete(route('meetings.certificates.revoke', [$room->id, $certificate->id]))->assertSessionHas('success');
        $this->assertTrue($certificate->fresh()->isRevoked());
        $this->get(route('certificates.show', $certificate->code))->assertSee('This certificate was taken back');
        $this->actingAs($owner)->post(route('meetings.certificates.send', [$room->id, $certificate->id]))->assertNotFound();

        $this->actingAs(User::factory()->create())->delete(route('meetings.certificates.revoke', [$room->id, $certificate->id]))->assertNotFound();
    }

    public function test_certificates_for_a_session_that_already_ended_and_printing_them_all(): void
    {
        $room = $this->givingRoom(['on' => false, 'email' => false]);
        $owner = User::find($room->usersId);
        $session = $this->endedSession($room, '2026-12-01 10:00', '2026-12-01 11:00');
        $this->stayed($session, 'Ana', 50);
        $this->stayed($session, 'Ben', 35);
        $this->stayed($session, 'Cris', 10);

        $this->actingAs($owner)->post(route('meetings.certificates.session', $room->id), ['session' => $session->id])
            ->assertSessionHas('success', '2 certificates given.');
        $this->assertSame(['Ana', 'Ben'], Certificate::orderBy('name')->pluck('name')->all());
        $this->assertSame('2026-12-01', Certificate::first()->held_on->format('Y-m-d'));

        $this->actingAs($owner)->post(route('meetings.certificates.session', $room->id), ['session' => $session->id])
            ->assertSessionHas('success', fn (string $m) => str_starts_with($m, 'Nobody new stayed long enough'));

        $this->actingAs($owner)->get(route('meetings.certificates.print', $room->id))
            ->assertOk()
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
            ->assertSee('2 pages, one certificate on each')
            ->assertSee('@page { size: 297mm 210mm; margin: 0; }', false)
            ->assertSeeInOrder(['Ana', 'Ben']);
        $this->actingAs($owner)->get(route('meetings.certificates.print', ['room' => $room->id, 'date' => '2026-12-02']))->assertNotFound();

        $other = $this->meetRoom(User::factory()->create());
        $this->actingAs($owner)->post(route('meetings.certificates.session', $other->id), ['session' => $session->id])->assertNotFound();
        $this->actingAs(User::factory()->create())->get(route('meetings.certificates.print', $room->id))->assertNotFound();
    }
}
