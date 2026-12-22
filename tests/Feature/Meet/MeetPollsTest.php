<?php

namespace Tests\Feature\Meet;

use App\Models\MeetPoll;
use App\Models\MeetPollVote;
use App\Models\User;
use App\Services\Meet\MeetRooms;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Polls and quizzes in the room (/api/meet/v1/polls and /vote): hosts save,
 * launch, close and reveal them; guests can't; everyone in the room answers
 * once (the hosts only when the poll lets them); answers are checked against
 * the poll; a time limit stops answers;
 * a quiz marks each answer and counts a leaderboard; one room never sees or
 * answers another room's polls.
 */
class MeetPollsTest extends TestCase
{
    use MakesMeetings;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        MeetRooms::flush();
    }

    /**
     * @param  array<string, mixed>  $joined
     * @param  array<string, mixed>  $body
     */
    private function polls(array $joined, array $body): TestResponse
    {
        return $this->postJson(route('meet-api.polls'), $body, $this->peerHeaders($joined));
    }

    /**
     * @param  array<string, mixed>  $joined
     * @param  list<int>  $choices
     */
    private function vote(array $joined, int $pollId, array $choices): TestResponse
    {
        return $this->postJson(route('meet-api.vote'), ['pollId' => $pollId, 'choices' => $choices], $this->peerHeaders($joined));
    }

    public function test_a_host_saves_a_draft_and_launches_it(): void
    {
        $room = $this->meetRoom(User::factory()->create());
        $host = $this->joinAsHost($room);

        $id = $this->polls($host, ['action' => 'save', 'poll' => ['question' => 'Lunch?', 'options' => ['Pizza', '', 'Sushi', 'Salad'], 'seconds' => 30]])
            ->assertOk()->assertJsonPath('data.poll.status', 'draft')
            ->assertJsonPath('data.poll.options', ['Pizza', 'Sushi', 'Salad'])
            ->json('data.poll.id');

        $this->polls($host, ['action' => 'launch', 'id' => $id])->assertOk()
            ->assertJsonPath('data.poll.status', 'open')
            ->assertJsonPath('data.openId', $id);
        $poll = MeetPoll::find($id);
        $this->assertNotNull($poll->openedAt);
        $this->assertSame(30, $poll->seconds);
    }

    public function test_guests_cannot_run_polls(): void
    {
        $room = $this->meetRoom(User::factory()->create());
        $this->joinAsHost($room);
        $guest = $this->joinAsGuest($room, 'Ben');

        $this->polls($guest, ['action' => 'save', 'poll' => ['question' => 'Lunch?', 'options' => ['A', 'B']]])->assertForbidden();
        $this->assertSame(0, MeetPoll::count());
    }

    public function test_a_poll_needs_a_question_two_answers_and_a_right_answer_for_a_quiz(): void
    {
        $room = $this->meetRoom(User::factory()->create());
        $host = $this->joinAsHost($room);

        $this->polls($host, ['action' => 'save', 'poll' => ['question' => '', 'options' => ['A', 'B']]])->assertStatus(422)->assertJsonPath('message', 'Write the question first.');
        $this->polls($host, ['action' => 'save', 'poll' => ['question' => 'Q?', 'options' => ['A', '  ']]])->assertStatus(422)->assertJsonPath('message', 'Give at least two answers to choose from.');
        $this->polls($host, ['action' => 'save', 'poll' => ['question' => 'Q?', 'options' => ['1', '2', '3', '4', '5', '6', '7']]])->assertStatus(422);
        $this->polls($host, ['action' => 'save', 'poll' => ['question' => 'Q?', 'options' => ['A', 'B'], 'quiz' => true]])->assertStatus(422)->assertJsonPath('message', 'Pick the right answer for the quiz.');
        $this->polls($host, ['action' => 'save', 'poll' => ['question' => 'Q?', 'options' => ['A', 'B'], 'quiz' => true, 'correct' => [0, 1]]])->assertStatus(422);
        $this->polls($host, ['action' => 'save', 'poll' => ['question' => 'Q?', 'options' => ['A', 'B'], 'seconds' => 7]])->assertStatus(422)->assertJsonPath('message', 'Pick one of the time limits.');
        $this->assertSame(0, MeetPoll::count());
    }

    public function test_everyone_answers_once_and_the_host_sees_the_results(): void
    {
        $room = $this->meetRoom(User::factory()->onPlan('starter')->create());
        $host = $this->joinAsHost($room);
        [$ana, $ben] = $this->fillWithGuests($room, 2);
        $poll = MeetPoll::factory()->forRoom($room)->open()->create();

        $this->vote($ana, $poll->id, [1])->assertOk()->assertJsonPath('data.choices', [1]);
        $this->vote($ana, $poll->id, [0])->assertStatus(409)->assertJsonPath('message', 'You already answered this one.');
        $this->vote($ben, $poll->id, [1])->assertOk();

        $this->polls($host, ['action' => 'results', 'id' => $poll->id])->assertOk()
            ->assertJsonPath('data.poll.counts', [0, 2, 0])
            ->assertJsonPath('data.poll.voters', 2)
            ->assertJsonCount(2, 'data.poll.answers');
    }

    public function test_the_hosts_answer_only_a_poll_that_lets_them(): void
    {
        $room = $this->meetRoom(User::factory()->onPlan('starter')->create());
        $host = $this->joinAsHost($room);
        $cora = $this->joinAsGuest($room, 'Cora');
        $this->hostAction($host, ['action' => 'cohost', 'peerId' => $cora['peerId']])->assertOk();
        $ana = $this->joinAsGuest($room, 'Ana');
        $poll = MeetPoll::factory()->forRoom($room)->open()->create();

        $this->vote($host, $poll->id, [0])->assertForbidden()->assertJsonPath('message', 'The hosts don’t answer this one: only the guests do.');
        $this->vote($cora, $poll->id, [0])->assertForbidden();
        $this->vote($ana, $poll->id, [0])->assertOk();
        $this->assertSame(['Ana'], MeetPollVote::where('pollId', $poll->id)->pluck('name')->all());
    }

    public function test_a_poll_the_hosts_answer_too_takes_one_answer_from_each_and_counts_them(): void
    {
        $room = $this->meetRoom(User::factory()->onPlan('starter')->create());
        $host = $this->joinAsHost($room);
        $cora = $this->joinAsGuest($room, 'Cora');
        $this->hostAction($host, ['action' => 'cohost', 'peerId' => $cora['peerId']])->assertOk();
        $ana = $this->joinAsGuest($room, 'Ana');
        $id = $this->polls($host, ['action' => 'save', 'poll' => ['question' => 'Red planet?', 'options' => ['Venus', 'Mars'], 'quiz' => true, 'correct' => [1], 'hosts' => true]])
            ->assertOk()->assertJsonPath('data.poll.hostsAnswer', true)->json('data.poll.id');
        $this->polls($host, ['action' => 'launch', 'id' => $id])->assertOk()->assertJsonPath('data.poll.hostsAnswer', true);

        $this->vote($host, $id, [1])->assertOk()->assertJsonPath('data.choices', [1]);
        $this->vote($host, $id, [0])->assertStatus(409)->assertJsonPath('message', 'You already answered this one.');
        $this->vote($cora, $id, [1])->assertOk();
        $this->vote($ana, $id, [0])->assertOk();

        $this->polls($host, ['action' => 'results', 'id' => $id])->assertOk()
            ->assertJsonPath('data.poll.counts', [1, 2])
            ->assertJsonPath('data.poll.voters', 3)
            ->assertJsonPath('data.poll.answers.0', ['name' => 'Host', 'choices' => [1], 'correct' => true]);
        $board = $this->polls($host, ['action' => 'board'])->assertOk()->json('data.rows');
        $this->assertSame(['Host' => 1, 'Cora' => 1, 'Ana' => 0], array_column($board, 'right', 'name'));
    }

    public function test_a_poll_keeps_the_hosts_out_unless_asked(): void
    {
        $room = $this->meetRoom(User::factory()->create());
        $host = $this->joinAsHost($room);

        $this->polls($host, ['action' => 'save', 'poll' => ['question' => 'Lunch?', 'options' => ['A', 'B']]])->assertOk()->assertJsonPath('data.poll.hostsAnswer', false);
        $first = MeetPoll::sole();
        $first->forceFill(['hostsAnswer' => true, 'status' => 'closed', 'openedAt' => now()->subMinute()])->save();
        $again = $this->polls($host, ['action' => 'launch', 'id' => $first->id])->assertOk()->json('data.poll');
        $this->assertTrue($again['hostsAnswer'], 'Asked again, it still lets the hosts answer.');
    }

    public function test_an_answer_must_fit_the_poll(): void
    {
        $room = $this->meetRoom(User::factory()->create());
        $this->joinAsHost($room);
        $guest = $this->joinAsGuest($room, 'Ana');
        $poll = MeetPoll::factory()->forRoom($room)->open()->create();

        $this->vote($guest, $poll->id, [5])->assertStatus(422);
        $this->vote($guest, $poll->id, [])->assertStatus(422);
        $this->vote($guest, $poll->id, [0, 1])->assertStatus(422)->assertJsonPath('message', 'Pick just one answer.');
        $this->assertSame(0, MeetPollVote::count());

        $poll->forceFill(['multi' => true])->save();
        $this->vote($guest, $poll->id, [2, 0, 2])->assertOk()->assertJsonPath('data.choices', [0, 2]);
    }

    public function test_a_closed_poll_or_a_draft_takes_no_answers(): void
    {
        $room = $this->meetRoom(User::factory()->create());
        $host = $this->joinAsHost($room);
        $guest = $this->joinAsGuest($room, 'Ana');
        $draft = MeetPoll::factory()->forRoom($room)->create();
        $open = MeetPoll::factory()->forRoom($room)->open()->create();

        $this->vote($guest, $draft->id, [0])->assertNotFound();
        $this->polls($host, ['action' => 'close', 'id' => $open->id])->assertOk()->assertJsonPath('data.poll.status', 'closed');
        $this->vote($guest, $open->id, [0])->assertStatus(409)->assertJsonPath('message', 'This poll has closed.');
    }

    public function test_the_time_limit_stops_answers(): void
    {
        $room = $this->meetRoom(User::factory()->create());
        $this->joinAsHost($room);
        $guest = $this->joinAsGuest($room, 'Ana');
        $poll = MeetPoll::factory()->forRoom($room)->create(['status' => 'open', 'openedAt' => now()->subSeconds(40), 'seconds' => 30]);

        $this->vote($guest, $poll->id, [0])->assertStatus(409);
        $this->assertSame('closed', $poll->fresh()->status);
    }

    public function test_launching_a_poll_closes_the_open_one_and_a_poll_that_ran_runs_again_as_a_copy(): void
    {
        $room = $this->meetRoom(User::factory()->create());
        $host = $this->joinAsHost($room);
        $first = MeetPoll::factory()->forRoom($room)->open()->create();
        MeetPollVote::factory()->create(['pollId' => $first->id, 'roomId' => $room->id]);
        $second = MeetPoll::factory()->forRoom($room)->create();

        $this->polls($host, ['action' => 'launch', 'id' => $second->id])->assertOk();
        $this->assertSame('closed', $first->fresh()->status);

        $again = $this->polls($host, ['action' => 'launch', 'id' => $first->id])->assertOk()->json('data.poll');
        $this->assertNotSame($first->id, $again['id']);
        $this->assertSame(0, $again['voters']);
        $this->assertSame('closed', $first->fresh()->status);
        $this->assertSame(1, $first->votes()->count(), 'The first run keeps its answers.');
    }

    public function test_a_quiz_marks_answers_reveals_the_right_one_and_counts_a_leaderboard(): void
    {
        $room = $this->meetRoom(User::factory()->onPlan('starter')->create());
        $host = $this->joinAsHost($room);
        [$ana, $ben] = $this->fillWithGuests($room, 2);
        $q1 = $this->polls($host, ['action' => 'launch', 'id' => MeetPoll::factory()->forRoom($room)->quiz(2)->create()->id])->json('data.poll.id');
        $this->vote($ana, $q1, [2])->assertOk();
        $this->vote($ben, $q1, [0])->assertOk();
        $q2 = $this->polls($host, ['action' => 'launch', 'id' => MeetPoll::factory()->forRoom($room)->quiz(1)->create()->id])->json('data.poll.id');
        $this->vote($ana, $q2, [1])->assertOk();
        $this->vote($ben, $q2, [1])->assertOk();

        $this->assertSame([true, false], MeetPollVote::where('pollId', $q1)->orderBy('id')->pluck('correct')->all());
        $this->polls($host, ['action' => 'reveal', 'id' => $q2])->assertOk()
            ->assertJsonPath('data.poll.revealed', true)
            ->assertJsonPath('data.poll.status', 'closed')
            ->assertJsonPath('data.poll.correct', [1]);
        $this->polls($host, ['action' => 'board'])->assertOk()
            ->assertJsonPath('data.quizzes', 2)
            ->assertJsonPath('data.rows.0', ['name' => 'Guest 1', 'right' => 2])
            ->assertJsonPath('data.rows.1', ['name' => 'Guest 2', 'right' => 1]);
    }

    public function test_only_a_quiz_has_a_right_answer_to_show(): void
    {
        $room = $this->meetRoom(User::factory()->create());
        $host = $this->joinAsHost($room);
        $poll = MeetPoll::factory()->forRoom($room)->open()->create();

        $this->polls($host, ['action' => 'reveal', 'id' => $poll->id])->assertStatus(422);
        $this->assertNull($poll->fresh()->revealedAt);
    }

    public function test_a_poll_that_ran_keeps_its_answers_and_cannot_be_edited(): void
    {
        $room = $this->meetRoom(User::factory()->create());
        $host = $this->joinAsHost($room);
        $poll = MeetPoll::factory()->forRoom($room)->create(['status' => 'closed', 'openedAt' => now()->subMinute()]);

        $this->polls($host, ['action' => 'save', 'poll' => ['id' => $poll->id, 'question' => 'Changed?', 'options' => ['A', 'B']]])->assertStatus(422);
        $this->assertNotSame('Changed?', $poll->fresh()->question);
    }

    public function test_another_rooms_poll_stays_out_of_reach(): void
    {
        $room = $this->meetRoom(User::factory()->create());
        $host = $this->joinAsHost($room);
        $guest = $this->joinAsGuest($room, 'Ana');
        $elsewhere = MeetPoll::factory()->open()->create();

        $this->vote($guest, $elsewhere->id, [0])->assertNotFound();
        $this->polls($host, ['action' => 'close', 'id' => $elsewhere->id])->assertNotFound();
        $this->polls($host, ['action' => 'delete', 'id' => $elsewhere->id])->assertNotFound();
        $this->assertSame('open', $elsewhere->fresh()->status);
        $this->assertNotContains($elsewhere->id, array_column($this->polls($host, ['action' => 'list'])->json('data.polls'), 'id'));
    }

    public function test_the_webinar_audience_answers_too(): void
    {
        $room = $this->webinarRoom();
        $this->joinAsHost($room);
        $viewer = $this->joinAsGuest($room, 'Viewer');
        $poll = MeetPoll::factory()->forRoom($room)->open()->create();

        $this->vote($viewer, $poll->id, [0])->assertOk();
    }

    public function test_nobody_answers_without_joining(): void
    {
        $poll = MeetPoll::factory()->open()->create();

        $this->postJson(route('meet-api.vote'), ['pollId' => $poll->id, 'choices' => [0]])->assertUnauthorized();
        $this->postJson(route('meet-api.vote'), ['pollId' => $poll->id, 'choices' => [0]], ['X-Meet-Peer' => 'nobody', 'X-Meet-Secret' => 'wrong'])->assertUnauthorized();
    }
}
