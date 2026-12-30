<?php

namespace Tests\Feature\Recordings;

use App\Models\AiClipRun;
use App\Models\AiCreditLot;
use App\Models\AiUsage;
use App\Models\User;
use App\Services\Ai\AiClipFinder;
use App\Services\Ai\AiCredits;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * AI credits and the ways the AI may run (Settings › AI): LemonJuice's AI paid
 * with credits (the plan's for the month first, then packs bought), the
 * person's own key, or the AI on their computer, and captions written in the
 * style asked.
 */
class AiCreditsTest extends TestCase
{
    use RefreshDatabase;

    private const SUBJECT = 'b3f1c9e0b2d4f6a8c0e2b4d6f8a0c2e4b6d8f0a2c4e6b8d0f2a4c6e8b0d2f4a6';

    private const CLAUDE = 'https://api.anthropic.com/v1/messages';

    private const GEMINI = 'https://generativelanguage.googleapis.com/*';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['meetly.ai.anthropic_key' => 'sk-ant-ours', 'meetly.ai.gemini_key' => 'gm-ours']);
        Cache::put('meetly.mother.site', ['ai' => ['enabled' => true, 'claudeModel' => 'claude-opus-5-6', 'claudeBudgetUsd' => null, 'renewDay' => 15, 'geminiModel' => 'gemini-flash-latest']], 600);
    }

    private function claudeSays(array $answer): array
    {
        return ['model' => 'claude-opus-5-6', 'stop_reason' => 'end_turn', 'content' => [['type' => 'text', 'text' => json_encode($answer)]], 'usage' => ['input_tokens' => 1000, 'output_tokens' => 200]];
    }

    private function geminiSays(array $answer): array
    {
        return ['candidates' => [['content' => ['parts' => [['text' => json_encode($answer)]]], 'finishReason' => 'STOP']], 'usageMetadata' => ['promptTokenCount' => 1000, 'candidatesTokenCount' => 200]];
    }

    private function clip(): array
    {
        return ['start' => 12.0, 'end' => 52.5, 'title' => 'Why most videos lose people', 'hook' => 'Most videos lose people.', 'why' => 'A bold claim.', 'score' => 84, 'focus' => 0.5];
    }

    private function ai(User $user, array $data): TestResponse
    {
        return $this->actingAs($user)->postJson(route('editor.ai-clips'), $data);
    }

    private function start(User $user, int $minutes = 10): TestResponse
    {
        return $this->ai($user, ['step' => 'start', 'seconds' => $minutes * 60, 'subject' => self::SUBJECT, 'platform' => 'shorts', 'min' => 20, 'max' => 60, 'count' => 5, 'language' => 'en']);
    }

    private function window(User $user, string $run, array $over = []): TestResponse
    {
        return $this->ai($user, $over + [
            'step' => 'window', 'run' => $run, 'from' => 0, 'to' => 240,
            'lines' => [[12.0, 20.2, 'Most videos lose people in 3 seconds.'], [20.6, 52.5, 'Here is how you keep them watching.']],
            'pictures' => [['t' => 30, 'jpeg' => '/9j/'.base64_encode('a small picture')]],
        ]);
    }

    private function captions(User $user, int $clips = 6, array $over = []): TestResponse
    {
        $list = [];
        for ($i = 1; $i <= $clips; $i++) {
            $list[] = ['id' => $i, 'title' => 'Clip '.$i, 'why' => 'It teaches one thing.', 'says' => 'Here is the one thing to know number '.$i.'.'];
        }

        return $this->ai($user, $over + ['step' => 'captions', 'platform' => 'tiktok', 'clips' => $list, 'style' => ['tone' => 'funny', 'hashtags' => 'few', 'language' => 'en']]);
    }

    public function test_a_run_uses_the_plans_credits_first_then_packs_once_the_ai_answers(): void
    {
        $user = User::factory()->onPlan('starter')->create();
        $lot = AiCreditLot::factory()->for($user)->create(['credits' => 100]);

        $run = $this->start($user, 150)->assertOk()->assertJsonPath('data.minutes', 150)->json('data.run');
        $this->assertSame(30, AiClipRun::where('token', $run)->value('bought'));
        // nothing taken from the pack until the AI answers
        $this->assertSame(0, $lot->fresh()->used);

        Http::fake([self::CLAUDE => Http::response($this->claudeSays(['clips' => [$this->clip()]]))]);
        $this->window($user, $run)->assertOk();
        $this->window($user, $run)->assertOk();

        $this->assertSame(30, $lot->fresh()->used);
        $this->assertSame(['cap' => 120, 'used' => 120, 'month' => 0, 'bought' => 70, 'left' => 70],
            array_intersect_key(app(AiCredits::class)->summary($user), array_flip(['cap', 'used', 'month', 'bought', 'left'])));
    }

    public function test_without_enough_credits_it_says_how_to_go_on(): void
    {
        $user = User::factory()->onPlan('starter')->create();
        AiCreditLot::factory()->for($user)->create(['credits' => 100]);
        AiCreditLot::factory()->for($user)->expired()->create(['credits' => 500]);

        $this->start($user, 221)->assertStatus(429)
            ->assertJsonPath('message', fn ($m) => str_contains($m, 'needs 221 AI credits, and you have 220 left') && str_contains($m, 'Buy more AI credits, or use your own AI key or the AI on your computer'));
        $this->start($user, 220)->assertOk();
    }

    public function test_bought_credits_stay_when_the_ai_never_answers(): void
    {
        $user = User::factory()->onPlan('starter')->create();
        $lot = AiCreditLot::factory()->for($user)->create(['credits' => 100]);
        $run = $this->start($user, 150)->json('data.run');

        Http::fake([self::CLAUDE => Http::response(['error' => ['message' => 'Overloaded']], 529), self::GEMINI => Http::response([], 500)]);
        $this->window($user, $run)->assertStatus(503);

        $this->assertSame(0, $lot->fresh()->used);
        $this->assertSame(220, app(AiCredits::class)->summary($user)['left']);
    }

    public function test_an_own_key_asks_only_its_provider_and_uses_no_credits(): void
    {
        $user = User::factory()->onPlan('starter')->create();
        $user->forceFill(['ai_mode' => 'own', 'ai_provider' => 'gemini', 'ai_key' => 'gm-their-own-key-1234567'])->save();
        // switched off for LemonJuice's AI: their own key still works
        Cache::put('meetly.mother.site', ['ai' => ['enabled' => false]], 600);
        $this->ai($user, ['step' => 'status'])->assertOk()->assertJsonPath('data.mode', 'own')->assertJsonPath('data.ready', true)
            ->assertJsonPath('data.left', AiClipFinder::NO_LIMIT);

        $run = $this->start($user, 300)->assertOk()->assertJsonPath('data.minutes', 0)->json('data.run');
        Http::fake([self::GEMINI => Http::response($this->geminiSays(['clips' => [$this->clip()]]))]);
        $this->window($user, $run)->assertOk()->assertJsonCount(1, 'data.clips');

        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'generativelanguage') && $r->header('x-goog-api-key') === ['gm-their-own-key-1234567']);
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'anthropic'));
        $this->assertSame(0, AiUsage::count());
        $this->assertSame(0, app(AiCredits::class)->monthly($user)['used']);
    }

    public function test_a_refused_own_key_says_to_check_it(): void
    {
        $user = User::factory()->onPlan('starter')->create();
        $user->forceFill(['ai_mode' => 'own', 'ai_provider' => 'claude', 'ai_key' => 'sk-ant-their-own-key-12345'])->save();
        $run = $this->start($user)->json('data.run');
        Http::fake([self::CLAUDE => Http::response(['error' => ['message' => 'invalid x-api-key']], 401)]);

        $this->window($user, $run)->assertStatus(503)->assertJsonPath('message', 'Your Claude key was refused. Check it in Settings › AI.');
        Http::assertSent(fn (Request $r) => $r->header('x-api-key') === ['sk-ant-their-own-key-12345']);
        // LemonJuice's own Claude is not put aside for it
        $this->assertNull(Cache::get('meetly.ai.claudeOff'));
    }

    public function test_on_the_computer_each_step_says_what_to_ask_then_checks_the_answer(): void
    {
        Http::fake();
        $user = User::factory()->onPlan('starter')->create();
        $user->forceFill(['ai_mode' => 'local'])->save();

        $run = $this->start($user, 300)->assertOk()->assertJsonPath('data.minutes', 0)->json('data.run');
        $ask = $this->window($user, $run)->assertOk()->json('data.ask');
        $this->assertStringContainsString('in the shape of this JSON Schema', $ask['system']);
        $this->assertStringContainsString('Most videos lose people in 3 seconds.', $ask['text']);
        $this->assertStringNotContainsString('Picture at', $ask['text']);
        $this->assertSame(['clips'], $ask['schema']['required']);

        $far = ['start' => 5.0, 'end' => 9.0] + $this->clip();
        $clips = $this->window($user, $run, ['answer' => ['clips' => [$this->clip(), $far]]])->assertOk()->json('data.clips');
        $this->assertCount(1, $clips);   // a clip too short to be one is left out, as from any AI
        $this->assertSame([1, 0], [AiClipRun::where('token', $run)->value('answered'), AiClipRun::where('token', $run)->value('calls')]);
        Http::assertNothingSent();
    }

    public function test_captions_are_written_in_the_style_asked_for_a_credit_every_five_clips(): void
    {
        $user = User::factory()->onPlan('starter')->create();
        Http::fake([self::CLAUDE => Http::response($this->claudeSays(['captions' => [
            ['id' => 1, 'caption' => "POV: you finally get it 😂\nSave this.", 'hashtags' => ['#learn', 'tips ', 'learn', 'how to']],
            ['id' => 99, 'caption' => 'Not asked for', 'hashtags' => []],
        ]]))]);

        $data = $this->captions($user, 6)->assertOk()->json('data');

        $this->assertSame(2, $data['credits']);
        $this->assertSame([['id' => 1, 'caption' => "POV: you finally get it 😂\nSave this.", 'hashtags' => ['#learn', '#tips', '#howto']]], $data['captions']);
        $this->assertSame(118, $data['ai']['left']);
        Http::assertSent(fn (Request $r) => str_contains($r['system'], 'funny and playful') && str_contains($r['system'], '2 to 4 fitting hashtags')
            && str_contains($r['system'], 'TikTok') && str_contains(json_encode($r['messages']), 'Here is the one thing to know number 6.'));
        $this->assertSame(['captions', 'credits', 2], [AiClipRun::sole()->settings['kind'], AiClipRun::sole()->mode, AiClipRun::sole()->minutes]);

        $this->captions($user, 11)->assertUnprocessable();
    }

    public function test_captions_on_the_computer_use_no_credits(): void
    {
        Http::fake();
        $user = User::factory()->onPlan('starter')->create();
        $user->forceFill(['ai_mode' => 'local'])->save();

        $this->captions($user, 2)->assertOk()->assertJsonPath('data.ask.schema.required', ['captions']);
        $this->captions($user, 2, ['answer' => ['captions' => [['id' => 2, 'caption' => 'Two', 'hashtags' => []]]]])->assertOk()
            ->assertJsonPath('data.credits', 0)->assertJsonPath('data.captions.0.caption', 'Two');
        $this->assertSame(0, AiClipRun::count());
        Http::assertNothingSent();
    }

    public function test_admins_use_lemonjuices_ai_with_no_limit_whatever_they_chose(): void
    {
        $admin = User::factory()->admin()->create();
        $admin->forceFill(['ai_mode' => 'local'])->save();

        $this->ai($admin, ['step' => 'status'])->assertOk()->assertJsonPath('data.mode', 'admin')->assertJsonPath('data.left', AiClipFinder::NO_LIMIT);
        $this->start($admin, 700)->assertOk();
        $this->assertSame('admin', AiClipRun::sole()->mode);
    }

    public function test_free_plans_have_no_ai_features_in_any_mode(): void
    {
        $user = User::factory()->create();
        $user->forceFill(['ai_mode' => 'local'])->save();

        $this->start($user)->assertForbidden()->assertJsonPath('message', fn ($m) => str_contains($m, 'paid plan'));
        $this->captions($user, 1)->assertForbidden();
    }
}
