<?php

namespace Tests\Feature\Meet;

use App\Models\User;
use App\Services\Meet\MeetRooms;
use App\Services\Meet\MeetScenes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The room's stage (/api/meet/v1/scene) with the Studio's scenes: hosts
 * save it, guests can't; a stage with named scenes is checked (count,
 * sources, size), an old flat stage still saves; the version follows the
 * one the host's browser already sent everyone, never going backwards; the
 * poll hands the stage to the others with objects kept as objects.
 */
class MeetSceneApiTest extends TestCase
{
    use MakesMeetings;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        MeetRooms::flush();
    }

    /**
     * A stage with two scenes, as the Studio sends it.
     *
     * @return array<string, mixed>
     */
    private function stage(): array
    {
        return [
            'layout' => 'auto',
            'lower' => (object) [],
            'scenes' => [
                ['id' => 'main', 'n' => 'Main', 'items' => [['id' => 'people', 't' => 'people', 'x' => 0, 'y' => 0, 'w' => 1, 'h' => 1]]],
                ['id' => 's2', 'n' => 'Interview', 'items' => [
                    ['id' => 'a', 't' => 'cam', 'who' => 'speaker', 'x' => 0, 'y' => 0, 'w' => 0.5, 'h' => 1],
                    ['id' => 'b', 't' => 'text', 'tx' => 'Hello', 'x' => 0.55, 'y' => 0.4, 'w' => 0.4, 'h' => 0.2],
                ]],
            ],
            'live' => 's2',
            'tr' => ['f' => 'main', 'k' => 'fade', 'at' => 12.5, 'd' => 0.6],
        ];
    }

    public function test_a_host_saves_named_scenes_and_the_others_get_them(): void
    {
        $room = $this->meetRoom(User::factory()->create());
        $host = $this->joinAsHost($room);
        $guest = $this->joinAsGuest($room, 'Ben');

        $this->postJson(route('meet-api.scene'), ['scene' => $this->stage()], $this->peerHeaders($host))
            ->assertOk()->assertJsonPath('data.sceneVersion', 1);

        $this->poll($guest, ['sv' => 0])->assertOk()
            ->assertJsonPath('data.sceneVersion', 1)
            ->assertJsonPath('data.scene.live', 's2')
            ->assertJsonPath('data.scene.scenes.1.items.0.who', 'speaker')
            ->assertJsonPath('data.scene.tr.k', 'fade');
        $this->assertStringContainsString('"lower":{}', (string) $room->fresh()->scene, 'An empty object stays an object.');
    }

    public function test_only_hosts_change_the_stage(): void
    {
        $room = $this->meetRoom(User::factory()->create());
        $this->joinAsHost($room);
        $guest = $this->joinAsGuest($room, 'Ben');

        $this->postJson(route('meet-api.scene'), ['scene' => $this->stage()], $this->peerHeaders($guest))->assertForbidden();
        $this->assertNull($room->fresh()->scene);
    }

    public function test_an_old_flat_stage_still_saves(): void
    {
        $room = $this->meetRoom(User::factory()->create());
        $host = $this->joinAsHost($room);

        $this->postJson(route('meet-api.scene'), ['scene' => ['layout' => 'grid', 'banner' => ['text' => 'Hi', 'mode' => 'bar', 'start' => 1]]], $this->peerHeaders($host))
            ->assertOk()->assertJsonPath('data.sceneVersion', 1);
        $this->assertSame('grid', json_decode((string) $room->fresh()->scene, true)['layout']);
    }

    public function test_the_stage_has_limits(): void
    {
        $room = $this->meetRoom(User::factory()->create());
        $host = $this->joinAsHost($room);
        $headers = $this->peerHeaders($host);

        $tooMany = $this->stage();
        $tooMany['scenes'] = array_fill(0, MeetScenes::MAX_SCENES + 1, ['id' => 'x', 'n' => 'X', 'items' => []]);
        $this->postJson(route('meet-api.scene'), ['scene' => $tooMany], $headers)->assertStatus(422)->assertJsonPath('success', false);

        $crowded = $this->stage();
        $crowded['scenes'][0]['items'] = array_fill(0, MeetScenes::MAX_ITEMS + 1, ['t' => 'color', 'c' => '#000']);
        $this->postJson(route('meet-api.scene'), ['scene' => $crowded], $headers)->assertStatus(422);

        $unknown = $this->stage();
        $unknown['scenes'][0]['items'][] = ['t' => 'hologram'];
        $this->postJson(route('meet-api.scene'), ['scene' => $unknown], $headers)
            ->assertStatus(422)->assertJsonPath('message', 'A scene has a source of an unknown type.');

        $notList = $this->stage();
        $notList['scenes'] = ['a' => ['items' => []]];
        $this->postJson(route('meet-api.scene'), ['scene' => $notList], $headers)->assertStatus(422);

        $huge = $this->stage();
        $huge['scenes'][1]['items'][1]['tx'] = str_repeat('a', MeetScenes::MAX_BYTES);
        $this->postJson(route('meet-api.scene'), ['scene' => $huge], $headers)->assertStatus(413);

        $this->assertNull($room->fresh()->scene, 'Nothing was saved.');
        $this->assertSame(0, (int) $room->fresh()->sceneVersion);
    }

    public function test_a_scene_can_show_someones_phone(): void
    {
        $room = $this->meetRoom(User::factory()->create());
        $host = $this->joinAsHost($room);
        $guest = $this->joinAsGuest($room, 'Ben');
        $stage = $this->stage();
        $stage['scenes'][1]['items'][] = ['id' => 'p', 't' => 'phone', 'who' => $host['peerId'], 'x' => 0.62, 'y' => 0.04, 'w' => 0.34, 'h' => 0.92, 'sh' => 1, 'fr' => 0];

        $this->postJson(route('meet-api.scene'), ['scene' => $stage], $this->peerHeaders($host))->assertOk();

        $this->poll($guest, ['sv' => 0])->assertOk()
            ->assertJsonPath('data.scene.scenes.1.items.2.t', 'phone')
            ->assertJsonPath('data.scene.scenes.1.items.2.who', $host['peerId'])
            ->assertJsonPath('data.scene.scenes.1.items.2.fr', 0);
    }

    public function test_a_scene_can_place_the_comment_on_screen(): void
    {
        $room = $this->meetRoom(User::factory()->create());
        $host = $this->joinAsHost($room);
        $guest = $this->joinAsGuest($room, 'Ben');
        $stage = $this->stage();
        $stage['scenes'][1]['items'][] = ['id' => 'c', 't' => 'comment', 'x' => 0.03, 'y' => 0.66, 'w' => 0.46, 'h' => 0.27];

        $this->postJson(route('meet-api.scene'), ['scene' => $stage], $this->peerHeaders($host))->assertOk();

        $this->poll($guest, ['sv' => 0])->assertOk()
            ->assertJsonPath('data.scene.scenes.1.items.2.t', 'comment')
            ->assertJsonPath('data.scene.scenes.1.items.2.w', 0.46);
    }

    public function test_a_scene_keeps_a_picture_reel_its_play_state_and_its_own_music(): void
    {
        $room = $this->meetRoom(User::factory()->create());
        $host = $this->joinAsHost($room);
        $guest = $this->joinAsGuest($room, 'Ben');
        $stage = $this->stage();
        $pictures = [
            ['mid' => 41, 'src' => 'https://meetly.test/media/public/41/first-comment.png?expires=1&signature=x', 'w' => 1080, 'h' => 420],
            ['mid' => 42, 'src' => 'https://meetly.test/media/public/42/question.png?expires=1&signature=y', 'w' => 1170, 'h' => 2532],
        ];
        $stage['scenes'][1]['items'][] = ['id' => 'r', 't' => 'reel', 'x' => 0, 'y' => 0, 'w' => 1, 'h' => 1, 'pics' => $pictures, 'md' => 'scatter', 'sd' => 812, 'an' => 'rise', 'sec' => 3, 'bk' => 'brand', 'fr' => 'phone', 'hp' => 1, 'pb' => 0, 'ck' => ['a' => 20.5, 'e' => 6.2, 'p' => 6.95, 'f' => 9.4]];
        $stage['scenes'][1]['st'] = ['music' => ['yt' => 'dQw4w9WgXcQ', 'title' => 'YouTube', 'startedAt' => 12.5, 'pausedAt' => 12.5, 'ap' => 1, 'fs' => 1, 's0' => 30, 'volume' => 0.35, 'loop' => true, 'duck' => true]];

        $this->postJson(route('meet-api.scene'), ['scene' => $stage], $this->peerHeaders($host))->assertOk();

        $this->poll($guest, ['sv' => 0])->assertOk()
            ->assertJsonPath('data.scene.scenes.1.items.2.t', 'reel')
            ->assertJsonPath('data.scene.scenes.1.items.2.md', 'scatter')
            ->assertJsonPath('data.scene.scenes.1.items.2.pics.1.mid', 42)
            ->assertJsonPath('data.scene.scenes.1.items.2.hp', 1)
            ->assertJsonPath('data.scene.scenes.1.items.2.ck.p', 6.95)
            ->assertJsonPath('data.scene.scenes.1.st.music.fs', 1)
            ->assertJsonPath('data.scene.scenes.1.st.music.s0', 30);
    }

    public function test_a_stage_keeps_its_bumpers_and_a_switch_that_plays_one(): void
    {
        $room = $this->meetRoom(User::factory()->create());
        $host = $this->joinAsHost($room);
        $guest = $this->joinAsGuest($room, 'Ben');
        $stage = $this->stage();
        $stage['bumpers'] = [['id' => 'b1', 'n' => 'Intro sting', 'src' => 'https://meetly.test/media/public/12/sting.webm?expires=1&signature=x', 'mid' => 12, 'd' => 2.4, 'c' => 0.8, 'snd' => 0]];
        $stage['bump'] = 'b1';
        $stage['scenes'][0]['tin'] = 'b1';
        $stage['tr'] = ['f' => 'main', 'k' => 'bump', 'at' => 12.5, 'd' => 2.4, 'c' => 0.8, 'b' => 'b1', 'fa' => 0];

        $this->postJson(route('meet-api.scene'), ['scene' => $stage], $this->peerHeaders($host))->assertOk();

        $this->poll($guest, ['sv' => 0])->assertOk()
            ->assertJsonPath('data.scene.bumpers.0.mid', 12)
            ->assertJsonPath('data.scene.bumpers.0.c', 0.8)
            ->assertJsonPath('data.scene.bumpers.0.snd', 0)
            ->assertJsonPath('data.scene.bump', 'b1')
            ->assertJsonPath('data.scene.scenes.0.tin', 'b1')
            ->assertJsonPath('data.scene.tr.k', 'bump')
            ->assertJsonPath('data.scene.tr.b', 'b1');
    }

    public function test_a_scene_keeps_its_auto_focus_for_everyone(): void
    {
        $room = $this->meetRoom(User::factory()->create());
        $host = $this->joinAsHost($room);
        $guest = $this->joinAsGuest($room, 'Ben');
        $stage = $this->stage();
        $stage['scenes'][1]['af'] = ['on' => 1, 'area' => 1, 'anim' => 'pop', 'secs' => 6];

        $this->postJson(route('meet-api.scene'), ['scene' => $stage], $this->peerHeaders($host))->assertOk();

        $this->poll($guest, ['sv' => 0])->assertOk()
            ->assertJsonPath('data.scene.scenes.1.af.on', 1)
            ->assertJsonPath('data.scene.scenes.1.af.area', 1)
            ->assertJsonPath('data.scene.scenes.1.af.anim', 'pop')
            ->assertJsonPath('data.scene.scenes.1.af.secs', 6)
            ->assertJsonMissingPath('data.scene.scenes.0.af');
    }

    public function test_the_shadow_under_the_pictures_reaches_everyone(): void
    {
        $room = $this->meetRoom(User::factory()->create());
        $host = $this->joinAsHost($room);
        $guest = $this->joinAsGuest($room, 'Ben');
        $stage = $this->stage();
        $stage['shadow'] = 'subtle';
        $stage['scenes'][0]['st'] = ['shadow' => 'brand'];
        $stage['scenes'][1]['items'][0]['shd'] = 'deep';

        $this->postJson(route('meet-api.scene'), ['scene' => $stage], $this->peerHeaders($host))->assertOk();

        $this->poll($guest, ['sv' => 0])->assertOk()
            ->assertJsonPath('data.scene.shadow', 'subtle')
            ->assertJsonPath('data.scene.scenes.0.st.shadow', 'brand')
            ->assertJsonPath('data.scene.scenes.1.items.0.shd', 'deep');
    }

    public function test_a_bigger_stage_than_before_fits(): void
    {
        $room = $this->meetRoom(User::factory()->create());
        $host = $this->joinAsHost($room);
        $stage = $this->stage();
        $stage['scenes'][1]['items'][1]['tx'] = str_repeat('a', 100000);

        $this->postJson(route('meet-api.scene'), ['scene' => $stage], $this->peerHeaders($host))->assertOk();
        $this->assertGreaterThan(65536, strlen((string) $room->fresh()->scene));
    }

    public function test_the_version_follows_the_hosts_browser_and_never_goes_back(): void
    {
        $room = $this->meetRoom(User::factory()->create());
        $host = $this->joinAsHost($room);
        $headers = $this->peerHeaders($host);

        $this->postJson(route('meet-api.scene'), ['scene' => $this->stage(), 'v' => 5], $headers)->assertOk()->assertJsonPath('data.sceneVersion', 5);
        $this->postJson(route('meet-api.scene'), ['scene' => $this->stage(), 'v' => 3], $headers)->assertOk()->assertJsonPath('data.sceneVersion', 6);
        $this->postJson(route('meet-api.scene'), ['scene' => $this->stage()], $headers)->assertOk()->assertJsonPath('data.sceneVersion', 7);
        $this->postJson(route('meet-api.scene'), ['scene' => $this->stage(), 'v' => 99999999], $headers)->assertOk()->assertJsonPath('data.sceneVersion', 10007);
        $this->assertSame(10007, (int) $room->fresh()->sceneVersion);
    }
}
