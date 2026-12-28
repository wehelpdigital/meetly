<?php

namespace Tests\Feature\Meet;

use App\Models\User;
use App\Services\Meet\MeetRooms;
use App\Support\LiveList;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The lists of the Meetings and Webinars pages: one search (every word, in the name, the agenda or the code), upcoming
 * ones 8 a page and recent ones 10 a page, and only the lists sent back when the page's script asks for them
 * (App\Support\LiveList).
 */
class MeetingListsTest extends TestCase
{
    use MakesMeetings;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        MeetRooms::flush();
    }

    public function test_the_search_finds_meetings_with_every_word_in_their_name_or_their_code(): void
    {
        $user = User::factory()->create();
        $this->meetRoom($user, ['title' => 'Weekly sales review']);
        $this->meetRoom($user, ['title' => 'Sales kickoff']);
        $design = $this->meetRoom($user, ['title' => 'Design review']);

        $this->actingAs($user)->get(route('meetings.index', ['q' => 'review SALES']))
            ->assertOk()
            ->assertSee('Weekly sales review')
            ->assertDontSee('Sales kickoff')
            ->assertDontSee('Design review');

        $this->get(route('meetings.index', ['q' => $design->code]))
            ->assertOk()
            ->assertSee('Design review')
            ->assertDontSee('Weekly sales review');
    }

    public function test_a_search_that_finds_nothing_says_so_and_offers_to_clear_it(): void
    {
        $user = User::factory()->create();
        $this->meetRoom($user, ['title' => 'Monday stand-up']);

        $this->actingAs($user)->get(route('meetings.index', ['q' => 'piano']))
            ->assertOk()
            ->assertSee('No meetings match “piano”')
            ->assertSee('Clear the search')
            ->assertDontSee('Monday stand-up')
            ->assertDontSee('Nothing scheduled');
    }

    public function test_the_search_box_shows_once_there_is_a_meeting_to_search(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)->get(route('meetings.index'))->assertOk()->assertDontSee('data-live-search', false);

        $this->meetRoom($user, ['title' => 'Monday stand-up']);
        $this->get(route('meetings.index'))->assertOk()->assertSee('data-live-search', false)->assertSee('Search meetings by name or code');
    }

    public function test_recent_meetings_come_ten_a_page_last_used_first_with_links_that_keep_the_search(): void
    {
        $user = User::factory()->create();
        foreach (range(1, 12) as $n) {
            $this->meetRoom($user, ['title' => 'Client call '.$n, 'lastActiveAt' => now()->subHours($n)]);
        }

        $first = $this->actingAs($user)->get(route('meetings.index', ['q' => 'client']))->assertOk();
        $this->assertSame(['Client call 1', 'Client call 2'], array_slice(array_column($first->viewData('recent')->items(), 'title'), 0, 2));
        $this->assertCount(10, $first->viewData('recent')->items());
        $first->assertSee('1–10 of 12 recent meetings')
            ->assertSee(e(route('meetings.index', ['q' => 'client', 'recent' => 2])), false);

        $second = $this->get(route('meetings.index', ['q' => 'client', 'recent' => 2]))->assertOk();
        $this->assertSame(['Client call 11', 'Client call 12'], array_column($second->viewData('recent')->items(), 'title'));
        $second->assertSee('11–12 of 12 recent meetings');
    }

    public function test_upcoming_meetings_come_eight_a_page_soonest_first(): void
    {
        $user = User::factory()->create();
        foreach ([5, 1, 9, 3, 7, 2, 8, 4, 6] as $days) {
            $this->meetRoom($user, ['title' => 'In '.$days.' days', 'scheduledAt' => now()->addDays($days), 'durationMinutes' => 30]);
        }

        $page = $this->actingAs($user)->get(route('meetings.index'))->assertOk();
        $this->assertSame(['In 1 days', 'In 2 days', 'In 3 days'], array_slice(array_column($page->viewData('upcoming')->items(), 'title'), 0, 3));
        $this->assertCount(8, $page->viewData('upcoming')->items());

        $last = $this->get(route('meetings.index', ['upcoming' => 2]))->assertOk();
        $this->assertSame(['In 9 days'], array_column($last->viewData('upcoming')->items(), 'title'));
    }

    public function test_a_page_past_the_end_shows_the_last_one(): void
    {
        $user = User::factory()->create();
        foreach (range(1, 11) as $n) {
            $this->meetRoom($user, ['title' => 'Call '.$n, 'lastActiveAt' => now()->subHours($n)]);
        }

        $response = $this->actingAs($user)->get(route('meetings.index', ['recent' => 40]))->assertOk();

        $this->assertSame(2, $response->viewData('recent')->currentPage());
        $this->assertSame(['Call 11'], array_column($response->viewData('recent')->items(), 'title'));
    }

    public function test_the_page_s_script_gets_only_the_lists(): void
    {
        $user = User::factory()->create();
        $this->meetRoom($user, ['title' => 'Monday stand-up']);
        $this->meetRoom($user, ['title' => 'Board meeting']);

        $response = $this->actingAs($user)->get(route('meetings.index', ['q' => 'monday']), [LiveList::HEADER => 'rooms'])
            ->assertOk()
            ->assertHeader(LiveList::HEADER, 'rooms')
            ->assertHeader('Vary', LiveList::HEADER)
            ->assertSee('Monday stand-up')
            ->assertDontSee('Board meeting');
        $this->assertStringNotContainsString('<html', $response->getContent());
        $this->assertStringNotContainsString('data-live-search', $response->getContent());

        // asked for another list (or none), the whole page comes
        $this->get(route('meetings.index'), [LiveList::HEADER => 'contacts'])->assertOk()->assertSee('<html', false)->assertHeaderMissing(LiveList::HEADER);
    }

    public function test_webinars_are_searched_and_listed_on_their_own_page(): void
    {
        $user = User::factory()->create();
        $this->meetRoom($user, ['title' => 'Launch webinar', 'mode' => 'webinar']);
        $this->meetRoom($user, ['title' => 'Launch meeting']);

        $this->actingAs($user)->get(route('webinars.index', ['q' => 'launch']), [LiveList::HEADER => 'rooms'])
            ->assertOk()
            ->assertSee('Launch webinar')
            ->assertDontSee('Launch meeting');

        // a search that finds nothing doesn't bring back the "how it works" of a first webinar
        $this->get(route('webinars.index', ['q' => 'piano']))
            ->assertOk()
            ->assertSee('No webinars match “piano”')
            ->assertDontSee('Launch webinar');
    }

    public function test_someone_elses_meetings_are_never_found(): void
    {
        $user = User::factory()->create();
        $this->meetRoom(User::factory()->create(), ['title' => 'Secret board meeting']);
        $this->meetRoom($user, ['title' => 'Board games night']);

        $this->actingAs($user)->get(route('meetings.index', ['q' => 'board']))
            ->assertOk()
            ->assertSee('Board games night')
            ->assertDontSee('Secret board meeting');
    }
}
