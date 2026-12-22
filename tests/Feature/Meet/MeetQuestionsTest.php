<?php

namespace Tests\Feature\Meet;

use App\Http\Controllers\Meet\MeetQuestionController;
use App\Models\MeetQuestion;
use App\Models\User;
use App\Services\Meet\MeetRooms;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Q&A (/api/meet/v1/ask and /questions): people in the room send the hosts
 * questions while the host lets them; only hosts read them and put one on
 * the screen, mark it answered or dismiss it; one person can't flood them;
 * a room never touches another room's questions.
 */
class MeetQuestionsTest extends TestCase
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
    private function ask(array $joined, array $body): TestResponse
    {
        return $this->postJson(route('meet-api.ask'), $body, $this->peerHeaders($joined));
    }

    /**
     * @param  array<string, mixed>  $joined
     * @param  array<string, mixed>  $body
     */
    private function questions(array $joined, array $body): TestResponse
    {
        return $this->postJson(route('meet-api.questions'), $body, $this->peerHeaders($joined));
    }

    public function test_the_webinar_audience_asks_and_the_host_reads_it(): void
    {
        $room = $this->webinarRoom();
        $host = $this->joinAsHost($room);
        $viewer = $this->joinAsGuest($room, 'Lea');

        $this->ask($viewer, ['body' => '  Is there a <b>replay</b>?  '])->assertOk()
            ->assertJsonPath('message', 'Your question was sent to the hosts.')
            ->assertJsonCount(1, 'data.questions')
            ->assertJsonPath('data.questions.0.status', 'new');
        $this->ask($viewer, ['action' => 'mine'])->assertOk()->assertJsonCount(1, 'data.questions');

        $this->questions($host, ['action' => 'list'])->assertOk()
            ->assertJsonPath('data.waiting', 1)
            ->assertJsonPath('data.questions.0.name', 'Lea');
        $this->assertStringNotContainsString('<b>', MeetQuestion::sole()->body);
    }

    public function test_guests_cannot_ask_when_the_host_turned_questions_off(): void
    {
        $room = $this->meetRoom(User::factory()->create(), ['settings' => ['guestsAsk' => false]]);
        $host = $this->joinAsHost($room);
        $guest = $this->joinAsGuest($room, 'Ana');

        $this->ask($guest, ['body' => 'Hello?'])->assertForbidden()->assertJsonPath('message', 'The host turned questions off for now.');
        $this->ask($host, ['body' => 'A note for my co-host'])->assertOk();
        $this->assertSame(1, MeetQuestion::count());
    }

    public function test_a_question_must_have_words_and_fit(): void
    {
        $room = $this->meetRoom(User::factory()->create());
        $this->joinAsHost($room);
        $guest = $this->joinAsGuest($room, 'Ana');

        $this->ask($guest, ['body' => '   '])->assertStatus(422)->assertJsonPath('message', 'Type your question first.');
        $this->ask($guest, ['body' => str_repeat('a', MeetQuestionController::MAX_CHARS + 1)])->assertStatus(413);
        $this->assertSame(0, MeetQuestion::count());
    }

    public function test_one_person_cannot_flood_the_hosts(): void
    {
        $room = $this->meetRoom(User::factory()->create());
        $this->joinAsHost($room);
        $guest = $this->joinAsGuest($room, 'Ana');
        foreach (range(1, MeetQuestionController::MAX_EACH) as $n) {
            $this->ask($guest, ['body' => 'Question '.$n])->assertOk();
        }

        $this->ask($guest, ['body' => 'One more'])->assertStatus(429);
        $this->assertSame(MeetQuestionController::MAX_EACH, MeetQuestion::count());
    }

    public function test_only_hosts_see_and_handle_the_questions(): void
    {
        $room = $this->meetRoom(User::factory()->create());
        $this->joinAsHost($room);
        $guest = $this->joinAsGuest($room, 'Ana');
        $question = MeetQuestion::factory()->forRoom($room)->create();

        $this->questions($guest, ['action' => 'list'])->assertForbidden();
        $this->questions($guest, ['action' => 'show', 'id' => $question->id])->assertForbidden();
        $this->assertNull($question->fresh()->shownAt);
    }

    public function test_one_question_at_a_time_is_on_the_screen(): void
    {
        $room = $this->meetRoom(User::factory()->create());
        $host = $this->joinAsHost($room);
        [$first, $second] = MeetQuestion::factory()->forRoom($room)->count(2)->create();

        $this->questions($host, ['action' => 'show', 'id' => $first->id])->assertOk()->assertJsonPath('data.question.shown', true);
        $this->questions($host, ['action' => 'show', 'id' => $second->id])->assertOk();
        $this->assertNull($first->fresh()->shownAt);
        $this->assertNotNull($second->fresh()->shownAt);

        $this->questions($host, ['action' => 'hide'])->assertOk();
        $this->assertNull($second->fresh()->shownAt);
    }

    public function test_the_host_marks_answered_dismisses_and_reopens(): void
    {
        $room = $this->meetRoom(User::factory()->create());
        $host = $this->joinAsHost($room);
        $question = MeetQuestion::factory()->forRoom($room)->create();

        $this->questions($host, ['action' => 'answered', 'id' => $question->id])->assertOk()
            ->assertJsonPath('data.question.status', 'answered')->assertJsonPath('data.waiting', 0);
        $this->questions($host, ['action' => 'reopen', 'id' => $question->id])->assertOk()->assertJsonPath('data.question.status', 'new');
        $this->questions($host, ['action' => 'show', 'id' => $question->id])->assertOk();
        $this->questions($host, ['action' => 'dismiss', 'id' => $question->id])->assertOk()
            ->assertJsonPath('data.question.status', 'dismissed')->assertJsonPath('data.question.shown', false);
    }

    public function test_another_rooms_question_stays_out_of_reach(): void
    {
        $room = $this->meetRoom(User::factory()->create());
        $host = $this->joinAsHost($room);
        $elsewhere = MeetQuestion::factory()->create();

        $this->questions($host, ['action' => 'show', 'id' => $elsewhere->id])->assertNotFound();
        $this->questions($host, ['action' => 'list'])->assertOk()->assertJsonCount(0, 'data.questions');
        $this->assertNull($elsewhere->fresh()->shownAt);
    }

    public function test_nobody_asks_without_joining(): void
    {
        $this->postJson(route('meet-api.ask'), ['body' => 'Hi?'])->assertUnauthorized();
        $this->postJson(route('meet-api.questions'), ['action' => 'list'])->assertUnauthorized();
    }
}
