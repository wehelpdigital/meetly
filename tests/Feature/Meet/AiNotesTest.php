<?php

namespace Tests\Feature\Meet;

use App\Models\AiClipRun;
use App\Models\AiCreditLot;
use App\Models\MeetCaption;
use App\Models\MeetNote;
use App\Models\MeetRoom;
use App\Models\User;
use App\Services\Ai\AiCredits;
use App\Services\Meet\MeetNotes;
use App\Services\Meet\MeetRooms;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * AI notes (meet-notes.js, /notes; the meeting's page, AI notes): a host of a
 * paid owner turns them on, every page sends what its own person said while
 * they are on, and the owner's AI makes the notes from it: AI credits once for
 * the talk (1 for every 10 minutes), nothing again for talk already paid for,
 * nothing when the AI fails, and the AI on the owner's computer asked by the
 * page. Afterwards the meeting's page makes, downloads and deletes them.
 */
class AiNotesTest extends TestCase
{
    use MakesMeetings;
    use RefreshDatabase;

    private const CLAUDE = 'https://api.anthropic.com/v1/messages';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        MeetRooms::flush();
        $this->freezeSecond();
        config(['meetly.ai.anthropic_key' => 'sk-ant-ours', 'meetly.ai.gemini_key' => 'gm-ours']);
        Cache::put('meetly.mother.site', ['ai' => ['enabled' => true, 'claudeModel' => 'claude-opus-5-6', 'claudeBudgetUsd' => null, 'renewDay' => 15, 'geminiModel' => 'gemini-flash-latest']], 600);
    }

    /**
     * @param  array<string, mixed>  $who  a join answer
     * @param  array<string, mixed>  $body
     */
    private function notes(array $who, string $action, array $body = []): TestResponse
    {
        return $this->postJson(route('meet-api.notes'), ['action' => $action] + $body, $this->peerHeaders($who));
    }

    /**
     * $who said each of $texts, $gap seconds apart, the first $minutesAgo minutes ago.
     *
     * @param  array<string, mixed>  $who
     * @param  list<string>  $texts
     */
    private function say(array $who, array $texts, int $minutesAgo = 0, int $gap = 10): TestResponse
    {
        $start = now()->getTimestampMs() - $minutesAgo * 60000;
        $lines = array_map(fn (string $text, int $i) => ['text' => $text, 'start' => $start + $i * $gap * 1000, 'end' => $start + $i * $gap * 1000 + 4000], $texts, array_keys($texts));

        return $this->notes($who, 'say', ['lines' => $lines, 'lang' => 'en-PH']);
    }

    /** @return array<string, mixed> */
    private function claudeSays(array $notes): array
    {
        return ['model' => 'claude-opus-5-6', 'stop_reason' => 'end_turn', 'content' => [['type' => 'text', 'text' => json_encode($notes)]], 'usage' => ['input_tokens' => 1000, 'output_tokens' => 200]];
    }

    /** @return array<string, mixed> */
    private function madeNotes(string $title = 'Launch plan'): array
    {
        return [
            'title' => $title,
            'summary' => 'The team agreed on the launch date.',
            'topics' => [['title' => 'Launch', 'points' => ['Monday launch', '']]],
            'decisions' => ['Launch on Monday'],
            'actions' => [['task' => 'Send the invites', 'who' => 'Ana', 'when' => 'Friday']],
            'questions' => [],
        ];
    }

    /**
     * A paid owner's meeting with the host and a guest in it and AI notes on.
     *
     * @return array{0: MeetRoom, 1: array<string, mixed>, 2: array<string, mixed>, 3: User}
     */
    private function meetingWithNotesOn(?User $owner = null): array
    {
        $owner ??= User::factory()->onPlan('starter')->create();
        $room = $this->meetRoom($owner);
        $host = $this->joinAsHost($room);
        $ana = $this->joinAsGuest($room, 'Ana');
        $this->notes($host, 'on', ['lang' => 'fil-PH'])->assertOk()->assertJsonPath('data.notes.on', true)->assertJsonPath('data.notes.lang', 'fil-PH');
        // on for an hour already, so the talk of the tests below counts
        $room->forceFill(['notesAt' => now()->subHour()])->save();

        return [$room, $host, $ana, $owner];
    }

    public function test_what_people_say_is_kept_only_while_a_host_has_the_notes_on(): void
    {
        $room = $this->meetRoom(User::factory()->onPlan('starter')->create());
        $host = $this->joinAsHost($room);
        $ana = $this->joinAsGuest($room, 'Ana');

        $this->say($ana, ['Before the notes'])->assertOk()->assertJsonPath('data.kept', 0);
        $this->notes($ana, 'on')->assertForbidden();

        $this->notes($host, 'on')->assertOk();
        $this->assertTrue($this->poll($ana)->json('data.room.notes.on'), 'Everyone’s page is told the notes are on.');
        $this->assertContains('AI notes are on: what people say is written down for the meeting’s notes', array_column($this->poll($host)->json('data.chat'), 'body'));

        $this->say($ana, ['We launch on Monday', '  ', 'Ana sends the invites'])->assertOk()->assertJsonPath('data.kept', 2);
        $this->say($ana, ['Said long before the notes were on'], 30)->assertJsonPath('data.kept', 0);
        $this->assertSame(['Ana', 'Ana'], MeetCaption::pluck('name')->all());

        $this->notes($host, 'off')->assertOk()->assertJsonPath('data.notes.on', false);
        $this->say($ana, ['After the notes'])->assertJsonPath('data.kept', 0);
        $this->assertSame(2, MeetCaption::count());
    }

    public function test_a_free_owners_meeting_has_no_ai_notes(): void
    {
        $room = $this->meetRoom(User::factory()->create());
        $host = $this->joinAsHost($room);

        $this->notes($host, 'on')->assertForbidden()->assertJsonPath('message', 'AI notes come with a paid plan.');
        $this->get(route('room', $room->code))->assertViewHas('config', fn (array $c) => $c['aiNotes']['allowed'] === false);
    }

    public function test_hosts_see_what_was_said_as_it_comes_and_guests_do_not(): void
    {
        [, $host, $ana] = $this->meetingWithNotesOn();
        $this->say($ana, ['We launch on Monday', 'Ana sends the invites'])->assertOk();

        $lines = $this->notes($host, 'lines')->assertOk()->assertJsonPath('data.count', 2)->json('data.lines');
        $this->assertSame(['We launch on Monday', 'Ana sends the invites'], array_column($lines, 'text'));
        $this->notes($host, 'lines', ['after' => $lines[0]['id']])->assertJsonPath('data.lines.0.text', 'Ana sends the invites');
        $this->notes($ana, 'lines')->assertForbidden();
    }

    public function test_the_notes_take_ai_credits_once_for_the_talk_and_nothing_to_make_again(): void
    {
        [, $host, $ana, $owner] = $this->meetingWithNotesOn();
        // 25 minutes of talk: 3 credits
        $this->say($ana, array_map(fn (int $m) => 'Point number '.$m, range(1, 25)), 25, 60)->assertOk()->assertJsonPath('data.kept', 25);
        Http::fake([self::CLAUDE => Http::response($this->claudeSays($this->madeNotes()))]);

        $this->notes($host, 'make')->assertOk()
            ->assertJsonPath('data.credits', 3)
            ->assertJsonPath('data.notes.title', 'Launch plan')
            ->assertJsonPath('data.notes.topics', [['title' => 'Launch', 'points' => ['Monday launch']]])
            ->assertJsonPath('data.notes.actions.0', ['task' => 'Send the invites', 'who' => 'Ana', 'when' => 'Friday']);
        Http::assertSent(fn (Request $r) => str_contains(json_encode($r['messages']), 'Ana: Point number 25') && str_contains($r['system'], 'Keep to what was really said'));
        $this->assertSame(3, app(AiCredits::class)->summary($owner)['used']);

        // made again for the same talk: free
        $this->notes($host, 'make')->assertOk()->assertJsonPath('data.credits', 0);
        $this->assertSame(3, app(AiCredits::class)->summary($owner)['used']);
        $this->notes($host, 'get')->assertOk()->assertJsonPath('data.notes.title', 'Launch plan');
        $this->notes($ana, 'make')->assertForbidden();
    }

    public function test_the_notes_cost_nothing_when_the_ai_does_not_answer(): void
    {
        [, $host, $ana, $owner] = $this->meetingWithNotesOn();
        $lot = AiCreditLot::factory()->for($owner)->create(['credits' => 100]);
        $this->say($ana, ['We launch on Monday'])->assertOk();
        Http::fake([self::CLAUDE => Http::response(['error' => ['message' => 'Overloaded']], 529), 'https://generativelanguage.googleapis.com/*' => Http::response([], 500)]);

        $this->notes($host, 'make')->assertStatus(503);

        $this->assertSame(0, app(AiCredits::class)->summary($owner)['used']);
        $this->assertSame(0, $lot->fresh()->used);
        $this->assertSame(0, (int) MeetNote::sole()->creditsUsed);
        $this->assertSame('none', MeetNote::sole()->status);
    }

    public function test_without_enough_credits_it_says_how_to_go_on(): void
    {
        $owner = User::factory()->onPlan('starter')->create();
        // the month's 120 credits are used up
        AiClipRun::factory()->for($owner)->create(['minutes' => 120, 'answered' => 1, 'mode' => 'credits', 'bought' => 0]);
        [, $host, $ana] = $this->meetingWithNotesOn($owner);
        $this->say($ana, ['We launch on Monday'])->assertOk();

        $this->notes($host, 'make')->assertStatus(429)->assertJsonPath('message', fn ($m) => str_contains($m, 'Buy more AI credits'));
        Http::assertNothingSent();
    }

    public function test_on_the_owners_computer_the_page_asks_its_ai_and_sends_the_answer_back(): void
    {
        $owner = User::factory()->onPlan('starter')->create();
        $owner->forceFill(['ai_mode' => 'local'])->save();
        [, $host, $ana] = $this->meetingWithNotesOn($owner);
        $this->say($ana, ['We launch on Monday'])->assertOk();

        $ask = $this->notes($host, 'make')->assertOk()->json('data.ask');
        $this->assertStringContainsString('Ana: We launch on Monday', $ask['text']);
        $this->assertSame(MeetNotes::SCHEMA['required'], $ask['schema']['required']);

        $this->notes($host, 'make', ['answer' => $this->madeNotes('Made on my computer')])->assertOk()
            ->assertJsonPath('data.notes.title', 'Made on my computer')->assertJsonPath('data.credits', 0);
        $this->assertSame(0, AiClipRun::count());
        Http::assertNothingSent();
    }

    public function test_a_long_meeting_is_made_in_parts_then_put_together(): void
    {
        [$room, $host, $ana] = $this->meetingWithNotesOn();
        $session = $room->fresh()->sessionId;
        $start = now()->getTimestampMs() - 3600000;
        foreach (range(0, 39) as $i) {
            MeetCaption::create(['roomId' => $room->id, 'sessionId' => $session, 'name' => 'Ana', 'text' => str_repeat('word ', 190).$i, 'startMs' => $start + $i * 90000, 'endMs' => $start + $i * 90000 + 60000]);
        }
        Http::fake([self::CLAUDE => Http::sequence()
            ->push($this->claudeSays($this->madeNotes('Part one')))
            ->push($this->claudeSays($this->madeNotes('Part two')))
            ->push($this->claudeSays($this->madeNotes('Part three')))
            ->push($this->claudeSays($this->madeNotes('The whole meeting')))]);

        $this->notes($host, 'make')->assertOk()->assertJsonPath('data.next', ['step' => 'part', 'part' => 1])->assertJsonPath('data.credits', 6);
        $this->notes($host, 'make', ['step' => 'part', 'part' => 1])->assertOk()->assertJsonPath('data.next', ['step' => 'part', 'part' => 2]);
        $this->notes($host, 'make', ['step' => 'part', 'part' => 2])->assertOk()->assertJsonPath('data.next', ['step' => 'final']);
        $this->notes($host, 'make', ['step' => 'final'])->assertOk()->assertJsonPath('data.notes.title', 'The whole meeting');

        Http::assertSentCount(4);
        Http::assertSent(fn (Request $r) => str_contains($r['system'], 'Join them into the notes of the whole meeting') && str_contains(json_encode($r['messages']), 'Part two'));
        $this->assertSame(6, (int) MeetNote::sole()->creditsUsed);
    }

    public function test_the_meetings_page_makes_downloads_and_deletes_the_notes_of_a_run(): void
    {
        [$room, $host, $ana, $owner] = $this->meetingWithNotesOn();
        $this->say($ana, ['We launch on Monday', 'Ana sends the invites'], 2)->assertOk();
        $session = (int) $room->fresh()->sessionId;
        Http::fake([self::CLAUDE => Http::response($this->claudeSays($this->madeNotes()))]);

        $this->actingAs($owner)->get(route('meetings.show', $room->id))->assertOk()
            ->assertViewHas('notes', fn (array $runs) => count($runs) === 1 && $runs[0]['id'] === $session && $runs[0]['lines'] === 2 && $runs[0]['credits'] === 1 && $runs[0]['notes'] === null)
            ->assertSee('AI notes');

        $this->actingAs($owner)->postJson(route('meetings.notes.make', [$room->id, $session]), ['step' => 'start'])->assertOk()
            ->assertJsonPath('data.notes.decisions', ['Launch on Monday']);

        $text = $this->actingAs($owner)->get(route('meetings.notes.download', [$room->id, $session]))->assertOk()->streamedContent();
        $this->assertStringContainsString('Launch plan', $text);
        $this->assertStringContainsString('  - Send the invites (Ana, Friday)', $text);
        $this->assertStringContainsString('Ana: We launch on Monday', $text);

        $stranger = User::factory()->onPlan('starter')->create();
        $this->actingAs($stranger)->get(route('meetings.notes.download', [$room->id, $session]))->assertNotFound();
        $this->actingAs($stranger)->delete(route('meetings.notes.destroy', [$room->id, $session]))->assertNotFound();

        $this->actingAs($owner)->delete(route('meetings.notes.destroy', [$room->id, $session]))->assertRedirect(route('meetings.show', $room->id).'#notes');
        $this->assertSame([0, 0], [MeetCaption::count(), MeetNote::count()]);
    }
}
