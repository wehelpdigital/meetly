<?php

namespace Tests\Feature\Crm;

use App\Models\CrmActivity;
use App\Models\CrmContact;
use App\Models\CrmField;
use App\Models\CrmTag;
use App\Models\MeetRoom;
use App\Models\MeetSession;
use App\Models\User;
use App\Services\Account\AccountDeletion;
use App\Services\Meet\MeetRooms;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Meet\MakesMeetings;
use Tests\TestCase;

/**
 * One contact's page: what they did in each meeting told in words ("Joined 7:02 PM (2 min after start) · Left
 * 7:48 PM · stayed 46 of 50 min (92%) · Clicked Vlog Camera Kit at 7:30 PM"), their details, fields, tags and
 * notes to edit, and deleting them. A meeting's People tab shows the same people, one row each. Deleting the
 * account deletes every contact.
 */
class ContactPageTest extends TestCase
{
    use MakesMeetings;
    use RefreshDatabase;

    private User $owner;

    private MeetRoom $room;

    private MeetSession $session;

    private CrmContact $ana;

    protected function setUp(): void
    {
        parent::setUp();
        MeetRooms::flush();
        $this->owner = User::factory()->create();
        $this->room = $this->meetRoom($this->owner, ['title' => 'Camera basics', 'mode' => 'webinar', 'scheduledAt' => $this->manila('2026-12-22 19:00'), 'durationMinutes' => 50]);
        $this->session = MeetSession::create(['roomId' => $this->room->id, 'usersId' => $this->owner->id, 'engine' => 'p2p', 'startedAt' => $this->manila('2026-12-22 18:58'), 'endedAt' => $this->manila('2026-12-22 19:50')]);
        $this->ana = CrmContact::factory()->create(['user_id' => $this->owner->id, 'email' => 'ana@example.com', 'name' => 'Ana Santos', 'source' => 'webinar']);
    }

    private function manila(string $time): Carbon
    {
        return Carbon::parse($time, 'Asia/Manila');
    }

    private function did(string $kind, string $at, array $attributes = [], ?CrmContact $contact = null): CrmActivity
    {
        $contact ??= $this->ana;

        return CrmActivity::factory()->create([
            'contact_id' => $contact->id, 'user_id' => $contact->user_id, 'room_id' => $this->room->id,
            'session_id' => in_array($kind, ['registered', 'booked'], true) ? null : $this->session->id,
            'kind' => $kind, 'at' => $this->manila($at),
        ] + $attributes);
    }

    private function visit(string $in, string $out, array $data = [], ?CrmContact $contact = null): CrmActivity
    {
        $seconds = (int) $this->manila($in)->diffInSeconds($this->manila($out));
        $visit = $this->did('joined', $in, ['ended_at' => $this->manila($out), 'seconds' => $seconds, 'data' => $data + ['title' => 'Camera basics', 'after_s' => (int) $this->manila('2026-12-22 19:00')->diffInSeconds($this->manila($in), false)]], $contact);
        $this->did('left', $out, ['seconds' => $seconds, 'data' => ['visit_id' => $visit->id, 'seconds' => $seconds]], $contact);

        return $visit;
    }

