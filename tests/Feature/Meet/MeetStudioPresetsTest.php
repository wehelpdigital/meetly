<?php

namespace Tests\Feature\Meet;

use App\Models\MeetStudioPreset;
use App\Models\User;
use App\Services\Meet\MeetScenes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The Studio's presets (/meet/studio-presets): an account saves a whole
 * Studio setup (every scene with its own look) and loads it into any of its
 * rooms. Only the owner sees or deletes a preset; presets are checked (one
 * object with a list of scenes of known source types, a size and count cap).
 */
class MeetStudioPresetsTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array<string, mixed>
     */
    private function preset(): array
    {
        return [
            'v' => 1,
            'live' => 1,
            'scenes' => [
                ['n' => 'Intro', 'items' => [['id' => 'card', 't' => 'card', 'x' => 0, 'y' => 0, 'w' => 1, 'h' => 1]], 'st' => ['backdrop' => 'brand', 'banner' => ['text' => 'Welcome', 'mode' => 'bar']]],
                ['n' => 'Panel', 'items' => [['id' => 'p1', 't' => 'cam', 'who' => 'slot:1', 'x' => 0.02, 'y' => 0.04, 'w' => 0.47, 'h' => 0.9]], 'st' => ['layout' => 'free', 'backdrop' => 'img', 'bgImg' => ['src' => 'https://meetly.test/media/asset?p=bg.jpg', 'mid' => 7]], 'tin' => 'b1', 'af' => ['on' => 1, 'name' => 0]],
            ],
            'sponsors' => [['id' => 'sp1', 'n' => 'Acme', 'mid' => 9, 'src' => 'https://meetly.test/media/asset?p=acme.png']],
            'bumpers' => [['id' => 'b1', 'n' => 'Break', 'mid' => 11, 'src' => 'https://meetly.test/media/asset?p=break.mp4', 'd' => 5, 'c' => 2.5]],
            'bump' => 'b1',
        ];
    }

    public function test_guests_cannot_use_presets(): void
    {
        $this->getJson(route('meet.presets.index'))->assertUnauthorized();
        $this->postJson(route('meet.presets.store'), ['name' => 'X', 'preset' => $this->preset()])->assertUnauthorized();
    }

    public function test_an_owner_saves_lists_and_deletes_a_preset(): void
    {
        $user = User::factory()->create();

        $saved = $this->actingAs($user)->postJson(route('meet.presets.store'), ['name' => '  Weekly show  ', 'preset' => $this->preset()])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.name', 'Weekly show')
            ->assertJsonPath('data.scenes', 2)
            ->assertJsonPath('data.preset.scenes.1.st.bgImg.mid', 7)
            ->assertJsonPath('data.preset.scenes.1.tin', 'b1')
            ->assertJsonPath('data.preset.scenes.1.af.on', 1)
            ->assertJsonPath('data.preset.scenes.1.af.name', 0)
            ->assertJsonPath('data.preset.bumpers.0.mid', 11)
            ->assertJsonPath('data.preset.bump', 'b1')
            ->json('data');
        $this->assertDatabaseHas('meet_studio_presets', ['id' => $saved['id'], 'usersId' => $user->id, 'name' => 'Weekly show']);

        $this->actingAs($user)->getJson(route('meet.presets.index'))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $saved['id'])
            ->assertJsonPath('data.0.preset.scenes.0.items.0.t', 'card');

        $this->actingAs($user)->deleteJson(route('meet.presets.destroy', $saved['id']))->assertOk();
        $this->assertDatabaseMissing('meet_studio_presets', ['id' => $saved['id']]);
    }

    public function test_saving_under_the_same_name_replaces_the_preset(): void
    {
        $user = User::factory()->create();
        $first = $this->actingAs($user)->postJson(route('meet.presets.store'), ['name' => 'Show', 'preset' => $this->preset()])->assertOk()->json('data.id');

        $changed = $this->preset();
        array_pop($changed['scenes']);
        $this->actingAs($user)->postJson(route('meet.presets.store'), ['name' => 'Show', 'preset' => $changed])
            ->assertOk()
            ->assertJsonPath('data.id', $first)
            ->assertJsonPath('data.scenes', 1);
        $this->assertSame(1, MeetStudioPreset::forUser($user->id)->count());
    }

    public function test_another_accounts_preset_is_not_found(): void
    {
        $theirs = MeetStudioPreset::factory()->create();
        $me = User::factory()->create();

        $this->actingAs($me)->getJson(route('meet.presets.index'))->assertOk()->assertJsonCount(0, 'data');
        $this->actingAs($me)->deleteJson(route('meet.presets.destroy', $theirs->id))->assertNotFound();
        $this->assertDatabaseHas('meet_studio_presets', ['id' => $theirs->id]);
    }

    public function test_a_preset_needs_a_name_and_valid_scenes(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->postJson(route('meet.presets.store'), ['name' => '', 'preset' => $this->preset()])
            ->assertStatus(422)->assertJsonPath('message', 'Give the preset a name.');
        $this->actingAs($user)->postJson(route('meet.presets.store'), ['name' => 'List', 'preset' => [1, 2, 3]])
            ->assertStatus(422);
        $this->actingAs($user)->postJson(route('meet.presets.store'), ['name' => 'Empty', 'preset' => ['v' => 1, 'scenes' => []]])
            ->assertStatus(422)->assertJsonPath('message', 'A preset has a list of scenes.');
        $this->actingAs($user)->postJson(route('meet.presets.store'), ['name' => 'Odd', 'preset' => ['scenes' => [['n' => 'Odd', 'items' => [['t' => 'hologram']]]]]])
            ->assertStatus(422)->assertJsonPath('message', 'A scene has a source of an unknown type.');

        $crowded = ['scenes' => array_fill(0, MeetScenes::MAX_SCENES + 1, ['n' => 'S', 'items' => []])];
        $this->actingAs($user)->postJson(route('meet.presets.store'), ['name' => 'Crowded', 'preset' => $crowded])->assertStatus(422);

        $huge = ['scenes' => [['n' => 'Huge', 'items' => [['t' => 'text', 'tx' => str_repeat('a', MeetScenes::PRESET_MAX_BYTES)]]]]];
        $this->actingAs($user)->postJson(route('meet.presets.store'), ['name' => 'Huge', 'preset' => $huge])->assertStatus(413);

        $this->assertDatabaseCount('meet_studio_presets', 0);
    }

    public function test_an_account_keeps_a_limited_number_of_presets(): void
    {
        $user = User::factory()->create();
        MeetStudioPreset::factory()->count(MeetStudioPreset::MAX_PER_ACCOUNT)->create(['usersId' => $user->id]);

        $this->actingAs($user)->postJson(route('meet.presets.store'), ['name' => 'One more', 'preset' => $this->preset()])
            ->assertStatus(409);
        $this->assertSame(MeetStudioPreset::MAX_PER_ACCOUNT, MeetStudioPreset::forUser($user->id)->count());
    }
}
