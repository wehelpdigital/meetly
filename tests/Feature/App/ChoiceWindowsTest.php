<?php

namespace Tests\Feature\App;

use App\Models\Deck;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Meet\MakesMeetings;
use Tests\TestCase;

/** Every dropdown and menu opens as a window of its choices (meet-choices.js, the app's modals). */
class ChoiceWindowsTest extends TestCase
{
    use MakesMeetings;
    use RefreshDatabase;

    private const SCRIPT = 'meet-app/js/meet-choices.js';

    public function test_every_kind_of_page_opens_its_dropdowns_as_windows(): void
    {
        Http::fake();
        foreach ([route('home'), route('contact'), route('login')] as $page) {
            $this->get($page)->assertOk()->assertSee(self::SCRIPT, false);
        }

        $owner = User::factory()->onPlan('starter')->create();
        $room = $this->meetRoom($owner);
        $deck = Deck::factory()->for($owner)->create();
        $pages = [route('dashboard'), route('room', $room->code), route('decks.edit', [$deck->id, 'frame' => 1]), route('editor', ['frame' => 1])];
        foreach ($pages as $page) {
            $this->actingAs($owner)->get($page)->assertOk()->assertSee(self::SCRIPT, false);
        }
    }

    public function test_the_account_menu_and_the_websites_phone_menu_open_as_windows(): void
    {
        Http::fake();
        $this->get(route('home'))->assertOk()
            ->assertSee("\$dispatch('open-modal', 'site-menu')", false)
            ->assertDontSee('id="mobile-nav"', false);

        $this->actingAs(User::factory()->create())->get(route('dashboard'))->assertOk()
            ->assertSee("\$dispatch('open-modal', 'account-menu')", false)
            ->assertSee('Your account')
            ->assertDontSee('role="menu"', false);
    }

    public function test_the_account_menu_on_a_phone_reaches_the_tools_the_bottom_bar_leaves_out(): void
    {
        Http::fake();
        $html = $this->actingAs(User::factory()->onPlan('starter')->create())->get(route('dashboard'))->assertOk()->getContent();

        $this->assertSame(1, preg_match('#<nav class="grid gap-0\.5" aria-label="Account">(.*?)</nav>#s', $html, $menu));
        foreach (['editor', 'converter', 'sounds.editor', 'products.index', 'decks.index', 'certificates.index'] as $tool) {
            $this->assertStringContainsString('href="'.route($tool).'"', $menu[1], $tool.' is missing from the phone menu');
        }
    }
}
