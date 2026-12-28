<?php

namespace Tests\Feature\Crm;

use App\Models\CrmActivity;
use App\Models\CrmContact;
use App\Models\CrmTag;
use App\Models\MeetRoom;
use App\Models\MeetSession;
use App\Models\User;
use App\Services\Crm\Engagement;
use App\Services\Crm\SessionTimeline;
use App\Services\Meet\MeetRooms;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Feature\Meet\MakesMeetings;
use Tests\TestCase;

/**
 * Customer analytics (Contacts › Analytics) and the engagement score: the numbers worked out from what contacts
 * did, the filters, the score's parts, the segments that open the Contacts list with the same people, the list's
 * score order, the contact page's score, a meeting's run timeline, the Starter plan gate, owner isolation and the
 * empty states.
 *
 * The story, in Philippine time, "today" being Dec 28, 2026 noon:
 *   Camera basics (webinar, Dec 22 19:00–19:50)  Ana registered Dec 20, came 19:02–19:48, clicked the Vlog Camera
 *                                                Kit, typed its code, answered 2 polls, sent 3 chat messages.
 *                                                Ben registered Dec 20 and never came. Cara came 19:10–19:35.
 *   Office hours (meeting, Dec 24 10:00–11:00)   Ana came 10:00–10:30.
 *   Next workshop (meeting, Jan 5)               Dan registered Dec 27; it hasn't run.
 */
class CustomerAnalyticsTest extends TestCase
{
    use MakesMeetings;
    use RefreshDatabase;

    private User $owner;

    private MeetRoom $webinar;

    private MeetRoom $office;

    private MeetRoom $upcoming;

    private MeetSession $webinarRun;

    private MeetSession $officeRun;

    private CrmContact $ana;

    private CrmContact $ben;

    private CrmContact $cara;

    private CrmContact $dan;

    protected function setUp(): void
    {
        parent::setUp();
        MeetRooms::flush();
        $this->travelTo($this->manila('2026-12-28 12:00'));
        $this->owner = User::factory()->onPlan('starter')->create();
        $this->webinar = $this->meetRoom($this->owner, ['title' => 'Camera basics', 'mode' => 'webinar', 'scheduledAt' => $this->manila('2026-12-22 19:00'), 'durationMinutes' => 50]);
        $this->office = $this->meetRoom($this->owner, ['title' => 'Office hours', 'scheduledAt' => $this->manila('2026-12-24 10:00'), 'durationMinutes' => 60]);
        $this->upcoming = $this->meetRoom($this->owner, ['title' => 'Next workshop', 'scheduledAt' => $this->manila('2027-01-05 10:00'), 'durationMinutes' => 60]);
        $this->webinarRun = $this->startRun($this->webinar, '2026-12-22 18:58', '2026-12-22 19:50');
        $this->officeRun = $this->startRun($this->office, '2026-12-24 10:00', '2026-12-24 11:00');

        $this->ana = $this->contact('ana@example.com', 'Ana Santos', 'webinar', '2026-12-20 10:15');
        $this->ben = $this->contact('ben@example.com', 'Ben Cruz', 'form', '2026-12-20 11:00');
        $this->cara = $this->contact('cara@example.com', 'Cara Reyes', 'join', '2026-12-22 19:10');
        $this->dan = $this->contact('dan@example.com', 'Dan Lim', 'form', '2026-11-01 09:00');

        $this->did($this->ana, $this->webinar, 'registered', '2026-12-20 10:15');
        $this->visit($this->ana, $this->webinar, $this->webinarRun, '2026-12-22 19:02', '2026-12-22 19:48');
        $this->did($this->ana, $this->webinar, 'clicked_product', '2026-12-22 19:30', ['data' => ['product_id' => 7, 'product' => 'Vlog Camera Kit']]);
        $this->did($this->ana, $this->webinar, 'typed_code', '2026-12-22 19:31', ['data' => ['product_id' => 7, 'product' => 'Vlog Camera Kit', 'code' => 'CAM']]);
        $this->did($this->ana, $this->webinar, 'poll_answer', '2026-12-22 19:20', ['data' => ['question' => 'Phone or camera?', 'answer' => ['Camera']]]);
        $this->did($this->ana, $this->webinar, 'poll_answer', '2026-12-22 19:25', ['data' => ['question' => 'Which lens?', 'answer' => ['35 mm']]]);
        $this->did($this->ana, $this->webinar, 'chat', '2026-12-22 19:05', ['quantity' => 3]);
        $this->visit($this->ana, $this->office, $this->officeRun, '2026-12-24 10:00', '2026-12-24 10:30');

        $this->did($this->ben, $this->webinar, 'registered', '2026-12-20 11:00');
        $this->visit($this->cara, $this->webinar, $this->webinarRun, '2026-12-22 19:10', '2026-12-22 19:35');
        $this->did($this->dan, $this->upcoming, 'registered', '2026-12-27 09:00');
    }

