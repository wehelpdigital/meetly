<?php

namespace Tests\Feature\Recordings;

use App\Models\AiClipRun;
use App\Models\AiUsage;
use App\Models\User;
use App\Services\Ai\AiRouter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * AI clips in the video editor (editor.ai-clips): the AI reads the words said
 * in a video, heard on the person's computer, and picks the clips. Claude goes
 * first, up to the budget DS AXIS sets for the cycle of its credits, then
 * Gemini; the plan's minutes of video a month are the limit for the person.
 */
class AiClipsTest extends TestCase
{
    use RefreshDatabase;

    private const SUBJECT = 'a3f1c9e0b2d4f6a8c0e2b4d6f8a0c2e4b6d8f0a2c4e6b8d0f2a4c6e8b0d2f4a6';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['meetly.ai.anthropic_key' => 'sk-ant-test', 'meetly.ai.gemini_key' => 'gm-test']);
    }

    /** DS AXIS's GET /site, as Plans caches it, with its AI settings. */
    private function axis(array $ai = []): void
    {
        Cache::put('meetly.mother.site', ['ai' => $ai + ['enabled' => true, 'claudeModel' => 'claude-opus-5-6', 'claudeBudgetUsd' => null, 'renewDay' => 15, 'geminiModel' => 'gemini-flash-latest']], 600);
    }

    private function claudeSays(array $clips, string $model = 'claude-opus-5-6'): array
    {
        return [
            'model' => $model,
            'stop_reason' => 'end_turn',
            'content' => [['type' => 'thinking', 'thinking' => ''], ['type' => 'text', 'text' => json_encode(['clips' => $clips])]],
            'usage' => ['input_tokens' => 3000, 'output_tokens' => 500],
        ];
    }

    private function geminiSays(array $clips): array
    {
        return [
            'candidates' => [['content' => ['parts' => [['text' => 'thinking it over', 'thought' => true], ['text' => json_encode(['clips' => $clips])]]], 'finishReason' => 'STOP']],
            'usageMetadata' => ['promptTokenCount' => 3000, 'candidatesTokenCount' => 400, 'thoughtsTokenCount' => 100],
        ];
    }

    private function clip(array $over = []): array
    {
        return $over + ['start' => 12.0, 'end' => 52.5, 'title' => 'Why most videos lose people', 'hook' => 'Most videos lose people in 3 seconds.', 'why' => 'A bold claim, then the fix.', 'score' => 84, 'focus' => 0.42];
    }

    private function start(User $user, array $over = []): TestResponse
    {
        return $this->actingAs($user)->postJson(route('editor.ai-clips'), $over + [
            'step' => 'start', 'seconds' => 600, 'subject' => self::SUBJECT, 'platform' => 'shorts', 'min' => 20, 'max' => 60, 'count' => 5, 'language' => 'en',
        ]);
    }

    private function window(User $user, string $run, array $over = []): TestResponse
    {
        return $this->actingAs($user)->postJson(route('editor.ai-clips'), $over + [
            'step' => 'window', 'run' => $run, 'from' => 0, 'to' => 300,
            'lines' => [[0, 11.5, 'Hello and welcome back.'], [12.0, 20.2, 'Most videos lose people in 3 seconds.'], [20.6, 52.5, 'Here is how you keep them watching, step by step.']],
            'pictures' => [['t' => 30, 'jpeg' => '/9j/'.base64_encode('a small picture')]],
        ]);
    }

    public function test_guests_and_accounts_on_hold_are_turned_away(): void
    {
        $this->postJson(route('editor.ai-clips'), ['step' => 'status'])->assertUnauthorized();
        $this->actingAs(User::factory()->suspended()->create())->postJson(route('editor.ai-clips'), ['step' => 'status'])->assertForbidden();
    }

    public function test_the_editor_says_which_plans_have_ai_clips_and_the_minutes_left(): void
    {
        $this->axis();
        $page = $this->actingAs(User::factory()->create())->get(route('editor', ['frame' => 1]))->assertOk();
        // the worker that hears the words on the computer, and the library it runs
        $page->assertSee('studio-app\\/js\\/studio-whisper.js?v=', false)->assertSee('@huggingface\\/transformers@4.3.2', false);
        $free = $page->viewData('config');
        $this->assertFalse($free['aiClips']['plan']);
        $this->assertSame(route('editor.ai-clips'), $free['routes']['aiClips']);

        $starter = User::factory()->onPlan('starter')->create();
        AiClipRun::factory()->for($starter)->create(['minutes' => 25, 'answered' => 3]);
        AiClipRun::factory()->for($starter)->create(['minutes' => 40, 'answered' => 0]); // the AI never answered it: not counted
        $config = $this->actingAs($starter)->get(route('editor', ['frame' => 1]))->viewData('config');
        $this->assertSame(['plan' => true, 'ready' => true, 'cap' => 120, 'left' => 95], array_intersect_key($config['aiClips'], array_flip(['plan', 'ready', 'cap', 'left'])));

        // no key at all: not ready
        config(['meetly.ai.anthropic_key' => '', 'meetly.ai.gemini_key' => '']);
        $this->actingAs($starter)->postJson(route('editor.ai-clips'), ['step' => 'status'])->assertOk()->assertJsonPath('data.ready', false);
        // switched off in DS AXIS
        config(['meetly.ai.anthropic_key' => 'sk-ant-test']);
        $this->axis(['enabled' => false]);
        $this->actingAs($starter)->postJson(route('editor.ai-clips'), ['step' => 'status'])->assertOk()->assertJsonPath('data.ready', false);
    }

    public function test_a_run_needs_the_plan_and_the_minutes(): void
    {
        $this->axis();
        $this->start(User::factory()->create())->assertForbidden()->assertJsonPath('message', fn ($m) => str_contains($m, 'paid plan'));

        $starter = User::factory()->onPlan('starter')->create();
        $this->start($starter, ['seconds' => 121 * 60])->assertStatus(429)
            ->assertJsonPath('message', fn ($m) => str_contains($m, '121 minutes long, and your plan has 120 minutes of AI clips left this month'));

        $run = $this->start($starter)->assertOk()->assertJsonPath('data.minutes', 10)->json('data.run');
        $this->assertSame(['min' => 20, 'max' => 60, 'count' => 5, 'language' => 'en'], AiClipRun::where('token', $run)->value('settings'));
        // 3 windows of 4 minutes: twice each, and a few over
        $this->assertSame(10, AiClipRun::where('token', $run)->value('calls_allowed'));

        $this->start($starter, ['max' => 900])->assertUnprocessable();
        $this->start($starter, ['subject' => 'not-a-fingerprint'])->assertUnprocessable();
        $this->start($starter, ['seconds' => 15])->assertUnprocessable()->assertJsonPath('message', 'This video is shorter than one clip: choose shorter clips.');
    }

    public function test_the_same_edit_read_again_this_cycle_costs_no_minutes(): void
    {
        $this->axis();
        $user = User::factory()->onPlan('starter')->create();
        AiClipRun::factory()->for($user)->create(['subject' => self::SUBJECT, 'seconds' => 601, 'minutes' => 11, 'answered' => 2]);

        $this->start($user)->assertOk()->assertJsonPath('data.minutes', 0)->assertJsonPath('data.left', 109);
        // another video costs its minutes
        $this->start($user, ['subject' => str_repeat('b', 64)])->assertOk()->assertJsonPath('data.minutes', 10);
    }

    public function test_claude_reads_a_window_and_its_clips_are_cleaned(): void
    {
        $this->axis();
        Http::fake(['api.anthropic.com/*' => Http::response($this->claudeSays([
            $this->clip(['title' => '<b>Why</b> most   videos lose people', 'focus' => 4]),
            $this->clip(['start' => 100, 'end' => 104, 'title' => 'Too short']),
            $this->clip(['start' => 270, 'end' => 900, 'title' => 'Past the window']),
        ]))]);
        $user = User::factory()->onPlan('starter')->create();
        $run = $this->start($user)->json('data.run');

        $clips = $this->window($user, $run)->assertOk()->json('data.clips');

        $this->assertCount(2, $clips);
        $this->assertSame(['start' => 12, 'end' => 52.5, 'title' => 'Why most videos lose people', 'hook' => 'Most videos lose people in 3 seconds.', 'why' => 'A bold claim, then the fix.', 'score' => 84, 'focus' => 1], $clips[0]);
        // cut at the end of the part it read
        $this->assertSame([270, 300], [$clips[1]['start'], $clips[1]['end']]);

        Http::assertSent(function (Request $request) {
            $body = $request->data();

            return $request->url() === 'https://api.anthropic.com/v1/messages'
                && $request->hasHeader('x-api-key', 'sk-ant-test')
                && $request->hasHeader('anthropic-version', '2026-10-21')
                && $request->hasHeader('anthropic-beta', 'server-side-fallback-2026-07-01')
                && $body['model'] === 'claude-opus-5-6'
                && $body['fallbacks'] === 'default'
                && $body['output_config']['effort'] === 'low'
                && $body['output_config']['format']['type'] === 'json_schema'
                && $body['output_config']['format']['schema']['properties']['clips']['items']['additionalProperties'] === false
                && ! isset($body['temperature'])
                && str_contains($body['messages'][0]['content'][0]['text'], '[12.0–20.2] Most videos lose people in 3 seconds.')
                && $body['messages'][0]['content'][2]['type'] === 'image'
                && $body['messages'][0]['content'][2]['source']['media_type'] === 'image/jpeg'
                && str_contains($body['system'], 'YouTube Shorts, each 20 to 60 seconds long');
        });
        $usage = AiUsage::sole();
        $this->assertSame(['claude', 'claude-opus-5-6', 'clips.window', 3000, 500, true], [$usage->provider, $usage->model, $usage->purpose, $usage->input_tokens, $usage->output_tokens, $usage->ok]);
        $this->assertEqualsWithDelta(0.022, $usage->cost_usd, 1e-9); // 3000 × $4 + 500 × $20 per million
        $this->assertSame([1, 1], [AiClipRun::where('token', $run)->value('calls'), AiClipRun::where('token', $run)->value('answered')]);
    }

    public function test_once_claudes_budget_is_spent_gemini_answers(): void
    {
        $this->axis(['claudeBudgetUsd' => 1.5, 'geminiModel' => 'gemini-3-flash']);
        AiUsage::factory()->create(['cost_usd' => 1.6]);
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response($this->geminiSays([$this->clip()]))]);
        $user = User::factory()->onPlan('starter')->create();
        $run = $this->start($user)->json('data.run');

        $this->window($user, $run)->assertOk()->assertJsonPath('data.clips.0.title', 'Why most videos lose people');

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => $request->url() === 'https://generativelanguage.googleapis.com/v1beta/models/gemini-3-flash:generateContent'
            && $request->hasHeader('x-goog-api-key', 'gm-test')
            && $request->data()['generationConfig']['responseMimeType'] === 'application/json'
            && $request->data()['generationConfig']['responseSchema']['properties']['clips']['items']['properties']['score']['type'] === 'INTEGER'
            && ! isset($request->data()['generationConfig']['responseSchema']['additionalProperties'])
            && $request->data()['contents'][0]['parts'][2]['inlineData']['mimeType'] === 'image/jpeg');
        $usage = AiUsage::where('provider', 'gemini')->sole();
        $this->assertEqualsWithDelta((3000 * 0.30 + 500 * 2.50) / 1_000_000, $usage->cost_usd, 1e-9);
    }

    public function test_spending_before_the_credits_renewed_does_not_count(): void
    {
        $this->travelTo(now()->timezone('Asia/Manila')->setDate(2027, 1, 20)->setTime(10, 0));
        $this->axis(['claudeBudgetUsd' => 1.5, 'renewDay' => 18]);
        AiUsage::factory()->create(['cost_usd' => 5, 'created_at' => now()->subDays(3)]); // January 17: the cycle before
        Http::fake(['api.anthropic.com/*' => Http::response($this->claudeSays([$this->clip()]))]);
        $user = User::factory()->onPlan('starter')->create();

        $this->window($user, $this->start($user)->json('data.run'))->assertOk();

        Http::assertSent(fn (Request $request) => str_starts_with($request->url(), 'https://api.anthropic.com/'));
    }

    public function test_claude_out_of_credit_hands_over_to_gemini_in_the_same_call_and_is_skipped_for_a_while(): void
    {
        $this->axis();
        Http::fake([
            'api.anthropic.com/*' => Http::response(['type' => 'error', 'error' => ['type' => 'invalid_request_error', 'message' => 'Your credit balance is too low to access the Anthropic API.']], 400),
            'generativelanguage.googleapis.com/*' => Http::response($this->geminiSays([$this->clip()])),
        ]);
        $user = User::factory()->onPlan('starter')->create();
        $run = $this->start($user)->json('data.run');

        $this->window($user, $run)->assertOk()->assertJsonCount(1, 'data.clips');
        $this->window($user, $run)->assertOk();

        // Claude was asked once only: the second window went straight to Gemini
        $this->assertSame(1, collect(Http::recorded())->filter(fn ($pair) => str_contains($pair[0]->url(), 'anthropic'))->count());
        $this->assertSame([1, 2], [AiUsage::where('provider', 'claude')->where('ok', false)->count(), AiUsage::where('provider', 'gemini')->where('ok', true)->count()]);
        $this->assertSame('out of credit', app(AiRouter::class)->report()['claudeOff']);
    }

    public function test_when_nobody_answers_in_time_the_browser_is_told_to_try_again_and_the_run_moves_to_gemini(): void
    {
        $this->axis();
        config(['meetly.ai.gemini_key' => '']);
        Http::fake(['api.anthropic.com/*' => Http::failedConnection('Operation timed out')]);
        $user = User::factory()->onPlan('starter')->create();
        $run = $this->start($user)->json('data.run');

        $this->window($user, $run)->assertStatus(503)->assertJsonPath('again', true)->assertJsonPath('message', 'Claude did not answer in time.');

        $this->assertSame('gemini', AiClipRun::where('token', $run)->value('provider'));
        $this->assertSame(0, AiClipRun::where('token', $run)->value('answered'));
        // a run the AI never answered costs no minutes
        $this->actingAs($user)->postJson(route('editor.ai-clips'), ['step' => 'status'])->assertJsonPath('data.left', 120);
    }

    public function test_a_very_long_heard_line_is_cut_down_instead_of_stopping_the_search(): void
    {
        $this->axis();
        Http::fake(['api.anthropic.com/*' => Http::response($this->claudeSays([$this->clip()]))]);
        $user = User::factory()->onPlan('starter')->create();
        $run = $this->start($user)->json('data.run');
        $long = str_repeat('Salamat po sa inyong lahat. ', 80); // about 2,200 characters: Whisper repeating itself

        $this->window($user, $run, ['lines' => [[0, 11.5, 'Hello and welcome back.'], [12.0, 52.5, $long]]])
            ->assertOk()->assertJsonPath('data.clips.0.title', 'Why most videos lose people');

        Http::assertSent(function (Request $request) {
            $text = $request->data()['messages'][0]['content'][0]['text'];
            preg_match('/^\[12\.0–52\.5\] (.*)$/mu', $text, $line);

            return isset($line[1]) && mb_strlen($line[1]) <= 500 && str_ends_with($line[1], '…');
        });
    }

    public function test_a_window_without_words_asks_nobody(): void
    {
        $this->axis();
        Http::fake();
        $user = User::factory()->onPlan('starter')->create();
        $run = $this->start($user)->json('data.run');

        $this->window($user, $run, ['lines' => []])->assertOk()->assertJsonPath('data.clips', []);

        Http::assertNothingSent();
    }

    public function test_a_run_asks_only_as_often_as_its_video_needs_and_only_for_its_owner(): void
    {
        $this->axis();
        Http::fake(['api.anthropic.com/*' => Http::response($this->claudeSays([]))]);
        $user = User::factory()->onPlan('starter')->create();
        $run = AiClipRun::factory()->for($user)->create(['calls' => 10, 'calls_allowed' => 10]);

        $this->window($user, $run->token)->assertStatus(429);
        $this->window(User::factory()->onPlan('starter')->create(), $run->token)->assertStatus(410);
        $old = AiClipRun::factory()->for($user)->create(['created_at' => now()->subHours(7)]);
        $this->window($user, $old->token)->assertStatus(410);

        Http::assertNothingSent();
    }

    public function test_the_pick_keeps_only_clips_it_was_given_best_first(): void
    {
        $this->axis();
        Http::fake(['api.anthropic.com/*' => Http::response([
            'model' => 'claude-opus-5-6',
            'stop_reason' => 'end_turn',
            'content' => [['type' => 'text', 'text' => json_encode(['clips' => [
                ['id' => 7, 'title' => 'Keep them watching', 'caption' => 'Three seconds is all you get. #shorts #video', 'why' => 'The strongest hook.'],
                ['id' => 99, 'title' => 'Made up', 'caption' => '', 'why' => ''],
                ['id' => 7, 'title' => 'Twice', 'caption' => '', 'why' => ''],
                ['id' => 2, 'title' => 'The fix', 'caption' => 'Step by step. #tips', 'why' => 'A clear takeaway.'],
            ]])]],
            'usage' => ['input_tokens' => 2000, 'output_tokens' => 300],
        ])]);
        $user = User::factory()->onPlan('starter')->create();
        $run = $this->start($user, ['count' => 2])->json('data.run');

        $clips = $this->actingAs($user)->postJson(route('editor.ai-clips'), ['step' => 'pick', 'run' => $run, 'candidates' => [
            ['id' => 2, 'start' => 12, 'end' => 52.5, 'score' => 80, 'title' => 'Why most videos lose people', 'hook' => 'Most videos…', 'why' => 'Bold.', 'says' => 'Most videos lose people in 3 seconds.'],
            ['id' => 7, 'start' => 300, 'end' => 340, 'score' => 75, 'title' => 'Second', 'says' => 'Keep them watching.'],
        ]])->assertOk()->json('data.clips');

        $this->assertSame([7, 2], array_column($clips, 'id'));
        $this->assertSame('Three seconds is all you get. #shorts #video', $clips[0]['caption']);
        Http::assertSent(fn (Request $request) => str_contains($request->data()['messages'][0]['content'][0]['text'], '#2 [12.0–52.5 s, 41 s long] score 80')
            && str_contains($request->data()['system'], 'choose the 2 best to post as YouTube Shorts'));
        $this->assertSame('clips.pick', AiUsage::sole()->purpose);
    }

    public function test_asking_for_every_good_clip_reads_more_in_each_part_and_keeps_all_the_ai_keeps(): void
    {
        $this->axis();
        Http::fake(['api.anthropic.com/*' => Http::sequence()
            ->push($this->claudeSays([$this->clip()]))
            ->push($this->claudeSays([
                ['id' => 2, 'title' => 'Why most videos lose people', 'caption' => 'Three seconds. #shorts', 'why' => 'A bold claim.'],
                ['id' => 5, 'title' => 'The fix', 'caption' => 'Step by step. #tips', 'why' => 'A clear takeaway.'],
                ['id' => 9, 'title' => 'One more', 'caption' => 'And then some. #video', 'why' => 'A story.'],
            ]))]);
        $user = User::factory()->onPlan('starter')->create();
        $this->start($user, ['count' => -1])->assertUnprocessable();

        $run = $this->start($user, ['count' => 0])->assertOk()->assertJsonPath('data.settings.count', 0)->json('data.run');
        // 3 windows of 4 minutes, and the pick asked once for each few clips found in them
        $this->assertSame(16, AiClipRun::where('token', $run)->value('calls_allowed'));
        $this->window($user, $run)->assertOk();
        $candidates = collect([2, 5, 9])->map(fn (int $id) => ['id' => $id, 'start' => $id * 40, 'end' => $id * 40 + 30, 'score' => 70, 'title' => 'Clip '.$id, 'says' => 'Words.'])->all();
        $clips = $this->actingAs($user)->postJson(route('editor.ai-clips'), ['step' => 'pick', 'run' => $run, 'candidates' => $candidates])
            ->assertOk()->json('data.clips');

        $this->assertSame([2, 5, 9], array_column($clips, 'id'));
        $sent = collect(Http::recorded())->map(fn ($pair) => $pair[0]->data());
        $this->assertStringContainsString('Find every clip good enough to post that starts and ends inside this part, at most 8.', $sent[0]['messages'][0]['content'][0]['text']);
        $this->assertStringContainsString('you keep every one good enough to post as YouTube Shorts', $sent[1]['system']);
        $this->assertStringContainsString('Keep every clip here that is good enough to post as YouTube Shorts', $sent[1]['messages'][0]['content'][0]['text']);
    }

    public function test_meetly_sync_reports_the_cycles_ai_spending_to_ds_axis(): void
    {
        $this->axis(['renewDay' => 15]);
        config(['meetly.mother.token' => 'secret-token']);
        AiUsage::factory()->create(['cost_usd' => 0.5]);
        AiUsage::factory()->create(['cost_usd' => 0.25, 'ok' => false, 'input_tokens' => 0, 'output_tokens' => 0]);
        AiUsage::factory()->gemini()->create();
        AiUsage::factory()->create(['cost_usd' => 9, 'created_at' => now()->subMonths(2)]);
        AiClipRun::factory()->create(['minutes' => 12, 'answered' => 1]);
        Http::fake(['axis.test/*' => Http::response(['data' => ['saved' => true]])]);

        $this->artisan('meetly:sync')->expectsOutputToContain('AI usage reported: yes')->assertSuccessful();

        Http::assertSent(function (Request $request) {
            if ($request->url() !== 'https://axis.test/api/meetly/v1/ai-usage') {
                return false;
            }
            $body = $request->data();

            return $request->hasHeader('X-Meetly-Signature')
                && $body['claude']['usd'] === 0.75 && $body['claude']['calls'] === 1 && $body['claude']['failed'] === 1
                && $body['gemini']['calls'] === 1
                && $body['keys'] === ['claude' => true, 'gemini' => true]
                && $body['minutes'] === 12 && $body['runs'] === 1
                && str_contains($body['cycle']['from'], '-15T00:00:00+08:00');
        });
    }
}
