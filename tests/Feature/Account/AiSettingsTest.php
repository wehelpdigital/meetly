<?php

namespace Tests\Feature\Account;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Settings › AI: who does the AI work (LemonJuice's AI with credits, their own
 * Claude or Gemini key, or the AI on their computer), on paid plans; admins
 * always use LemonJuice's.
 */
class AiSettingsTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = 'sk-ant-api03-their-own-key-0000';

    private function save(User $user, array $data)
    {
        return $this->actingAs($user)->from(route('settings.index'))->put(route('settings.ai'), $data);
    }

    public function test_the_tab_offers_the_three_ways_on_a_paid_plan(): void
    {
        Http::fake();
        $this->actingAs(User::factory()->onPlan('starter')->create())->get(route('settings.index'))->assertOk()
            ->assertSee('id="ai"', false)
            ->assertSeeInOrder(['LemonJuice AI', 'My own AI key', 'AI on my computer'])
            ->assertSee('120 left')
            ->assertSee('meet-app/js/meet-localai.js?v=', false)
            ->assertSee('OLLAMA_ORIGINS');

        $this->actingAs(User::factory()->create())->get(route('settings.index'))->assertOk()
            ->assertSee('AI clips and AI captions come with a paid plan.')->assertDontSee('name="mode"', false);
        $this->actingAs(User::factory()->admin()->create())->get(route('settings.index'))->assertOk()
            ->assertSee('always use LemonJuice’s own AI')->assertDontSee('name="mode"', false);
    }

    public function test_an_own_key_is_tried_before_it_is_saved_and_kept_encrypted(): void
    {
        $user = User::factory()->onPlan('starter')->create();
        Http::fake(['api.anthropic.com/v1/models*' => Http::sequence()
            ->push(['error' => ['message' => 'invalid x-api-key']], 401)
            ->push(['data' => [['id' => 'claude-opus-5-6']]])]);
        $this->save($user, ['mode' => 'own', 'provider' => 'claude', 'key' => self::KEY])
            ->assertSessionHasErrorsIn('ai', ['key' => 'That key was refused by Anthropic. Copy it again from console.anthropic.com.']);
        $this->assertNull($user->fresh()->ai_key);

        $this->save($user, ['mode' => 'own', 'provider' => 'claude', 'key' => ' '.self::KEY.' '])
            ->assertRedirect(route('settings.index').'#ai')->assertSessionHas('success', 'Saved: the AI features use your own Claude (Anthropic) key, and no AI credits.');
        Http::assertSent(fn (Request $r) => $r->header('x-api-key') === [self::KEY]);

        $fresh = $user->fresh();
        $this->assertSame(['own', 'claude', self::KEY], [$fresh->ai_mode, $fresh->ai_provider, $fresh->ai_key]);
        $this->assertNotSame(self::KEY, DB::table('users')->where('id', $user->id)->value('ai_key'));
        $this->assertArrayNotHasKey('ai_key', $fresh->toArray());
        $this->actingAs($fresh)->get(route('settings.index'))->assertSee('Saved key ending in 0000')->assertDontSee(self::KEY);
    }

    public function test_an_empty_key_keeps_the_saved_one_and_a_key_can_be_removed(): void
    {
        Http::fake();
        $user = User::factory()->onPlan('starter')->create();
        $user->forceFill(['ai_mode' => 'credits', 'ai_provider' => 'claude', 'ai_key' => self::KEY])->save();

        $this->save($user, ['mode' => 'own', 'provider' => 'claude', 'key' => ''])->assertSessionHas('success');
        $this->assertSame(['own', self::KEY], [$user->fresh()->ai_mode, $user->fresh()->ai_key]);
        Http::assertNothingSent();

        // another provider needs its own key
        $this->save($user, ['mode' => 'own', 'provider' => 'gemini'])->assertSessionHasErrorsIn('ai', ['key' => 'Paste your Gemini (Google) key.']);

        $this->save($user, ['forget' => '1'])->assertSessionHas('success', 'Your AI key is removed.');
        $this->assertSame(['credits', null], [$user->fresh()->ai_mode, $user->fresh()->ai_key]);
    }

    public function test_the_computers_ai_and_credits_are_saved_and_free_plans_cannot_choose(): void
    {
        Http::fake();
        $user = User::factory()->onPlan('starter')->create();
        $this->save($user, ['mode' => 'local'])->assertSessionHas('success', 'Saved: the AI features use the AI on your computer, and no AI credits.');
        $this->assertSame('local', $user->fresh()->ai_mode);
        $this->save($user, ['mode' => 'credits'])->assertSessionHas('success');
        $this->assertSame('credits', $user->fresh()->ai_mode);
        $this->save($user, ['mode' => 'everything'])->assertSessionHasErrorsIn('ai', ['mode']);

        $free = User::factory()->create();
        $this->save($free, ['mode' => 'local'])->assertSessionHas('error', 'The AI features come with a paid plan.');
        $this->assertNull($free->fresh()->ai_mode);
    }
}