    private function manila(string $time): Carbon
    {
        return Carbon::parse($time, 'Asia/Manila');
    }

    private function startRun(MeetRoom $room, string $from, string $to): MeetSession
    {
        return MeetSession::create(['roomId' => $room->id, 'usersId' => $room->usersId, 'engine' => 'p2p', 'startedAt' => $this->manila($from), 'endedAt' => $this->manila($to)]);
    }

    private function contact(string $email, string $name, string $source, string $firstSeen, ?User $owner = null): CrmContact
    {
        return CrmContact::factory()->create([
            'user_id' => ($owner ?? $this->owner)->id, 'email' => $email, 'name' => $name, 'source' => $source,
            'first_seen_at' => $this->manila($firstSeen), 'last_seen_at' => $this->manila($firstSeen), 'created_at' => $this->manila($firstSeen),
        ]);
    }

    private function did(CrmContact $contact, MeetRoom $room, string $kind, string $at, array $attributes = [], ?MeetSession $session = null): CrmActivity
    {
        $session ??= ['registered' => null, 'booked' => null][$kind] ?? ($room->is($this->webinar) ? $this->webinarRun : ($room->is($this->office) ? $this->officeRun : null));

        return CrmActivity::factory()->create([
            'contact_id' => $contact->id, 'user_id' => $contact->user_id, 'room_id' => $room->id, 'session_id' => $session?->id,
            'kind' => $kind, 'at' => $this->manila($at),
        ] + $attributes);
    }

    private function visit(CrmContact $contact, MeetRoom $room, MeetSession $session, string $in, string $out): CrmActivity
    {
        $seconds = (int) $this->manila($in)->diffInSeconds($this->manila($out));
        $after = (int) $room->scheduledAt->diffInSeconds($this->manila($in), false);
        $visit = $this->did($contact, $room, 'joined', $in, ['ended_at' => $this->manila($out), 'seconds' => $seconds, 'data' => ['title' => $room->title, 'after_s' => $after]], $session);
        $this->did($contact, $room, 'left', $out, ['seconds' => $seconds, 'data' => ['visit_id' => $visit->id, 'seconds' => $seconds]], $session);

        return $visit;
    }

    /** @return array<string, mixed> */
    private function report(array $query = []): array
    {
        return $this->actingAs($this->owner)->get(route('contacts.analytics', $query))->assertOk()->viewData('report');
    }

    public function test_the_score_adds_up_its_documented_parts(): void
    {
        $ana = Engagement::forContact($this->ana);

        // stayed 46 of 50 min and 30 of 60: 35 × 71% = 25; 2 events: 10; 5 actions: 20; a click: 15; a code: 15
        $this->assertSame(['stayed' => 25, 'back' => 10, 'part' => 20, 'clicked' => 15, 'code' => 15, 'missed' => 0], $ana['points']);
        $this->assertSame(85, $ana['score']);
        $this->assertSame('hot', $ana['band']);
        $this->assertSame(2, $ana['events']);
        $this->assertSame(5, $ana['actions']);

        // half the webinar: 35 × 50% = 17.5, rounded up
        $this->assertSame(18, Engagement::forContact($this->cara)['score']);
        $this->assertSame('quiet', Engagement::forContact($this->cara)['band']);

        // registered for a webinar that ran and never came: −10, kept at 0
        $ben = Engagement::forContact($this->ben);
        $this->assertSame(1, $ben['missed']);
        $this->assertSame(-10, $ben['points']['missed']);
        $this->assertSame(0, $ben['score']);

        // registered for one that hasn't run: not missed
        $this->assertSame(0, Engagement::forContact($this->dan)['missed']);
    }