    public function test_the_page_tells_what_they_did_in_each_meeting(): void
    {
        $this->did('registered', '2026-12-20 10:15', ['data' => ['source' => 'form', 'title' => 'Camera basics']]);
        $this->visit('2026-12-22 19:02', '2026-12-22 19:48');
        $this->did('clicked_product', '2026-12-22 19:30', ['data' => ['product' => 'Vlog Camera Kit', 'source' => 'stage']]);
        $this->did('typed_code', '2026-12-22 19:31', ['data' => ['product' => 'Vlog Camera Kit', 'code' => 'CAM']]);
        $this->did('poll_answer', '2026-12-22 19:20', ['data' => ['question' => 'Phone or camera?', 'answer' => ['Camera'], 'quiz' => false]]);
        $this->did('poll_answer', '2026-12-22 19:25', ['data' => ['question' => 'Which lens?', 'answer' => ['35 mm'], 'quiz' => true, 'correct' => true]]);
        $this->did('chat', '2026-12-22 19:05', ['quantity' => 3]);
        $this->did('question', '2026-12-22 19:40', ['data' => ['text' => 'Does it work with a phone?']]);
        $this->did('raised_hand', '2026-12-22 19:41');
        $this->did('certificate', '2026-12-22 19:52', ['data' => ['minutes' => 46]]);

        $this->actingAs($this->owner)->get(route('contacts.show', $this->ana->id))
            ->assertOk()
            ->assertSee('data-contact-timeline', false)
            ->assertSee('Registered Dec 20 via the join form · Joined 7:02 PM (2 min after start) · Left 7:48 PM · stayed 46 of 50 min (92%) · Clicked Vlog Camera Kit at 7:30 PM · Typed CAM (Vlog Camera Kit) at 7:31 PM · Answered 2 polls · 3 chat messages')
            ->assertSee('Answered “Which lens?”: 35 mm (right)')
            ->assertSee('Asked “Does it work with a phone?”')
            ->assertSee('Raised a hand at 7:41 PM')
            ->assertSee('Got a certificate (46 min)')
            ->assertSee('Sent 3 chat messages')
            ->assertSee(route('meetings.show', $this->room->id), false);
    }

    public function test_coming_back_shows_each_visit_and_the_time_away(): void
    {
        $this->visit('2026-12-22 18:55', '2026-12-22 19:20');
        $this->visit('2026-12-22 19:25', '2026-12-22 19:48', ['again' => true]);

        $this->actingAs($this->owner)->get(route('contacts.show', $this->ana->id))
            ->assertOk()
            ->assertSee('Joined 6:55 PM (5 min early) · Left 7:20 PM · Came back 7:25 PM · Left 7:48 PM · stayed 48 of 50 min (96%) · 2 visits, away 5 min');
    }

    public function test_the_meetings_people_tab_shows_each_contact_and_how_they_took_part(): void
    {
        $this->visit('2026-12-22 19:02', '2026-12-22 19:48');
        $this->did('clicked_product', '2026-12-22 19:30', ['data' => ['product' => 'Vlog Camera Kit']]);
        $ben = CrmContact::factory()->create(['user_id' => $this->owner->id, 'email' => 'ben@example.com', 'name' => 'Ben Cruz']);
        $this->did('registered', '2026-12-21 09:00', ['data' => ['source' => 'form']], $ben);

        $this->actingAs($this->owner)->get(route('meetings.show', $this->room->id))
            ->assertOk()
            ->assertSee('data-people-involvement', false)
            ->assertSee('data-person="'.$this->ana->id.'"', false)
            ->assertSee('46 min')
            ->assertSee('92% of it')
            ->assertSee('Dec 22 · 7:02 PM → 7:48 PM · 46 min')
            ->assertSee('Vlog Camera Kit · 7:30 PM')
            ->assertSee('data-person="'.$ben->id.'"', false)
            ->assertSee('Registered, didn’t come')
            ->assertSee(route('contacts.index', ['meeting' => $this->room->id]), false);
    }

    public function test_the_people_tab_says_when_the_meeting_keeps_no_contacts(): void
    {
        $this->room->forceFill(['crm' => ['on' => false]])->save();

        $this->actingAs($this->owner)->get(route('meetings.show', $this->room->id))
            ->assertOk()
            ->assertSee('doesn’t add its people to your contacts');
    }

