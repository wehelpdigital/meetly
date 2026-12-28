<?php

namespace Tests\Feature\Crm;

use App\Models\CertificateDesign;
use App\Models\CrmActivity;
use App\Models\CrmContact;
use App\Models\MeetParticipant;
use App\Models\MeetPoll;
use App\Models\MeetRegistration;
use App\Models\MeetRoom;
use App\Models\Product;
use App\Models\User;
use App\Services\Certificates\Certificates;
use App\Services\Crm\CrmTracker;
use App\Services\Media\MediaStorage;
use App\Services\Meet\MeetRooms;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Meet\MakesMeetings;
use Tests\Feature\Recordings\MakesRecordings;
use Tests\TestCase;

/**
 * What a contact does in a meeting is kept as activities: each visit (in and out, how long; coming back is another
 * visit), how much of a pre-recorded webinar they saw, product clicks and codes, poll answers, questions, how much
 * they chatted (not what), raised hands and certificates. Only people the room has an e-mail for are followed, and
 * only when the room keeps contacts.
 */
class CrmTrackingTest extends TestCase
{
    use MakesMeetings;
    use MakesRecordings;
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        Mail::fake();
        Storage::fake(MediaStorage::diskName());
        MeetRooms::flush();
        $this->withoutDefer();
        $this->freezeSecond();
        $this->owner = User::factory()->onPlan('starter')->create();
    }

    private function registration(MeetRoom $room, string $name = 'Ana Santos', string $email = 'ana@example.com'): MeetRegistration
    {
        return MeetRegistration::create(['roomId' => $room->id, 'token' => MeetRegistration::newToken(), 'name' => $name, 'email' => $email]);
    }

    /** @return array<string, mixed> */
    private function joinRegistered(MeetRoom $room, MeetRegistration $registration, array $extra = []): array
    {
        return $this->joinAsGuest($room, $registration->name, ['registration' => $registration->token] + $extra);
    }

    /** @param  array<string, mixed>  $joined */
    private function leave(array $joined): void
    {
        $this->postJson(route('meet-api.leave'), [], $this->peerHeaders($joined))->assertOk();
    }

    public function test_a_visit_keeps_when_they_came_how_late_and_when_they_left(): void
    {
        $room = $this->meetRoom($this->owner, ['title' => 'Camera basics', 'scheduledAt' => now()->addMinutes(2), 'durationMinutes' => 50]);
        $ana = $this->registration($room);
        $this->joinAsHost($room);
        $this->travel(4)->minutes();

        $joined = $this->joinRegistered($room, $ana);
        $this->travel(46)->minutes();
        $this->poll($joined)->assertOk();
        $this->leave($joined);

        $contact = CrmContact::sole();
        $visit = CrmActivity::where('kind', 'joined')->sole();
        $this->assertSame($contact->id, $visit->contact_id);
        $this->assertSame(120, $visit->data['after_s']);
        $this->assertSame('Camera basics', $visit->data['title']);
        $this->assertFalse($visit->data['again']);
        $this->assertSame(46 * 60, $visit->seconds);
        $this->assertTrue($visit->ended_at->eq(now()));
        $this->assertNotNull($visit->session_id);
        $this->assertSame(MeetParticipant::where('name', 'Ana Santos')->value('id'), $visit->participant_id);

        $left = CrmActivity::where('kind', 'left')->sole();
        $this->assertTrue($left->at->eq(now()));
        $this->assertSame($visit->id, $left->data['visit_id']);
        $this->assertTrue($contact->fresh()->last_seen_at->eq(now()));
    }

    public function test_coming_back_is_another_visit_and_a_reload_is_not(): void
    {
        $room = $this->meetRoom($this->owner);
        $ana = $this->registration($room);
        $host = $this->joinAsHost($room);

        $joined = $this->joinRegistered($room, $ana);
        $this->travel(1)->minutes();
        $this->poll($host);
        $this->joinRegistered($room, $ana, ['rejoin' => ['peerId' => $joined['peerId'], 'secret' => $joined['secret']]]); // a reload
        $this->assertSame(1, CrmActivity::where('kind', 'joined')->count());

        $this->travel(1)->minutes();
        $this->poll($host);
        $this->leave($joined);
        $this->travel(20)->seconds();
        $this->poll($host);
        $this->joinRegistered($room, $ana, ['rejoin' => ['peerId' => $joined['peerId'], 'secret' => $joined['secret']]]);

        $visits = CrmActivity::where('kind', 'joined')->orderBy('id')->get();
        $this->assertCount(2, $visits);
        $this->assertSame(120, $visits[0]->seconds);
        $this->assertSame($visits[0]->session_id, $visits[1]->session_id);
        $this->assertNull($visits[1]->ended_at);
        $this->assertTrue($visits[1]->data['again']);
        $this->assertSame($visits[0]->participant_id, $visits[1]->participant_id);
    }

    public function test_the_host_ending_the_meeting_and_a_closed_tab_close_the_visits(): void
    {
        $room = $this->meetRoom($this->owner);
        $host = $this->joinAsHost($room);
        $ana = $this->joinRegistered($room, $this->registration($room));
        $ben = $this->joinRegistered($room, $this->registration($room, 'Ben', 'ben@example.com'));
        $this->travel(10)->minutes();
        $this->poll($host);
        $this->poll($ana);
        $this->travel(1)->minutes(); // Ben's tab closed 11 minutes ago, Ana is still here

        $this->artisan('meet:prune')->assertSuccessful();

        $ben = CrmActivity::where('kind', 'joined')->whereHas('contact', fn ($q) => $q->where('email', 'ben@example.com'))->sole();
        $this->assertSame(0, $ben->seconds, 'Ben was last seen when he came in');
        $this->assertNull(CrmActivity::where('kind', 'joined')->whereHas('contact', fn ($q) => $q->where('email', 'ana@example.com'))->sole()->ended_at);

        $this->hostAction($host, ['action' => 'end'])->assertOk();

        $this->assertSame(0, CrmActivity::where('kind', 'joined')->whereNull('ended_at')->count());
        $this->assertSame(11 * 60, CrmActivity::where('kind', 'joined')->whereHas('contact', fn ($q) => $q->where('email', 'ana@example.com'))->sole()->seconds);
        $this->assertSame(2, CrmActivity::where('kind', 'left')->count());
    }

    public function test_a_removed_guest_s_visit_ends_when_they_were_removed(): void
    {
        $room = $this->meetRoom($this->owner);
        $host = $this->joinAsHost($room);
        $ana = $this->joinRegistered($room, $this->registration($room));
        $this->travel(5)->minutes();
        $this->poll($ana);

        $this->hostAction($host, ['action' => 'remove', 'peerId' => $ana['peerId']])->assertOk();

        $this->assertSame(300, CrmActivity::where('kind', 'joined')->sole()->seconds);
    }

    public function test_a_pre_recorded_webinar_keeps_how_much_of_the_video_they_saw(): void
    {
        $video = $this->makeMedia($this->owner, ['name' => 'Launch talk.mp4', 'durationMs' => 600_000]);
        $this->giveWebinarTime($this->owner, 600);
        $room = $this->meetRoom($this->owner, [
            'mode' => 'webinar', 'webinarKind' => 'recorded', 'videoMediaId' => $video->id, 'videoSeconds' => 600,
            'scheduledAt' => now()->subMinutes(2), 'durationMinutes' => 10, 'settings' => ['maxPeople' => 200],
        ]);
        $ana = $this->joinRegistered($room, $this->registration($room));
        $this->travel(5)->minutes();
        $this->poll($ana);

        $this->leave($ana);

        $watched = CrmActivity::where('kind', 'watched')->sole();
        $this->assertSame(300, $watched->seconds);
        $this->assertSame(['video_seconds' => 600, 'from_s' => 120, 'to_s' => 420, 'percent' => 50], array_intersect_key($watched->data, array_flip(['video_seconds', 'from_s', 'to_s', 'percent'])));
        $this->assertTrue(CrmActivity::where('kind', 'joined')->sole()->data['recorded']);
    }

    public function test_product_clicks_and_typed_codes(): void
    {
        $room = $this->meetRoom($this->owner, ['title' => 'Friday live sale']);
        $kit = Product::factory()->for($this->owner)->create(['code' => 'CAM', 'name' => 'Vlog Camera Kit', 'link' => 'https://shop.example.com/kit']);
        $this->joinAsHost($room);
        $ana = $this->joinRegistered($room, $this->registration($room));

        $this->get(route('go', ['token' => $kit->token, 's' => 'stage', 'r' => $room->code, 'p' => $ana['peerId']]))->assertRedirect($kit->link);
        $this->postJson(route('meet-api.chat'), ['body' => 'CAM please'], $this->peerHeaders($ana))->assertOk();

        $click = CrmActivity::where('kind', 'clicked_product')->sole();
        $this->assertSame(['Vlog Camera Kit', 'stage', $kit->id], [$click->data['product'], $click->data['source'], $click->data['product_id']]);
        $code = CrmActivity::where('kind', 'typed_code')->sole();
        $this->assertSame('CAM', $code->data['code']);
        $this->assertSame($click->contact_id, $code->contact_id);
    }

    public function test_a_click_from_a_reminder_email_finds_the_registrant(): void
    {
        $room = $this->meetRoom($this->owner);
        $kit = Product::factory()->for($this->owner)->create(['link' => 'https://shop.example.com/kit']);
        $carla = $this->registration($room, 'Carla', 'carla@example.com');

        $this->get(route('go', ['token' => $kit->token, 's' => 'email', 'r' => $room->code, 'e' => $carla->token]))->assertRedirect($kit->link);

        $this->assertSame('carla@example.com', CrmActivity::where('kind', 'clicked_product')->sole()->contact->email);
    }

    public function test_polls_questions_chat_and_raised_hands(): void
    {
        $room = $this->meetRoom($this->owner);
        $host = $this->joinAsHost($room);
        $ana = $this->joinRegistered($room, $this->registration($room));
        $id = $this->postJson(route('meet-api.polls'), ['action' => 'save', 'poll' => ['question' => 'Which camera?', 'options' => ['Phone', 'Mirrorless']]], $this->peerHeaders($host))->json('data.poll.id');
        $this->postJson(route('meet-api.polls'), ['action' => 'launch', 'id' => $id], $this->peerHeaders($host))->assertOk();

        $this->postJson(route('meet-api.vote'), ['pollId' => $id, 'choices' => [1]], $this->peerHeaders($ana))->assertOk();
        $this->postJson(route('meet-api.ask'), ['body' => 'Does it work with an iPhone?'], $this->peerHeaders($ana))->assertOk();
        $this->postJson(route('meet-api.chat'), ['body' => 'Hello!'], $this->peerHeaders($ana))->assertOk();
        $this->postJson(route('meet-api.chat'), ['body' => 'Great tips'], $this->peerHeaders($ana))->assertOk();
        $this->postJson(route('meet-api.chat'), ['body' => 'From the host'], $this->peerHeaders($host))->assertOk();
        $this->poll($ana, ['meta' => ['hand' => true]])->assertOk();
        $this->poll($ana, ['meta' => ['hand' => true]])->assertOk();

        $vote = CrmActivity::where('kind', 'poll_answer')->sole();
        $this->assertSame(['Which camera?', ['Mirrorless'], false], [$vote->data['question'], $vote->data['answer'], $vote->data['quiz']]);
        $this->assertSame((int) MeetPoll::find($id)->id, $vote->data['poll_id']);
        $this->assertSame('Does it work with an iPhone?', CrmActivity::where('kind', 'question')->sole()->data['text']);
        $chat = CrmActivity::where('kind', 'chat')->sole();
        $this->assertSame(2, $chat->quantity);
        $this->assertNull($chat->data, 'what they wrote is not kept');
        $this->assertSame(1, CrmActivity::where('kind', 'raised_hand')->count());
        $this->assertSame(1, CrmContact::count(), 'the host is not a contact');
    }

    public function test_a_webinar_hand_is_kept(): void
    {
        $room = $this->webinarRoom($this->owner);
        $this->joinAsHost($room);
        $ana = $this->joinRegistered($room, $this->registration($room));

        $this->postJson(route('meet-api.stage'), ['action' => 'hand'], $this->peerHeaders($ana))->assertOk();

        $this->assertTrue(CrmActivity::where('kind', 'raised_hand')->sole()->data['webinar']);
    }

    public function test_a_certificate_is_kept(): void
    {
        $design = CertificateDesign::factory()->create(['user_id' => $this->owner->id]);
        $room = $this->meetRoom($this->owner, ['title' => 'Online Selling 101']);

        $certificate = Certificates::give($room, $design, ['person_key' => 'e:ana@example.com', 'name' => 'Ana Santos', 'email' => 'ana@example.com', 'minutes' => 55], now());

        $kept = CrmActivity::where('kind', 'certificate')->sole();
        $this->assertSame($certificate->id, $kept->data['certificate_id']);
        $this->assertSame(55, $kept->data['minutes']);
        $this->assertSame('ana@example.com', $kept->contact->email);
    }

    public function test_nothing_is_followed_when_the_room_keeps_no_contacts(): void
    {
        $room = $this->meetRoom($this->owner, ['crm' => ['on' => false]]);
        $kit = Product::factory()->for($this->owner)->create(['link' => 'https://shop.example.com/kit']);
        $this->joinAsHost($room);
        $ana = $this->joinRegistered($room, $this->registration($room));

        $this->postJson(route('meet-api.chat'), ['body' => 'Hi'], $this->peerHeaders($ana))->assertOk();
        $this->get(route('go', ['token' => $kit->token, 's' => 'stage', 'r' => $room->code, 'p' => $ana['peerId']]));
        $this->leave($ana);

        $this->assertSame(0, CrmContact::count());
        $this->assertSame(0, CrmActivity::count());
    }

    public function test_a_guest_nobody_knows_is_not_followed(): void
    {
        $room = $this->meetRoom($this->owner);
        $this->joinAsHost($room);
        $walkIn = $this->joinAsGuest($room, 'Walk-in');

        $this->postJson(route('meet-api.chat'), ['body' => 'Hi'], $this->peerHeaders($walkIn))->assertOk();
        $this->leave($walkIn);

        $this->assertSame(0, CrmActivity::count());
    }

    public function test_settling_twice_keeps_one_left_row(): void
    {
        $room = $this->meetRoom($this->owner);
        $this->joinAsHost($room);
        $ana = $this->joinRegistered($room, $this->registration($room));
        MeetParticipant::where('peerId', $ana['peerId'])->update(['status' => 'left', 'leftAt' => now()]);

        CrmTracker::settle($room);
        CrmTracker::settle($room);
        CrmTracker::settleAll();

        $this->assertSame(1, CrmActivity::where('kind', 'left')->count());
    }
}
