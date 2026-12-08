<?php

namespace Tests\Feature\Meet;

use App\Models\MeetSceneTemplate;
use App\Models\User;
use App\Services\Meet\MeetScenes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The Studio's scene templates (/meet/scene-templates): an account saves a
 * scene from one room and reuses it in its others. Only the owner sees,
 * changes or deletes a template; scenes are checked (one object, known
 * source types, a size and count cap).
 */
class MeetSceneTemplatesTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array<string, mixed>
     */
    private function scene(string $name = 'Interview'): array
    {
        return [
            'n' => $name,
            'items' => [
                ['id' => 'people', 't' => 'people', 'x' => 0, 'y' => 0, 'w' => 0.7, 'h' => 1],
                ['id' => 'logo', 't' => 'img', 'x' => 0.86, 'y' => 0.04, 'w' => 0.1, 'h' => 0.1, 'src' => 'https://meetly.test/media/asset?p=logo.png', 'mid' => 12],
                ['id' => 'title', 't' => 'text', 'x' => 0.72, 'y' => 0.4, 'w' => 0.26, 'h' => 0.2, 'tx' => 'Live Q&A', 's' => 0.06, 'c' => '#ffffff', 'crop' => [0, 0, 0, 0]],
            ],
        ];
    }

    public function test_guests_cannot_use_templates(): void
    {
        $this->getJson(route('meet.templates.index'))->assertUnauthorized();
        $this->postJson(route('meet.templates.store'), ['name' => 'X', 'scene' => $this->scene()])->assertUnauthorized();
    }

    public function test_an_owner_saves_lists_renames_and_deletes_a_template(): void
    {
        $user = User::factory()->create();

        $saved = $this->actingAs($user)->postJson(route('meet.templates.store'), ['name' => '  Interview  ', 'scene' => $this->scene()])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.name', 'Interview')
            ->assertJsonPath('data.scene.items.1.mid', 12)
            ->json('data');
        $this->assertDatabaseHas('meet_scene_templates', ['id' => $saved['id'], 'usersId' => $user->id, 'name' => 'Interview']);

        $this->actingAs($user)->getJson(route('meet.templates.index'))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $saved['id'])
            ->assertJsonPath('data.0.scene.items.0.t', 'people');

        $changed = $this->scene('Panel');
        $changed['items'][] = ['id' => 'bar', 't' => 'banner', 'x' => 0, 'y' => 0.9, 'w' => 1, 'h' => 0.1];
        $this->actingAs($user)->putJson(route('meet.templates.update', $saved['id']), ['name' => 'Panel', 'scene' => $changed])
            ->assertOk()
            ->assertJsonPath('data.name', 'Panel')
            ->assertJsonCount(4, 'data.scene.items');

        $this->actingAs($user)->deleteJson(route('meet.templates.destroy', $saved['id']))->assertOk();
        $this->assertDatabaseMissing('meet_scene_templates', ['id' => $saved['id']]);
    }

    public function test_another_accounts_template_is_not_found(): void
    {
        $theirs = MeetSceneTemplate::factory()->create();
        $me = User::factory()->create();

        $this->actingAs($me)->getJson(route('meet.templates.index'))->assertOk()->assertJsonCount(0, 'data');
        $this->actingAs($me)->putJson(route('meet.templates.update', $theirs->id), ['name' => 'Mine now'])->assertNotFound();
        $this->actingAs($me)->deleteJson(route('meet.templates.destroy', $theirs->id))->assertNotFound();
        $this->assertDatabaseHas('meet_scene_templates', ['id' => $theirs->id, 'name' => $theirs->name]);
    }

    public function test_a_template_needs_a_name_and_a_valid_scene(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->postJson(route('meet.templates.store'), ['name' => '', 'scene' => $this->scene()])
            ->assertStatus(422)->assertJsonPath('message', 'Give the template a name.');
        $this->actingAs($user)->postJson(route('meet.templates.store'), ['name' => 'List', 'scene' => [1, 2, 3]])
            ->assertStatus(422)->assertJsonPath('success', false);
        $this->actingAs($user)->postJson(route('meet.templates.store'), ['name' => 'No items', 'scene' => ['n' => 'Empty']])
            ->assertStatus(422);
        $this->actingAs($user)->postJson(route('meet.templates.store'), ['name' => 'Odd', 'scene' => ['n' => 'Odd', 'items' => [['t' => 'hologram']]]])
            ->assertStatus(422)->assertJsonPath('message', 'A scene has a source of an unknown type.');

        $many = ['n' => 'Crowded', 'items' => array_fill(0, MeetScenes::MAX_ITEMS + 1, ['t' => 'color', 'c' => '#000000'])];
        $this->actingAs($user)->postJson(route('meet.templates.store'), ['name' => 'Crowded', 'scene' => $many])->assertStatus(422);

        $huge = ['n' => 'Huge', 'items' => [['t' => 'text', 'tx' => str_repeat('a', MeetScenes::TEMPLATE_MAX_BYTES)]]];
        $this->actingAs($user)->postJson(route('meet.templates.store'), ['name' => 'Huge', 'scene' => $huge])->assertStatus(413);

        $this->assertDatabaseCount('meet_scene_templates', 0);
    }

    public function test_an_account_keeps_a_limited_number_of_templates(): void
    {
        $user = User::factory()->create();
        MeetSceneTemplate::factory()->count(MeetSceneTemplate::MAX_PER_ACCOUNT)->create(['usersId' => $user->id]);

        $this->actingAs($user)->postJson(route('meet.templates.store'), ['name' => 'One more', 'scene' => $this->scene()])
            ->assertStatus(409);
        $this->assertSame(MeetSceneTemplate::MAX_PER_ACCOUNT, MeetSceneTemplate::forUser($user->id)->count());
    }
}