    public function test_the_score_is_kept_between_0_and_100(): void
    {
        foreach (['2026-12-24 10:00', '2026-12-24 10:00'] as $i => $at) {
            $this->did($this->ana, $this->office, 'question', $at, ['data' => ['text' => 'Q'.$i]]);
        }
        $third = $this->startRun($this->office, '2026-12-26 10:00', '2026-12-26 11:00');
        $this->visit($this->ana, $this->office, $third, '2026-12-26 10:00', '2026-12-26 11:00');

        $ana = Engagement::forContact($this->ana);

        $this->assertSame(15, $ana['points']['back']);
        $this->assertSame(20, $ana['points']['part']);
        $this->assertLessThanOrEqual(100, $ana['score']);
        $this->assertSame(Engagement::WEIGHTS['clicked'] + Engagement::WEIGHTS['code'] + 15 + 20 + $ana['points']['stayed'], $ana['score']);
    }

    public function test_the_page_shows_the_numbers_worked_out_from_what_people_did(): void
    {
        $report = $this->report(['range' => '30']);

        $this->assertSame(['contacts' => 4, 'new' => 3, 'came' => 2, 'showRate' => 50, 'showBase' => 2, 'stay' => 64, 'clicked' => 1, 'coded' => 1, 'repeat' => 1, 'active' => 4], $report['totals']);
        $this->assertSame([4, 2, 2, 1, 1], array_column($report['funnel'], 'count'));
        $this->assertSame([100, 50, 50, 25, 25], array_column($report['funnel'], 'percent'));
        $this->assertSame(['total' => 3, 'early' => 0, 'onTime' => 2, 'late' => 1], array_intersect_key($report['arrivals'], array_flip(['total', 'early', 'onTime', 'late'])));
        $this->assertSame([1, 1, 0], array_column($report['returning'], 'count'));
        $this->assertSame(['Camera basics', 'Office hours'], array_column($report['meetings'], 'title'));
        $this->assertSame(['came' => 2, 'registered' => 2, 'showRate' => 50, 'stay' => 71, 'clicks' => 1, 'codes' => 1, 'actions' => 5], array_intersect_key($report['meetings'][0], array_flip(['came', 'registered', 'showRate', 'stay', 'clicks', 'codes', 'actions'])));
        $this->assertSame([['people' => 1, 'name' => 'Vlog Camera Kit', 'clicks' => 1, 'codes' => 1]], $report['products']['rows']);
        $this->assertSame(['quiet' => 3, 'warm' => 0, 'engaged' => 0, 'hot' => 1], $report['scores']['bands']);
        $this->assertSame(['Ana Santos', 'Cara Reyes'], array_slice(array_column($report['top'], 'name'), 0, 2));
        // new contacts by day: Ana and Ben on Dec 20, Cara on Dec 22
        $days = collect($report['newContacts']['buckets'])->keyBy('title');
        $this->assertSame(['webinar' => 1, 'form' => 1], $days['Sun, Dec 20, 2026']['sources']);
        $this->assertSame(['join' => 1], $days['Tue, Dec 22, 2026']['sources']);
        $this->assertSame(['form', 'webinar', 'join'], $report['newContacts']['sources']);
        // the latest run: Office hours
        $this->assertSame('Office hours', $report['timeline']['room']['title']);

        $this->actingAs($this->owner)->get(route('contacts.analytics'))
            ->assertSee('From registering to buying')
            ->assertSee('How the score works')
            ->assertSee('Show as a table')
            ->assertSee('data-segment="hot" data-segment-count="1"', false)
            ->assertSee('Vlog Camera Kit');
    }

    public function test_a_product_kept_without_its_id_joins_the_same_product(): void
    {
        $this->did($this->cara, $this->webinar, 'clicked_product', '2026-12-22 19:20', ['data' => ['product' => 'Vlog Camera Kit']]);

        $this->assertSame([['people' => 2, 'name' => 'Vlog Camera Kit', 'clicks' => 2, 'codes' => 1]], $this->report()['products']['rows']);
    }

