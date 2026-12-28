<?php

namespace Tests\Feature\Crm;

use App\Models\BookingPage;
use App\Models\CertificateDesign;
use App\Models\CrmActivity;
use App\Models\CrmContact;
use App\Models\CrmField;
use App\Models\CrmTag;
use App\Models\MeetMessage;
use App\Models\MeetRegistration;
use App\Models\MeetRoom;
use App\Models\Product;
use App\Models\User;
use App\Services\Bookings\BookingMaker;
use App\Services\Certificates\Certificates;
use App\Services\Crm\GuestPass;
use App\Services\Meet\MeetRooms;
use App\Support\PublicUrl;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Meet\MakesMeetings;
use Tests\TestCase;

/**
 * crm:backfill builds the contacts of past meetings, webinars and bookings, and what their people did, as live
 * tracking would have (raised hands were never stored), from the meetings' own records; running it again adds
 * nothing; it fills only empty fields; and it leaves out meetings that keep no contacts and the host.
 */
class CrmBackfillTest extends TestCase
{
    use MakesMeetings;
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        Mail::fake();
        MeetRooms::flush();
        $this->withoutDefer();
        $this->freezeSecond();
        PublicUrl::resolveUsing(fn () => ['93.184.216.34']);
        $this->owner = User::factory()->onPlan('starter')->create();
    }

    protected function tearDown(): void
    {
        PublicUrl::resolveUsing(null);
        parent::tearDown();
    }

    /** What happened before the CRM: nothing kept. */
    private function forgetCrm(): void
    {
        DB::table('crm_activities')->delete();
        DB::table('crm_contact_tag')->delete();
        DB::table('crm_contacts')->delete();
        DB::table('crm_tags')->delete();
        DB::table('crm_fields')->delete();
    }

    /** @return array<string, mixed> what the CRM holds, comparable */
    private function snapshot(): array
    {
        return [
            'contacts' => CrmContact::orderBy('email')->get()->map(fn (CrmContact $c) => [
                $c->email, $c->name, $c->source, $c->fields, $c->tags()->orderBy('name')->pluck('name')->all(),
            ])->all(),
            'fields' => CrmField::orderBy('key')->pluck('key')->all(),
            'activities' => CrmActivity::where('kind', '!=', 'raised_hand')->with('contact')->get()
                // left:{visit} and watch:{visit} name the visit's row, made again
                ->map(fn (CrmActivity $a) => implode('|', [$a->contact->email, $a->kind, preg_replace('/^(left|watch):\d+$/', '$1:visit', (string) $a->ref), $a->seconds, $a->quantity, $a->room_id]))
                ->sort()->values()->all(),
        ];
    }

    private function registration(MeetRoom $room, string $name, string $email, array $answers = []): MeetRegistration
    {
        $this->post(route('room.register.store', $room->code), ['name' => $name, 'email' => $email] + $answers)->assertRedirect();

        return MeetRegistration::where('roomId', $room->id)->where('email', $email)->sole();
    }

    public function test_it_builds_what_live_tracking_would_have_kept_and_running_it_again_adds_nothing(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-14 06:00', 'Asia/Manila'));
        $room = $this->meetRoom($this->owner, [
            'title' => 'Camera basics', 'scheduledAt' => now()->addMinutes(2), 'durationMinutes' => 50,
            'joinForm' => ['enabled' => true, 'phone' => 'optional', 'fields' => [['id' => 'company', 'label' => 'Company', 'type' => 'text', 'required' => false]]],
        ]);
        $ana = $this->registration($room, 'Ana Santos', 'ana@example.com', ['answers' => ['company' => 'Acme']]);
        $this->registration($room, 'Ben Cruz', 'ben@example.com'); // registered, never came
        $kit = Product::factory()->for($this->owner)->create(['code' => 'CAM', 'name' => 'Vlog Camera Kit', 'link' => 'https://shop.example.com/kit']);
        $signedIn = User::factory()->create(['name' => 'Dina Lim', 'email' => 'dina@example.com']);

        $host = $this->joinAsHost($room);
        $this->travel(4)->minutes();
        $joined = $this->joinAsGuest($room, 'Ana Santos', ['registration' => $ana->token]);

        $this->get(route('go', ['token' => $kit->token, 's' => 'stage', 'r' => $room->code, 'p' => $joined['peerId']]))->assertRedirect($kit->link);
        $this->postJson(route('meet-api.chat'), ['body' => 'CAM please'], $this->peerHeaders($joined))->assertOk();
        $this->postJson(route('meet-api.chat'), ['body' => 'Thanks'], $this->peerHeaders($joined))->assertOk();
        $this->postJson(route('meet-api.chat'), ['body' => 'From the host'], $this->peerHeaders($host))->assertOk();
        $id = $this->postJson(route('meet-api.polls'), ['action' => 'save', 'poll' => ['question' => 'Which camera?', 'options' => ['Phone', 'Mirrorless']]], $this->peerHeaders($host))->json('data.poll.id');
        $this->postJson(route('meet-api.polls'), ['action' => 'launch', 'id' => $id], $this->peerHeaders($host))->assertOk();
        $this->postJson(route('meet-api.vote'), ['pollId' => $id, 'choices' => [1]], $this->peerHeaders($joined))->assertOk();
        $this->postJson(route('meet-api.ask'), ['body' => 'Does it work with a phone?'], $this->peerHeaders($joined))->assertOk();
        $this->travel(46)->minutes();
        $this->poll($joined)->assertOk();
        $this->poll($host)->assertOk();
        $this->postJson(route('meet-api.leave'), [], $this->peerHeaders($joined))->assertOk();
        $this->hostAction($host, ['action' => 'end'])->assertOk();

        // someone signed in to LemonJuice, in a meeting with no join form
        $office = $this->meetRoom($this->owner, ['title' => 'Office hours']);
        $officeHost = $this->joinAsHost($office);
        $dina = $this->joinAsGuest($office, 'Dina', ['who' => GuestPass::for($office, $signedIn)]);
        $this->postJson(route('meet-api.chat'), ['body' => 'Hello'], $this->peerHeaders($dina))->assertOk();
        $this->travel(5)->minutes();
        $this->poll($dina)->assertOk();
        $this->poll($officeHost)->assertOk();
        $this->postJson(route('meet-api.leave'), [], $this->peerHeaders($dina))->assertOk();

        Certificates::give($room, CertificateDesign::factory()->create(['user_id' => $this->owner->id]), ['person_key' => 'e:ana@example.com', 'name' => 'Ana Santos', 'email' => 'ana@example.com', 'minutes' => 46], now());

        $page = BookingPage::factory()->for($this->owner, 'owner')->create(['title' => 'Discovery call', 'questions' => ['phone' => 'off', 'fields' => [['id' => 'goal', 'label' => 'Your goal', 'type' => 'text']]]]);
        $booking = app(BookingMaker::class)->book($page, CarbonImmutable::parse('2026-12-15 09:00', 'Asia/Manila'), [
            'name' => 'Carla Reyes', 'email' => 'carla@example.com', 'phone' => null, 'notes' => 'About the course',
            'answers' => ['goal' => ['label' => 'Your goal', 'value' => 'Grow my shop']], 'timezone' => 'Asia/Manila', 'ip' => null, 'userAgent' => null,
        ]);
        app(BookingMaker::class)->cancel($booking->fresh(), 'guest');

        $off = $this->meetRoom($this->owner, ['title' => 'Private call', 'crm' => ['on' => false], 'joinForm' => ['enabled' => true, 'fields' => []]]);
        $this->registration($off, 'Eve', 'eve@example.com');

        $live = $this->snapshot();
        $this->assertSame(['ana@example.com', 'ben@example.com', 'carla@example.com', 'dina@example.com'], array_column($live['contacts'], 0), 'the live tracking this is compared with');
        $this->assertContains('ana@example.com|chat|chat:'.CrmActivity::where('kind', 'chat')->value('participant_id').':'.CrmActivity::where('kind', 'chat')->value('session_id').'|0|2|'.$room->id, $live['activities']);

        $this->forgetCrm();
        $this->artisan('crm:backfill')->expectsOutputToContain('Contacts added: 4.')->assertSuccessful();

        $this->assertSame($live, $this->snapshot());
        $visit = CrmActivity::where('kind', 'joined')->whereHas('contact', fn ($q) => $q->where('email', 'ana@example.com'))->sole();
        $this->assertSame(46 * 60, $visit->seconds);
        $this->assertSame(120, $visit->data['after_s']);
        $this->assertTrue($visit->data['backfilled']);

        $this->artisan('crm:backfill')->expectsOutputToContain('Contacts added: 0.')->expectsOutputToContain('Activities added: none.')->assertSuccessful();
        $this->assertSame($live, $this->snapshot());
    }

    public function test_it_fills_only_empty_fields_with_the_newest_answer(): void
    {
        $form = fn (string $title) => ['title' => $title, 'joinForm' => ['enabled' => true, 'fields' => [['id' => 'company', 'label' => 'Company', 'type' => 'text', 'required' => false], ['id' => 'city', 'label' => 'City', 'type' => 'text', 'required' => false]]]];
        $first = $this->meetRoom($this->owner, $form('First webinar'));
        $second = $this->meetRoom($this->owner, $form('Second webinar'));
        $this->registration($first, 'Ana', 'ana@example.com', ['answers' => ['company' => 'Old Co', 'city' => 'Cebu']]);
        $this->travel(1)->days();
        $this->registration($second, 'Ana', 'ana@example.com', ['answers' => ['company' => 'New Co']]);
        $this->forgetCrm();
        CrmContact::factory()->create(['user_id' => $this->owner->id, 'email' => 'ana@example.com', 'fields' => ['city' => 'Davao']]);

        $this->artisan('crm:backfill', ['--user' => $this->owner->id])->assertSuccessful();

        $ana = CrmContact::sole();
        $this->assertSame(['city' => 'Davao', 'company' => 'New Co'], $ana->fields);
        $this->assertEqualsCanonicalizing(['First webinar', 'Second webinar'], $ana->tags->pluck('name')->all());
        $this->assertSame(2, CrmActivity::where('kind', 'registered')->count());
    }

    public function test_one_account_only_and_chat_counts_catch_up(): void
    {
        $other = User::factory()->onPlan('starter')->create();
        $mine = $this->meetRoom($this->owner, ['joinForm' => ['enabled' => true, 'fields' => []]]);
        $theirs = $this->meetRoom($other, ['joinForm' => ['enabled' => true, 'fields' => []]]);
        $ana = $this->registration($mine, 'Ana', 'ana@example.com');
        $this->registration($theirs, 'Ben', 'ben@example.com');
        $this->joinAsHost($mine);
        $joined = $this->joinAsGuest($mine, 'Ana', ['registration' => $ana->token]);
        $this->postJson(route('meet-api.chat'), ['body' => 'One'], $this->peerHeaders($joined))->assertOk();
        $this->forgetCrm();

        $this->artisan('crm:backfill', ['--user' => $this->owner->id])->assertSuccessful();
        $this->assertSame(['ana@example.com'], CrmContact::pluck('email')->all());
        $this->assertSame(1, CrmActivity::where('kind', 'chat')->sole()->quantity);
        $this->assertNull(CrmActivity::where('kind', 'joined')->sole()->ended_at, 'Ana is still in');

        // two more messages written while nothing was kept
        MeetMessage::withoutEvents(function () use ($mine, $joined) {
            foreach (['Two', 'Three'] as $body) {
                MeetMessage::create(['roomId' => $mine->id, 'participantId' => MeetMessage::where('body', 'One')->value('participantId'), 'peerId' => $joined['peerId'], 'name' => 'Ana', 'body' => $body, 'kind' => 'chat']);
            }
        });
        $this->artisan('crm:backfill')->assertSuccessful();

        $this->assertSame(3, CrmActivity::where('kind', 'chat')->whereHas('contact', fn ($q) => $q->where('email', 'ana@example.com'))->sole()->quantity);
        $this->assertSame(1, CrmActivity::where('kind', 'joined')->count());
        $this->assertSame(['ana@example.com', 'ben@example.com'], CrmContact::orderBy('email')->pluck('email')->all());
        $this->assertSame(0, CrmTag::where('user_id', $this->owner->id)->where('name', 'like', '%Ben%')->count());
    }

    public function test_it_takes_only_a_user_id(): void
    {
        $this->artisan('crm:backfill', ['--user' => 'ana'])->expectsOutputToContain('--user takes a user id.')->assertExitCode(2);
    }
}
