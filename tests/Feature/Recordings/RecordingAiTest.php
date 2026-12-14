<?php

namespace Tests\Feature\Recordings;

use App\Jobs\FindClips;
use App\Models\MeetClip;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * AI highlight clips and notes: Starter and up only (Free gets an upgrade
 * prompt), and only when an AI key is set up. The AI is faked.
 */
class RecordingAiTest extends TestCase
{
    use MakesRecordings;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeMediaDisk();
    }

    /** OpenAI: clip ideas for the clips prompt, notes for the notes prompt, a transcript for audio. */
    private function fakeAi(): void
    {
        Http::fake(function (Request $request) {
            if (str_contains($request->url(), '/audio/transcriptions')) {
                return Http::response(['text' => 'Point one about the launch plan. Point two about what we learned in the first week of sales.', 'usage' => ['seconds' => 120]]);
            }
            $system = (string) data_get($request->data(), 'messages.0.content');
            if (str_contains($system, 'social video producer')) {
                return Http::response(['choices' => [['message' => ['content' => json_encode([
                    ['start' => '00:10', 'end' => '00:40', 'title' => 'What we learned', 'hook' => 'The *one* thing that worked', 'caption' => 'Our launch lesson. What would you do?', 'hashtags' => '#launch #startup', 'score' => 9, 'why' => 'A clear lesson.'],
                    ['start' => '01:00', 'end' => '01:35', 'title' => 'Plan for next week', 'hook' => 'Next week *changes* everything', 'caption' => 'The plan.', 'hashtags' => '#plan', 'score' => 7, 'why' => 'A plan.'],
                ])]]]]);
            }

            return Http::response(['choices' => [['message' => ['content' => json_encode([
                'title' => 'Launch retro: what worked',
                'summary' => 'The team looks back at the launch.',
                'description' => 'We look back at the launch.',
                'chapters' => [['start' => '00:00', 'title' => 'Hello'], ['start' => '01:00', 'title' => 'Next week']],
                'takeaways' => ['Ship small', 'Talk to users'],
                'quotes' => [['start' => '00:10', 'text' => 'Point number 2 about the launch plan', 'speaker' => 'Ana']],
                'tags' => ['launch', 'retro'],
            ])]]]]);
        });
    }

    public function test_free_plan_gets_an_upgrade_prompt_for_ai_clips_and_notes(): void
    {
        $this->withOpenAi();
        $this->fakeAi();
        $user = User::factory()->create(); // Free
        $rec = $this->giveTranscript($this->makeRecording($user));

        $this->actingAs($user)->getJson(route('recordings.data', ['id' => $rec->id]))->assertJsonPath('data.ai.aiClips', false);

        foreach (['findClips', 'notes'] as $action) {
            $res = $this->actingAs($user)->postJson(route('recordings.action', ['id' => $rec->id]), ['action' => $action])
                ->assertStatus(402)
                ->assertJsonPath('data.upgradeUrl', route('billing.index').'#plans');
            $this->assertStringContainsString('Starter plan', $res->json('message'));
        }

        Http::assertNothingSent();
        $this->assertSame('none', $rec->fresh()->aiStatus);
        $this->assertSame(0, MeetClip::where('recordingId', $rec->id)->count());
    }

    public function test_starter_plan_finds_clips_and_writes_notes(): void
    {
        $this->withOpenAi();
        $this->fakeAi();
        $user = User::factory()->onPlan('starter')->create();
        $rec = $this->giveTranscript($this->makeRecording($user));
        $kept = $this->makeClip($rec, ['startSec' => 65, 'endSec' => 95, 'title' => 'Mine']);

        $this->actingAs($user)->postJson(route('recordings.action', ['id' => $rec->id]), ['action' => 'findClips'])->assertOk();

        $rec->refresh();
        $this->assertSame('done', $rec->aiStatus, (string) $rec->aiError);
        $clips = MeetClip::active()->where('recordingId', $rec->id)->where('source', 'ai')->orderByDesc('score')->get();
        $this->assertCount(1, $clips); // the second idea overlaps the clip made by hand, which stays
        $this->assertSame('What we learned', $clips[0]->title);
        $this->assertSame(9, $clips[0]->score);
        $this->assertSame('active', $kept->fresh()->delete_status);
        $this->assertSame('Launch retro: what worked', $rec->json('notes')['title']);

        // notes on their own, written while you wait
        $this->actingAs($user)->postJson(route('recordings.action', ['id' => $rec->id]), ['action' => 'notes'])
            ->assertOk()
            ->assertJsonPath('data.notes.summary', 'The team looks back at the launch.');
    }

    public function test_a_new_transcript_does_not_start_the_ai_by_itself(): void
    {
        $this->withOpenAi();
        $this->fakeAi();
        $user = User::factory()->onPlan('starter')->create();
        // a room saved before auto highlights were retired still says autoClips: true
        $rec = $this->makeRecording($user, [], null, $this->makeRoom($user, ['autoClips' => true]));

        $this->actingAs($user)->postJson(route('recordings.action', ['id' => $rec->id]), ['action' => 'transcribe'])->assertOk();

        $rec->refresh();
        $this->assertSame('done', $rec->transcriptStatus);
        $this->assertSame('none', $rec->aiStatus);
        $this->assertSame('none', $rec->summaryStatus);
        $this->assertNull($rec->json('notes'));
        Http::assertSentCount(1); // the transcript only
    }

    public function test_ai_needs_the_transcript_first(): void
    {
        $this->withOpenAi();
        $this->fakeAi();
        $user = User::factory()->onPlan('starter')->create();
        $rec = $this->makeRecording($user);

        $this->actingAs($user)->postJson(route('recordings.action', ['id' => $rec->id]), ['action' => 'findClips'])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Make the transcript first.');
    }

    public function test_with_no_ai_keys_it_says_ai_needs_setup(): void
    {
        $this->withoutAiKeys();
        Http::fake();
        $user = User::factory()->onPlan('starter')->create();
        $rec = $this->giveTranscript($this->makeRecording($user));

        $this->actingAs($user)->getJson(route('recordings.data', ['id' => $rec->id]))
            ->assertJsonPath('data.ai.aiClips', true)
            ->assertJsonPath('data.ai.text', false);

        $res = $this->actingAs($user)->postJson(route('recordings.action', ['id' => $rec->id]), ['action' => 'findClips'])->assertStatus(422);
        $this->assertStringContainsString('need setup', $res->json('message'));
        Http::assertNothingSent();
    }

    public function test_the_job_rechecks_the_plan_when_it_runs(): void
    {
        $this->withOpenAi();
        $this->fakeAi();
        $user = User::factory()->create(); // Free
        $rec = $this->giveTranscript($this->makeRecording($user, ['aiStatus' => 'queued']));

        FindClips::dispatchSync($rec->id);

        Http::assertNothingSent();
        $rec->refresh();
        $this->assertSame('failed', $rec->aiStatus);
        $this->assertStringContainsString('Starter plan', (string) $rec->aiError);
    }
}