    public function test_filters_narrow_by_period_tag_meeting_and_source(): void
    {
        $vip = CrmTag::factory()->create(['user_id' => $this->owner->id, 'name' => 'VIP']);
        $this->ana->tags()->attach($vip->id, ['auto' => false, 'created_at' => now()]);

        $byTag = $this->report(['tag' => $vip->id]);
        $this->assertSame(1, $byTag['totals']['contacts']);
        $this->assertSame(1, $byTag['totals']['came']);
        $this->assertSame([['id' => $vip->id, 'name' => 'VIP', 'color' => $vip->color, 'people' => 1, 'tagged' => 1, 'percent' => 100]], $this->report()['productTags']);

        $byMeeting = $this->report(['meeting' => $this->webinar->id]);
        $this->assertSame(['Camera basics'], array_column($byMeeting['meetings'], 'title'));
        $this->assertSame('Camera basics', $byMeeting['timeline']['room']['title']);
        $this->assertSame(82, collect($byMeeting['top'])->firstWhere('name', 'Ana Santos')['score']); // 32 + 20 + 15 + 15, one event

        $this->assertSame(1, $this->report(['source' => 'join'])['totals']['contacts']);

        // the last 7 days start on Dec 22: the Dec 20 registrations and Dan's Nov 1 first visit fall out
        $week = $this->report(['range' => '7']);
        $this->assertSame(['contacts' => 4, 'new' => 1, 'came' => 2, 'active' => 3], array_intersect_key($week['totals'], array_flip(['contacts', 'new', 'came', 'active'])));
        $this->assertSame(4, $this->report(['range' => 'all'])['totals']['new']);
    }

    public function test_segments_open_the_contacts_list_with_the_same_people(): void
    {
        $segments = collect($this->report(['range' => '30'])['segments'])->keyBy('key');

        $this->assertSame(['hot' => 1, 'noshow' => 2, 'clicked' => 1, 'back' => 0, 'quiet' => 3, 'new' => 3], $segments->map->count->all());
        foreach ($segments as $segment) {
            $listed = $this->actingAs($this->owner)->get(route('contacts.index', $segment['list']))->assertOk()->viewData('contacts');
            $this->assertSame($segment['count'], $listed->total(), $segment['key']);
        }
        foreach ($this->report()['funnel'] as $step) {
            $this->assertSame($step['count'], $this->actingAs($this->owner)->get(route('contacts.index', $step['list']))->viewData('contacts')->total(), $step['key']);
        }
    }

    public function test_the_contacts_list_sorts_by_score_and_shows_it(): void
    {
        $this->actingAs($this->owner)->get(route('contacts.index', ['sort' => 'score']))
            ->assertOk()
            ->assertSeeInOrder(['Ana Santos', 'Cara Reyes'])
            ->assertSee('data-score="85"', false)
            ->assertSee('data-score="18"', false);

        $names = fn (array $query) => $this->actingAs($this->owner)->get(route('contacts.index', $query))->viewData('contacts')->getCollection()->pluck('name')->all();
        $this->assertSame(['Ana Santos'], $names(['score' => 'hot']));
        $this->assertSame(['Cara Reyes'], $names(['times' => 1]));
        $this->assertSame(['Ana Santos'], $names(['stage' => 'clicked']));
        $this->assertSame(['Ana Santos', 'Cara Reyes'], array_slice($names(['sort' => 'score']), 0, 2));
    }

    public function test_the_contact_page_shows_the_score_and_what_made_it(): void
    {
        $this->actingAs($this->owner)->get(route('contacts.show', $this->ana->id))
            ->assertOk()
            ->assertSee('data-contact-engagement', false)
            ->assertSee('data-score="85"', false)
            ->assertSee('Very engaged')
            ->assertSee('How the score works');
    }

    public function test_a_meetings_people_tab_draws_the_run_along_its_timeline(): void
    {
        $run = SessionTimeline::forRoom($this->webinar);
        $t = $run['timeline'];

        // 19:00 (the scheduled start) to 19:50: Ana's bar from 4% for 92% of it
        $this->assertSame(0.0, $t['startAt']);
        $this->assertSame(100.0, $t['endAt']);
        $ana = collect($t['rows'])->firstWhere('contact.id', $this->ana->id);
        $this->assertEqualsWithDelta(4.0, $ana['visits'][0]['at'], 0.01);
        $this->assertEqualsWithDelta(92.0, $ana['visits'][0]['width'], 0.01);
        $this->assertSame(['poll', 'poll', 'click', 'code'], array_column($ana['marks'], 'kind'));
        // one-minute slices: nobody at 19:00, both at 19:10
        $this->assertSame(0.0, $t['audience'][0]['average']);
        $this->assertSame(2.0, $t['audience'][10]['average']);
        $this->assertSame(2.0, $t['peak']);
        // Ana left 19:48, within 2 minutes of the end: she stayed to the end
        $this->assertSame(['early' => 0, 'onTime' => 1, 'late' => 1, 'stayedToEnd' => 1], array_intersect_key($t, array_flip(['early', 'onTime', 'late', 'stayedToEnd'])));

        $this->actingAs($this->owner)->get(route('meetings.show', $this->webinar->id))
            ->assertOk()
            ->assertSee('data-run-timeline', false)
            ->assertSee('data-run-person="'.$this->cara->id.'"', false)
            ->assertSee('data-mark="click"', false)
            ->assertSee('Clicked Vlog Camera Kit at 7:30 PM');
    }