    public function test_their_details_fields_tags_and_notes_can_be_changed(): void
    {
        CrmField::factory()->create(['user_id' => $this->owner->id, 'label' => 'Company', 'key' => 'company']);
        CrmField::factory()->create(['user_id' => $this->owner->id, 'label' => 'Budget', 'key' => 'budget', 'type' => 'choice', 'options' => ['Low', 'High']]);
        $vip = CrmTag::factory()->create(['user_id' => $this->owner->id, 'name' => 'VIP']);
        $old = CrmTag::factory()->create(['user_id' => $this->owner->id, 'name' => 'Old']);
        $theirs = CrmTag::factory()->create(['name' => 'Not mine']);
        $this->ana->forceFill(['fields' => ['company' => 'Acme', 'budget' => 'Low', 'gone' => 'kept']])->save();
        $this->ana->tags()->attach($old->id, ['auto' => false, 'created_at' => now()]);

        $this->actingAs($this->owner)->get(route('contacts.show', $this->ana->id))
            ->assertOk()
            ->assertSee('data-contact-form', false)
            ->assertSee('value="Acme"', false)
            ->assertSee('<option value="Low" selected>Low</option>', false);

        $this->actingAs($this->owner)->put(route('contacts.update', $this->ana->id), [
            'email' => 'ANA.S@example.com', 'name' => 'Ana S.', 'phone' => '', 'notes' => 'Wants the kit',
            'fields' => ['company' => '', 'budget' => 'High', 'gone' => 'x', 'nope' => 'y'],
            'tagsSent' => 1, 'tags' => [$vip->id, $theirs->id], 'newTags' => ['Buyer'],
        ])->assertRedirect(route('contacts.show', $this->ana->id))->assertSessionHas('success', 'Saved.');

        $this->ana->refresh();
        $this->assertSame('ana.s@example.com', $this->ana->email);
        $this->assertSame('Ana S.', $this->ana->name);
        $this->assertNull($this->ana->phone);
        $this->assertSame('Wants the kit', $this->ana->notes);
        $this->assertSame(['budget' => 'High', 'gone' => 'kept'], $this->ana->fields);
        $this->assertEqualsCanonicalizing(['VIP', 'Buyer'], $this->ana->tags()->pluck('name')->all());
    }

    public function test_the_email_cant_be_another_contacts(): void
    {
        CrmContact::factory()->create(['user_id' => $this->owner->id, 'email' => 'ben@example.com']);

        $this->actingAs($this->owner)->put(route('contacts.update', $this->ana->id), ['email' => 'ben@example.com'])
            ->assertSessionHasErrorsIn('contact', ['email' => 'Another of your contacts has that e-mail.']);
        $this->assertSame('ana@example.com', $this->ana->fresh()->email);
    }

    public function test_deleting_a_contact_deletes_what_they_did_but_not_the_meeting(): void
    {
        $vip = CrmTag::factory()->create(['user_id' => $this->owner->id, 'name' => 'VIP']);
        $this->ana->tags()->attach($vip->id, ['auto' => false, 'created_at' => now()]);
        $this->visit('2026-12-22 19:02', '2026-12-22 19:48');

        $this->actingAs($this->owner)->delete(route('contacts.destroy', $this->ana->id))
            ->assertRedirect(route('contacts.index'))
            ->assertSessionHas('success', '“Ana Santos” and what they did are deleted.');

        $this->assertModelMissing($this->ana);
        $this->assertSame(0, CrmActivity::count());
        $this->assertSame(0, DB::table('crm_contact_tag')->count());
        $this->assertModelExists($vip);
        $this->assertModelExists($this->room);
    }

    public function test_deleting_the_account_deletes_its_contacts_tags_fields_and_activities(): void
    {
        CrmTag::factory()->create(['user_id' => $this->owner->id]);
        CrmField::factory()->create(['user_id' => $this->owner->id]);
        $this->ana->tags()->attach(CrmTag::first()->id, ['auto' => false, 'created_at' => now()]);
        $this->visit('2026-12-22 19:02', '2026-12-22 19:48');
        $someoneElse = CrmContact::factory()->create();
        CrmActivity::factory()->create(['contact_id' => $someoneElse->id]);

        app(AccountDeletion::class)->delete($this->owner, 'Asked to');

        $this->assertSame(0, CrmContact::where('user_id', $this->owner->id)->count());
        $this->assertSame(0, CrmTag::where('user_id', $this->owner->id)->count());
        $this->assertSame(0, CrmField::where('user_id', $this->owner->id)->count());
        $this->assertSame(0, CrmActivity::where('user_id', $this->owner->id)->count());
        $this->assertSame(0, DB::table('crm_contact_tag')->count());
        $this->assertModelExists($someoneElse);
        $this->assertSame(1, CrmActivity::count());
    }
}
