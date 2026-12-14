<?php

namespace Tests\Feature\Recordings;

use App\Jobs\SummarizeRecording;
use App\Models\MeetRecording;
use App\Models\User;
use App\Services\Usage\UsageMeter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Summarize on the recording page: an AI summary (overview, key points,
 * decisions, action items with their owners) written by a queued job, the
 * transcript first when there is none (the plan's minutes permitting);
 * Starter and up only, and only with an AI key. The AI is faked.
 */
class RecordingSummaryTest extends TestCase
{
    use MakesRecordings;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeMediaDisk();
    }

    /** OpenAI: a transcript for audio, the summary for the notes prompt. */
    private function fakeAi(): void
    {
        Http::fake(function (Request $request) {
            if (str_contains($request->url(), '/audio/transcriptions')) {
                return Http::response(['text' => 'Ana will send the launch deck by Friday. We agreed to ship on Monday.', 'usage' => ['seconds' => 118]]);
            }

            return Http::response(['choices' => [['message' => ['content' => json_encode([
                'title' => 'Launch check-in',
                'summary' => 'The team agreed on the launch date and who sends the deck.',
                'takeaways' => ['The deck is nearly done', 'Monday works for everyone'],
                'decisions' => ['Ship on Monday'],
                'actions' => [
                    ['task' => 'Send the launch deck', 'owner' => 'Ana', 'due' => 'Friday'],
                    ['task' => 'Book the venue', 'owner' => 'null', 'due' => null],
                ],
                'description' => 'A short launch check-in.',
                'chapters' => [['start' => '00:00', 'title' => 'Hello']],
                'quotes' => [],
                'tags' => ['launch'],
            ])]]]]);
        });
    }

    private function summarize(User $user, MeetRecording $rec)
    {
        return $this->actingAs($user)->postJson(route('recordings.action', ['id' => $rec->id]), ['action' => 'summarize']);
    }

    public function test_summarize_writes_the_overview_key_points_decisions_and_action_items(): void
    {
        $this->withOpenAi();
        $this->fakeAi();
        $user = User::factory()->onPlan('starter')->create();
        $rec = $this->giveTranscript($this->makeRecording($user));

        $this->summarize($user, $rec)->assertOk()->assertJsonPath('success', true);

        $rec->refresh();
        $this->assertSame('done', $rec->summaryStatus, (string) $rec->summaryError);
        $notes = $rec->json('notes');
        $this->assertSame('The team agreed on the launch date and who sends the deck.', $notes['summary']);
        $this->assertSame(['The deck is nearly done', 'Monday works for everyone'], $notes['takeaways']);
        $this->assertSame(['Ship on Monday'], $notes['decisions']);
        $this->assertSame([
            ['task' => 'Send the launch deck', 'owner' => 'Ana', 'due' => 'Friday'],
            ['task' => 'Book the venue', 'owner' => null, 'due' => null],
        ], $notes['actions']);
        // the transcript was there already: only the summary was asked for, and no highlights
        Http::assertSentCount(1);
        $this->assertSame('none', $rec->aiStatus);

        $this->actingAs($user)->getJson(route('recordings.data', ['id' => $rec->id]))
            ->assertJsonPath('data.recording.summaryStatus', 'done')
            ->assertJsonPath('data.notes.decisions.0', 'Ship on Monday');
    }

    public function test_a_recording_without_a_transcript_is_transcribed_first_in_the_same_job(): void
    {
        $this->withOpenAi();
        $this->fakeAi();
        $user = User::factory()->onPlan('starter')->create();
        $rec = $this->makeRecording($user);

        $res = $this->summarize($user, $rec)->assertOk();
        $this->assertStringContainsString('transcribed first', $res->json('message'));

        $rec->refresh();
        $this->assertSame('done', $rec->transcriptStatus);
        $this->assertSame('openai', $rec->transcriptSource);
        $this->assertSame('done', $rec->summaryStatus, (string) $rec->summaryError);
        $this->assertSame(['Ship on Monday'], $rec->json('notes')['decisions']);
        $this->assertSame(2, app(UsageMeter::class)->transcriptionMinutesUsed($user));
        Http::assertSentCount(2); // the transcript, then the summary
    }

    public function test_free_plan_gets_an_upgrade_prompt(): void
    {
        $this->withOpenAi();
        $this->fakeAi();
        $user = User::factory()->create(); // Free
        $rec = $this->giveTranscript($this->makeRecording($user));

        $res = $this->summarize($user, $rec)->assertStatus(402)->assertJsonPath('data.upgradeUrl', route('billing.index').'#plans');

        $this->assertStringContainsString('Starter plan', $res->json('message'));
        Http::assertNothingSent();
        $this->assertSame('none', $rec->fresh()->summaryStatus);
    }

    public function test_with_no_ai_keys_it_says_summaries_need_setup(): void
    {
        $this->withoutAiKeys();
        Http::fake();
        $user = User::factory()->onPlan('starter')->create();
        $rec = $this->giveTranscript($this->makeRecording($user));

        $res = $this->summarize($user, $rec)->assertStatus(422);

        $this->assertStringContainsString('need setup', $res->json('message'));
        Http::assertNothingSent();
        $this->assertSame('none', $rec->fresh()->summaryStatus);
    }

    public function test_the_transcript_it_needs_respects_the_plans_minutes(): void
    {
        $this->withOpenAi();
        $this->fakeAi();
        $user = User::factory()->onPlan('starter')->create();
        $cap = (int) $user->currentPlan()['transcriptionMinutes'];
        $this->makeRecording($user, ['transcribedSeconds' => $cap * 60, 'transcribedAt' => now(), 'transcriptStatus' => 'done']);
        $rec = $this->makeRecording($user);

        $res = $this->summarize($user, $rec)->assertStatus(402);

        $this->assertStringContainsString('AI transcription minutes', $res->json('message'));
        Http::assertNothingSent();
        $this->assertSame(['none', 'none'], [$rec->fresh()->transcriptStatus, $rec->fresh()->summaryStatus]);
    }

    public function test_a_recording_not_uploaded_yet_says_where_it_is(): void
    {
        $this->withOpenAi();
        Http::fake();
        $user = User::factory()->onPlan('starter')->create();
        $rec = $this->makeRecording($user, ['status' => 'local', 'mediaId' => null, 'error' => 'The connection dropped while uploading.']);

        $res = $this->summarize($user, $rec)->assertStatus(422);
        $this->assertStringContainsString('not uploaded yet', $res->json('message'));
        $this->actingAs($user)->postJson(route('recordings.action', ['id' => $rec->id]), ['action' => 'transcribe'])->assertStatus(422);

        $this->actingAs($user)->getJson(route('recordings.data', ['id' => $rec->id]))
            ->assertJsonPath('data.recording.state', 'local')
            ->assertJsonPath('data.recording.error', 'The connection dropped while uploading.');
        Http::assertNothingSent();
    }

    public function test_a_failed_transcript_fails_the_summary_waiting_for_it(): void
    {
        $this->withOpenAi();
        Http::fake(['api.openai.com/v1/audio/transcriptions' => Http::response(['error' => ['message' => 'Rate limit reached.']], 429)]);
        $user = User::factory()->onPlan('starter')->create();
        $rec = $this->makeRecording($user);

        $this->summarize($user, $rec)->assertOk();

        $rec->refresh();
        $this->assertSame('failed', $rec->transcriptStatus);
        $this->assertSame('failed', $rec->summaryStatus);
        $this->assertStringStartsWith('The transcript could not be made', (string) $rec->summaryError);
        $this->assertStringContainsString('429', (string) $rec->summaryError);
    }

    public function test_the_job_rechecks_the_plan_when_it_runs(): void
    {
        $this->withOpenAi();
        $this->fakeAi();
        $user = User::factory()->create(); // Free
        $rec = $this->giveTranscript($this->makeRecording($user, ['summaryStatus' => 'queued']));

        SummarizeRecording::dispatchSync($rec->id);

        Http::assertNothingSent();
        $this->assertSame('failed', $rec->fresh()->summaryStatus);
        $this->assertStringContainsString('Starter plan', (string) $rec->fresh()->summaryError);
    }

    public function test_the_sweeper_writes_a_queued_summary_no_worker_took(): void
    {
        $this->withOpenAi();
        $this->fakeAi();
        $user = User::factory()->onPlan('starter')->create();
        $rec = $this->giveTranscript($this->makeRecording($user, ['summaryStatus' => 'queued']));
        MeetRecording::whereKey($rec->id)->update(['updated_at' => now()->subMinutes(2)]);

        $this->artisan('recordings:run')->assertSuccessful();

        $this->assertSame('done', $rec->fresh()->summaryStatus);
        $this->assertSame('Launch check-in', $rec->fresh()->json('notes')['title']);
    }

    public function test_the_sweeper_never_picks_up_a_recording_nobody_asked_about(): void
    {
        $this->withOpenAi();
        $this->fakeAi();
        $user = User::factory()->onPlan('starter')->create();
        $rec = $this->makeRecording($user);
        MeetRecording::whereKey($rec->id)->update(['updated_at' => now()->subHour()]);

        $this->artisan('recordings:run')->assertSuccessful();

        Http::assertNothingSent();
        $this->assertSame(['none', 'none', 'none'], [$rec->fresh()->transcriptStatus, $rec->fresh()->aiStatus, $rec->fresh()->summaryStatus]);
    }
}