    public function test_the_free_plan_sees_a_locked_preview(): void
    {
        $free = User::factory()->create();
        CrmContact::factory()->create(['user_id' => $free->id, 'name' => 'Fiona Free']);

        $this->actingAs($free)->get(route('contacts.analytics'))
            ->assertOk()
            ->assertViewHas('report', null)
            ->assertSee('data-analytics-locked', false)
            ->assertSee('Customer analytics is on the Starter plan')
            ->assertSee(route('billing.index').'#plans', false)
            ->assertDontSee('Fiona Free');
    }

    public function test_the_side_menu_lights_contacts_on_the_analytics_tab_without_an_entry_of_its_own(): void
    {
        $html = $this->actingAs($this->owner)->get(route('contacts.analytics'))->assertOk()->getContent();
        preg_match_all('#<nav[^>]*aria-label="(?:App|Account)"[^>]*>(.*?)</nav>#s', $html, $menus);

        // the side menu, the phone's bottom bar and the account menu
        $this->assertCount(3, $menus[1]);
        $this->assertMatchesRegularExpression('#href="'.preg_quote(route('contacts.index'), '#').'"[^>]*aria-current="page"#', $menus[1][0]);
        $this->assertStringNotContainsString(route('contacts.analytics'), implode('', $menus[1]));
    }

    public function test_an_owner_only_sees_their_own_contacts_tags_and_meetings(): void
    {
        $other = User::factory()->onPlan('starter')->create();
        $theirRoom = $this->meetRoom($other, ['title' => 'Their secret webinar', 'mode' => 'webinar']);
        $theirTag = CrmTag::factory()->create(['user_id' => $other->id, 'name' => 'Theirs']);
        $eve = $this->contact('eve@example.com', 'Eve Other', 'form', '2026-12-26 09:00', $other);
        $this->did($eve, $theirRoom, 'registered', '2026-12-26 09:00');

        $this->actingAs($this->owner)->get(route('contacts.analytics', ['tag' => $theirTag->id, 'meeting' => $theirRoom->id]))
            ->assertOk()
            ->assertViewHas('filters', fn (array $f) => $f['tag'] === null && $f['meeting'] === null)
            ->assertViewHas('report', fn (array $r) => $r['totals']['contacts'] === 4 && $r['totals']['active'] === 4)
            ->assertDontSee('Eve Other')
            ->assertDontSee('Their secret webinar');

        $this->actingAs($other)->get(route('contacts.analytics'))
            ->assertViewHas('report', fn (array $r) => $r['totals']['contacts'] === 1 && $r['totals']['came'] === 0)
            ->assertDontSee('Ana Santos');
    }

    public function test_empty_states(): void
    {
        $newcomer = User::factory()->onPlan('starter')->create();
        $this->actingAs($newcomer)->get(route('contacts.analytics'))
            ->assertOk()
            ->assertSee('data-analytics-empty', false)
            ->assertSee('No contacts yet');

        // a contact from long ago, nothing in the last 30 days
        $quiet = User::factory()->onPlan('starter')->create();
        $this->contact('old@example.com', 'Olga Old', 'import', '2026-09-01 09:00', $quiet);
        $this->actingAs($quiet)->get(route('contacts.analytics', ['range' => '30']))
            ->assertOk()
            ->assertViewHas('report', fn (array $r) => $r['totals']['contacts'] === 1 && $r['totals']['active'] === 0 && $r['timeline'] === null)
            ->assertSee('Nobody new in the last 30 days')
            ->assertSee('Nobody came in during the last 30 days');
    }
}
