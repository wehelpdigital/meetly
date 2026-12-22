<?php

namespace Tests\Feature\Meet;

use App\Models\MeetPoll;
use App\Models\MeetPollVote;
use App\Models\MeetQuestion;
use App\Models\User;
use App\Services\Meet\MeetRooms;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The meeting page's "Polls & Q&A" tab (/meetings/{room}): the owner
 * prepares drafts before the meeting, sees the results of the polls that
 * ran, and downloads them and the questions as CSV; nobody else can.
 */
class MeetingPollsPageTest extends TestCase
{
    use MakesMeetings;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        MeetRooms::flush();
    }

    public function test_the_owner_prepares_a_quiz_before_the_meeting(): void
    {
        $owner = User::factory()->create();
        $room = $this->meetRoom($owner);

        $this->actingAs($owner)->post(route('meetings.polls.store', $room->id), [
            'question' => 'Which planet is red?',
            'options' => "Venus\n\nMars\nJupiter",
            'quiz' => 1,
            'correct' => [2],
            'seconds' => 60,
        ])->assertRedirect(route('meetings.show', $room->id).'#polls')->assertSessionHasNoErrors();

        $poll = MeetPoll::sole();
        $this->assertSame(['Venus', 'Mars', 'Jupiter'], $poll->options);
        $this->assertSame([1], $poll->correct, 'The blank line does not count as an answer.');
        $this->assertSame('draft', $poll->status);
        $this->actingAs($owner)->get(route('meetings.show', $room->id))->assertOk()->assertSee('Polls &amp; Q&amp;A', false)->assertSee('Which planet is red?');
    }

    public function test_the_owner_lets_the_hosts_answer_a_poll_too(): void
    {
        $owner = User::factory()->create();
        $room = $this->meetRoom($owner);

        $this->actingAs($owner)->post(route('meetings.polls.store', $room->id), ['question' => 'Lunch?', 'options' => "Pizza\nSushi", 'hosts' => 1])
            ->assertSessionHasNoErrors();
        $poll = MeetPoll::sole();
        $this->assertTrue($poll->hostsAnswer);
        $this->actingAs($owner)->get(route('meetings.show', $room->id))->assertOk()->assertSee('hosts answer too');

        $this->actingAs($owner)->put(route('meetings.polls.update', [$room->id, $poll->id]), ['question' => 'Lunch?', 'options' => "Pizza\nSushi"])
            ->assertSessionHasNoErrors();
        $this->assertFalse($poll->fresh()->hostsAnswer, 'Unticked, only the guests answer.');
    }

    public function test_a_bad_poll_goes_back_to_the_polls_tab_with_the_reason(): void
    {
        $owner = User::factory()->create();
        $room = $this->meetRoom($owner);

        $this->actingAs($owner)->post(route('meetings.polls.store', $room->id), ['question' => 'Only one?', 'options' => 'Yes'])
            ->assertSessionHasErrorsIn('polls', ['question' => 'Give at least two answers to choose from.']);
        $this->actingAs($owner)->post(route('meetings.polls.store', $room->id), ['question' => '', 'options' => "A\nB"])
            ->assertSessionHasErrorsIn('polls', ['question']);
        $this->assertSame(0, MeetPoll::count());
    }

    public function test_the_owner_edits_a_draft_but_not_a_poll_that_ran(): void
    {
        $owner = User::factory()->create();
        $room = $this->meetRoom($owner);
        $draft = MeetPoll::factory()->forRoom($room)->create();
        $ran = MeetPoll::factory()->forRoom($room)->create(['status' => 'closed', 'openedAt' => now()->subHour()]);

        $this->actingAs($owner)->put(route('meetings.polls.update', [$room->id, $draft->id]), ['question' => 'Coffee or tea?', 'options' => "Coffee\nTea", 'multi' => 1])
            ->assertSessionHasNoErrors();
        $this->assertSame('Coffee or tea?', $draft->fresh()->question);
        $this->assertTrue($draft->fresh()->multi);

        $this->actingAs($owner)->put(route('meetings.polls.update', [$room->id, $ran->id]), ['question' => 'Changed?', 'options' => "A\nB"])->assertNotFound();
        $this->actingAs($owner)->delete(route('meetings.polls.destroy', [$room->id, $draft->id]))->assertSessionHas('success');
        $this->assertSame('deleted', $draft->fresh()->delete_status);
    }

    public function test_only_the_owner_touches_the_polls(): void
    {
        $owner = User::factory()->create();
        $room = $this->meetRoom($owner);
        $poll = MeetPoll::factory()->forRoom($room)->create();
        $stranger = User::factory()->create();

        $this->actingAs($stranger)->post(route('meetings.polls.store', $room->id), ['question' => 'Mine?', 'options' => "A\nB"])->assertNotFound();
        $this->actingAs($stranger)->put(route('meetings.polls.update', [$room->id, $poll->id]), ['question' => 'Mine?', 'options' => "A\nB"])->assertNotFound();
        $this->actingAs($stranger)->delete(route('meetings.polls.destroy', [$room->id, $poll->id]))->assertNotFound();
        $this->actingAs($stranger)->get(route('meetings.export.polls', $room->id))->assertNotFound();
        $this->actingAs($stranger)->get(route('meetings.export.questions', $room->id))->assertNotFound();
        $this->assertSame('active', $poll->fresh()->delete_status);
        $this->assertSame(1, MeetPoll::count());
    }

    public function test_the_owner_cannot_reach_a_poll_of_another_meeting(): void
    {
        $owner = User::factory()->create();
        $room = $this->meetRoom($owner);
        $other = MeetPoll::factory()->create();

        $this->actingAs($owner)->put(route('meetings.polls.update', [$room->id, $other->id]), ['question' => 'Mine?', 'options' => "A\nB"])->assertNotFound();
        $this->actingAs($owner)->delete(route('meetings.polls.destroy', [$room->id, $other->id]))->assertNotFound();
        $this->assertSame('active', $other->fresh()->delete_status);
    }

    public function test_the_csv_has_the_results_and_no_formulas(): void
    {
        $owner = User::factory()->create();
        $room = $this->meetRoom($owner);
        $quiz = MeetPoll::factory()->forRoom($room)->quiz(1)->create(['status' => 'closed', 'openedAt' => now()->subHour(), 'question' => 'Pick B', 'options' => ['A', 'B']]);
        MeetPollVote::factory()->create(['pollId' => $quiz->id, 'roomId' => $room->id, 'name' => '=HYPERLINK("x")', 'choices' => [1], 'correct' => true]);
        MeetPoll::factory()->forRoom($room)->create(['question' => 'Still a draft']);

        $csv = $this->actingAs($owner)->get(route('meetings.export.polls', $room->id))->assertOk()
            ->assertDownload()->streamedContent();
        $this->assertStringContainsString('"Pick B",Quiz,B,1,100%,Yes', $csv);
        $this->assertStringContainsString("'=HYPERLINK", $csv);
        $this->assertStringContainsString('Right', $csv);
        $this->assertStringNotContainsString('Still a draft', $csv);
    }

    public function test_the_questions_csv_lists_what_people_asked(): void
    {
        $owner = User::factory()->create();
        $room = $this->meetRoom($owner);
        MeetQuestion::factory()->forRoom($room)->create(['name' => 'Lea', 'body' => 'Will there be a replay?', 'status' => 'answered']);
        MeetQuestion::factory()->create(['body' => 'Another meeting']);

        $csv = $this->actingAs($owner)->get(route('meetings.export.questions', $room->id))->assertOk()->assertDownload()->streamedContent();
        $this->assertStringContainsString('Lea,"Will there be a replay?",Answered', $csv);
        $this->assertStringNotContainsString('Another meeting', $csv);
    }
}
