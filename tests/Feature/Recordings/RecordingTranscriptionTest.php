<?php

namespace Tests\Feature\Recordings;

use App\Jobs\TranscribeRecording;
use App\Models\MeetRecording;
use App\Models\User;
use App\Services\Usage\UsageMeter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Transcripts: OpenAI (faked) while the plan's AI minutes cover the
 * recording, the live captions when they don't (or when no AI key is set
 * up), and a clear message when there is neither.
 */
class RecordingTranscriptionTest extends TestCase
{
    use MakesRecordings;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeMediaDisk();
    }

    private function fakeOpenAiTranscript(float $seconds = 118): void
    {
        Http::fake([
            'api.openai.com/v1/audio/transcriptions' => Http::response([
                'text' => 'Good morning everyone. Today we look at the launch plan and what we learned from the first week.',
                'usage' => ['type' => 'duration', 'seconds' => $seconds],
            ]),
        ]);
    }

    public function test_the_transcribe_button_queues_an_openai_transcript_that_meters_the_plan(): void
    {
        $this->withOpenAi();
        $this->fakeOpenAiTranscript(118);
        $user = User::factory()->create();
        $rec = $this->makeRecording($user, [], null, $this->makeRoom($user, ['autoClips' => false]));

        $this->actingAs($user)->postJson(route('recordings.action', ['id' => $rec->id]), ['action' => 'transcribe'])
            ->assertOk()
            ->assertJsonPath('success', true);

        $rec->refresh();
        $this->assertSame('done', $rec->transcriptStatus);
        $this->assertSame('openai', $rec->transcriptSource);
        $this->assertSame(118, $rec->transcribedSeconds);
        $this->assertNotNull($rec->transcribedAt);
        $this->assertNotEmpty($rec->transcriptLines());
        $this->assertSame(2, app(UsageMeter::class)->transcriptionMinutesUsed($user));
        Http::assertSent(fn (Request $request) => $request->url() === 'https://api.openai.com/v1/audio/transcriptions'
            && $request->hasHeader('Authorization', 'Bearer test-openai-key'));
    }

    public function test_the_job_transcribes_a_queued_recording(): void
    {
        $this->withOpenAi();
        $this->fakeOpenAiTranscript(95.4);
        $user = User::factory()->create();
        $rec = $this->makeRecording($user, ['transcriptStatus' => 'queued']);

        TranscribeRecording::dispatchSync($rec->id);

        $rec->refresh();
        $this->assertSame('done', $rec->transcriptStatus);
        $this->assertSame(96, $rec->transcribedSeconds); // rounded up to the second
        $this->assertTrue($rec->transcribedAt->isToday());
    }

    public function test_the_job_leaves_a_recording_that_is_not_queued_alone(): void
    {
        $this->withOpenAi();
        $this->fakeOpenAiTranscript();
        $rec = $this->makeRecording(User::factory()->create(), ['transcriptStatus' => 'done']);

        TranscribeRecording::dispatchSync($rec->id);

        Http::assertNothingSent();
        $this->assertSame(0, $rec->fresh()->transcribedSeconds);
    }

    public function test_ai_transcription_is_refused_when_the_plans_minutes_are_used_up(): void
    {
        $this->withOpenAi();
        $this->fakeOpenAiTranscript();
        $user = User::factory()->create(); // Free: 30 AI minutes a month
        $this->makeRecording($user, ['transcribedSeconds' => 30 * 60, 'transcribedAt' => now(), 'transcriptStatus' => 'done']);
        $rec = $this->makeRecording($user);

        $this->actingAs($user)->getJson(route('recordings.data', ['id' => $rec->id]))
            ->assertJsonPath('data.ai.transcription.enough', false)
            ->assertJsonPath('data.ai.transcription.left', 0);

        $res = $this->actingAs($user)->postJson(route('recordings.action', ['id' => $rec->id]), ['action' => 'transcribe'])
            ->assertStatus(402)
            ->assertJsonPath('success', false)
            ->assertJsonPath('data.upgradeUrl', route('billing.index').'#plans');
        $this->assertStringContainsString('2 AI transcription minutes', $res->json('message'));
        $this->assertStringContainsString('Upgrade', $res->json('message'));

        Http::assertNothingSent();
        $this->assertSame('none', $rec->fresh()->transcriptStatus);
    }

    public function test_a_captions_transcript_is_still_allowed_when_the_minutes_are_used_up(): void
    {
        $this->withOpenAi();
        $this->fakeOpenAiTranscript();
        $user = User::factory()->create();
        $this->makeRecording($user, ['transcribedSeconds' => 30 * 60, 'transcribedAt' => now(), 'transcriptStatus' => 'done']);
        $rec = $this->makeRecording($user);
        $this->giveCaptions($rec);

        $this->actingAs($user)->postJson(route('recordings.action', ['id' => $rec->id]), ['action' => 'transcribe'])->assertOk();

        $rec->refresh();
        Http::assertNothingSent();
        $this->assertSame('done', $rec->transcriptStatus);
        $this->assertSame('captions', $rec->transcriptSource);
        $this->assertSame(0, $rec->transcribedSeconds);
        $this->assertSame('Good morning everyone.', $rec->transcriptLines()[0]['text']);
        $this->assertSame('Ana', $rec->transcriptLines()[0]['speaker']);
    }

    public function test_the_job_rechecks_the_minutes_when_it_runs(): void
    {
        $this->withOpenAi();
        $this->fakeOpenAiTranscript();
        $user = User::factory()->create();
        $rec = $this->makeRecording($user, ['transcriptStatus' => 'queued']);
        // the minutes ran out after it was queued
        $this->makeRecording($user, ['transcribedSeconds' => 30 * 60, 'transcribedAt' => now(), 'transcriptStatus' => 'done']);

        TranscribeRecording::dispatchSync($rec->id);

        Http::assertNothingSent();
        $rec->refresh();
        $this->assertSame('failed', $rec->transcriptStatus);
        $this->assertStringContainsString('Upgrade', (string) $rec->transcriptError);
    }

    public function test_with_no_ai_keys_the_transcript_comes_from_the_live_captions(): void
    {
        $this->withoutAiKeys();
        Http::fake();
        $user = User::factory()->onPlan('pro')->create();
        $rec = $this->makeRecording($user);
        $this->giveCaptions($rec);

        $this->actingAs($user)->getJson(route('recordings.data', ['id' => $rec->id]))
            ->assertJsonPath('data.ai.configured', false)
            ->assertJsonPath('data.ai.transcribe', 'captions')
            ->assertJsonPath('data.ai.text', false)
            ->assertJsonPath('data.ai.hasCaptions', true);

        $this->actingAs($user)->postJson(route('recordings.action', ['id' => $rec->id]), ['action' => 'transcribe'])
            ->assertOk()
            ->assertJsonPath('message', 'AI transcripts are not set up yet, so the transcript is made from the captions saved during the meeting.');

        Http::assertNothingSent();
        $this->assertSame('captions', $rec->fresh()->transcriptSource);
        $this->assertSame(0, $rec->fresh()->transcribedSeconds);
    }

    public function test_with_no_ai_keys_and_no_captions_it_says_transcripts_need_setup(): void
    {
        $this->withoutAiKeys();
        Http::fake();
        $user = User::factory()->onPlan('pro')->create();
        $rec = $this->makeRecording($user);

        $res = $this->actingAs($user)->postJson(route('recordings.action', ['id' => $rec->id]), ['action' => 'transcribe'])
            ->assertStatus(422);
        $this->assertStringContainsString('need setup', $res->json('message'));
        $this->assertSame('none', $rec->fresh()->transcriptStatus);

        // the page itself loads fine and says so
        $this->actingAs($user)->get(route('recordings.show', ['id' => $rec->id]))->assertOk();
    }

    public function test_a_recording_still_saving_cannot_be_transcribed(): void
    {
        $this->withOpenAi();
        $user = User::factory()->create();
        $rec = $this->makeRecording($user, ['status' => 'uploading']);

        $this->actingAs($user)->postJson(route('recordings.action', ['id' => $rec->id]), ['action' => 'transcribe'])->assertStatus(422);
        $this->assertSame('none', MeetRecording::find($rec->id)->transcriptStatus);
    }

    public function test_the_sweeper_does_queued_transcripts_no_worker_took_and_queues_stuck_ones_again(): void
    {
        $this->withoutAiKeys();
        $user = User::factory()->create();
        $waiting = $this->makeRecording($user, ['transcriptStatus' => 'queued']);
        $fresh = $this->makeRecording($user, ['transcriptStatus' => 'queued']);
        $stuck = $this->makeRecording($user, ['transcriptStatus' => 'running']);
        foreach ([$waiting, $fresh, $stuck] as $rec) {
            $this->giveCaptions($rec);
        }
        // queued two minutes ago (a worker would have taken it), just now (one still may), running for 40 minutes (died)
        MeetRecording::whereKey($waiting->id)->update(['updated_at' => now()->subMinutes(2)]);
        MeetRecording::whereKey($fresh->id)->update(['updated_at' => now()->subSeconds(10)]);
        MeetRecording::whereKey($stuck->id)->update(['updated_at' => now()->subMinutes(40)]);

        // the stuck one is queued again with an old time, so it goes first (one transcript per run)
        $this->artisan('recordings:run')->assertSuccessful();
        $this->assertSame('done', $stuck->fresh()->transcriptStatus);
        $this->assertSame('captions', $stuck->fresh()->transcriptSource);
        $this->assertSame('queued', $waiting->fresh()->transcriptStatus);

        // the next run takes the one no worker took; the one queued a moment ago is left for a worker
        $this->artisan('recordings:run')->assertSuccessful();
        $this->assertSame('done', $waiting->fresh()->transcriptStatus);
        $this->assertSame('queued', $fresh->fresh()->transcriptStatus);
    }
}
