<?php

namespace Tests\Feature\Recordings;

use App\Models\User;
use App\Services\Meet\MeetEdit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * "Edit a copy": the editor page, and its autosaved draft (MeetEdit v3:
 * pieces, mutes, blurs; layers and effects on the copy) checked on the server.
 */
class RecordingEditTest extends TestCase
{
    use MakesRecordings;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeMediaDisk();
        $this->withoutAiKeys();
    }

    public function test_the_editor_page_opens_for_the_owner(): void
    {
        $user = User::factory()->create();
        $rec = $this->makeRecording($user, ['title' => 'Workshop day 2']);

        $this->actingAs($user)->get(route('recordings.edit', ['id' => $rec->id]))
            ->assertOk()
            ->assertSee('Workshop day 2')
            ->assertSee('meet-recording-edit.js', false)
            ->assertSee('best on a bigger screen', false);
    }

    public function test_a_draft_is_saved_and_tidied(): void
    {
        $user = User::factory()->create();
        $rec = $this->makeRecording($user);

        $res = $this->actingAs($user)->postJson(route('recordings.edit.save', ['id' => $rec->id]), ['edit' => [
            'v' => 2,
            // the second half first, then the start (pieces moved); 30-60 s cut out
            'pieces' => [['id' => 'p2', 's' => 60, 'e' => 120], ['id' => 'p1', 's' => 0, 'e' => 30.1234]],
            'mutes' => [['s' => 5, 'e' => 8], ['s' => 7, 'e' => 10]],
            'blurs' => [['id' => 'b1', 's' => 2, 'e' => 20, 'x' => 0.1, 'y' => 0.1, 'w' => 0.3, 'h' => 0.2, 'style' => 'pixelate', 'strength' => 0.6, 'label' => 'Face']],
        ]])->assertOk()->assertJsonPath('success', true);

        $edit = $res->json('data.edit');
        $this->assertSame([60, 0], array_map(fn ($p) => (int) $p['s'], $edit['pieces']));
        $this->assertCount(1, $edit['mutes']);
        $this->assertEquals(10, $edit['mutes'][0]['e']);
        $this->assertSame('pixelate', $edit['blurs'][0]['style']);
        $this->assertEqualsWithDelta(29.877, $edit['cuts'][0]['e'] - $edit['cuts'][0]['s'], 0.01);
        $this->assertEqualsWithDelta(90.12, $res->json('data.keptSec'), 0.01);

        // the draft comes back with the recording
        $this->actingAs($user)->getJson(route('recordings.data', ['id' => $rec->id]))
            ->assertOk()
            ->assertJsonPath('data.edit.blurs.0.label', 'Face');
    }

    public function test_a_draft_sent_as_form_data_by_a_closing_tab(): void
    {
        $user = User::factory()->create();
        $rec = $this->makeRecording($user);

        $this->actingAs($user)->post(route('recordings.edit.save', ['id' => $rec->id]), [
            'edit' => json_encode(['v' => 2, 'pieces' => [['id' => 'a', 's' => 0, 'e' => 50]], 'mutes' => [], 'blurs' => []]),
        ])->assertOk();

        $this->assertSame(50, (int) json_decode($rec->fresh()->edit, true)['pieces'][0]['e']);
    }

    public function test_bad_drafts_are_refused_with_a_message(): void
    {
        $user = User::factory()->create();
        $rec = $this->makeRecording($user);
        $save = fn (mixed $edit) => $this->actingAs($user)->postJson(route('recordings.edit.save', ['id' => $rec->id]), ['edit' => $edit]);

        $save('not json at all')->assertStatus(422)->assertJsonPath('success', false);
        // a piece past the end of the recording
        $save(['v' => 2, 'pieces' => [['id' => 'a', 's' => 0, 'e' => 500]], 'mutes' => [], 'blurs' => []])->assertStatus(422);
        // nothing kept
        $save(['v' => 2, 'pieces' => [], 'cuts' => [['s' => 0, 'e' => 120]], 'mutes' => [], 'blurs' => []])->assertStatus(422);
        // a box off the picture
        $save(['v' => 2, 'pieces' => [['id' => 'a', 's' => 0, 'e' => 60]], 'mutes' => [], 'blurs' => [['id' => 'b', 's' => 1, 'e' => 5, 'x' => 0.9, 'y' => 0.1, 'w' => 0.5, 'h' => 0.2, 'style' => 'blur', 'strength' => 0.5]]])
            ->assertStatus(422);
        // a blur style that does not exist
        $save(['v' => 2, 'pieces' => [['id' => 'a', 's' => 0, 'e' => 60]], 'mutes' => [], 'blurs' => [['id' => 'b', 's' => 1, 'e' => 5, 'x' => 0.1, 'y' => 0.1, 'w' => 0.2, 'h' => 0.2, 'style' => 'sparkles', 'strength' => 0.5]]])
            ->assertStatus(422);
        // too many items
        $save(['v' => 2, 'pieces' => [['id' => 'a', 's' => 0, 'e' => 60]], 'mutes' => array_fill(0, 501, ['s' => 1, 'e' => 2]), 'blurs' => []])->assertStatus(422);

        $this->assertNull($rec->fresh()->edit);
    }

    public function test_the_editor_page_has_layers_effects_and_the_library_picker(): void
    {
        $user = User::factory()->create();
        $rec = $this->makeRecording($user);

        $this->actingAs($user)->get(route('recordings.edit', ['id' => $rec->id]))
            ->assertOk()
            ->assertSee('id="reLayers"', false)
            ->assertSee('id="reEffects"', false)
            ->assertSee('id="reLibModal"', false)
            ->assertSee(str_replace('/', '\/', route('meet.library')), false);
    }

    public function test_a_version_3_draft_keeps_its_layers_and_effects_tidied(): void
    {
        $user = User::factory()->create();
        $rec = $this->makeRecording($user);
        $logo = $this->makeMedia($user, ['kind' => 'image', 'mime' => 'image/png', 'source' => 'brand']);
        $clip = $this->makeMedia($user, ['source' => 'upload', 'durationMs' => 20000]);

        $res = $this->actingAs($user)->postJson(route('recordings.edit.save', ['id' => $rec->id]), ['edit' => [
            'version' => 3,
            'pieces' => [['id' => 'p1', 's' => 0, 'e' => 120]],
            'overlays' => [
                // a logo for the whole copy (its times are dropped), locked
                ['id' => 'logo', 'kind' => 'image', 'mediaId' => $logo->id, 'all' => true, 's' => 3, 'e' => 9, 'x' => 0.8, 'y' => 0.04, 'w' => 0.16, 'h' => 0.12, 'opacity' => 0.9, 'locked' => true, 'name' => '  Brand   logo '],
                // picture in picture with its sound, 10-30 s of the copy
                ['id' => 'pip', 'kind' => 'video', 'mediaId' => (string) $clip->id, 's' => 10, 'e' => 30, 'x' => 0.6, 'y' => 0.6, 'w' => 0.35, 'h' => 0.35, 'radius' => 0.1, 'fadeIn' => 0.5, 'from' => 2.25, 'sound' => true, 'volume' => 0.4, 'loop' => '1', 'len' => 20],
                // a title on top; the same id twice gets a new one
                ['id' => 'pip', 'kind' => 'text', 'text' => "  Launch   day\r\nQ1 plan ", 's' => 0, 'e' => 5, 'x' => 0.1, 'y' => 0.7, 'w' => 0.8, 'h' => 0.2, 'color' => '#FFCC00', 'bg' => '#000000', 'bold' => true, 'font' => 'serif', 'size' => 0.08, 'hidden' => true],
            ],
            'effects' => [
                ['id' => 'look1', 'kind' => 'look', 'preset' => 'vintage', 'amount' => 0.75, 'brightness' => 1.1, 'all' => true],
                ['kind' => 'vignette', 's' => 20, 'e' => 40, 'amount' => 0.6],
                ['id' => 'fin', 'kind' => 'fade', 'at' => 'out', 'dur' => 2, 'color' => 'white'],
            ],
        ]])->assertOk()->assertJsonPath('success', true);

        $edit = $res->json('data.edit');
        $this->assertSame(3, $edit['version']);
        [$image, $video, $text] = $edit['overlays'];

        // the layers keep their order (the last is on top)
        $this->assertSame(['image', 'video', 'text'], array_column($edit['overlays'], 'kind'));
        $this->assertTrue($image['all']);
        $this->assertArrayNotHasKey('s', $image);
        $this->assertSame('contain', $image['fit']);
        $this->assertSame('Brand logo', $image['name']);
        $this->assertTrue($image['locked']);
        $this->assertEquals(0.9, $image['opacity']);

        $this->assertSame($clip->id, $video['mediaId']);
        $this->assertSame('cover', $video['fit']);
        $this->assertEquals([10, 30], [$video['s'], $video['e']]);
        $this->assertEquals(2.25, $video['from']);
        $this->assertTrue($video['sound']);
        $this->assertTrue($video['loop']);
        $this->assertEquals(0.4, $video['volume']);
        $this->assertEquals(0, $video['fadeOut']);

        $this->assertNotSame('pip', $text['id']);
        $this->assertSame("Launch day\nQ1 plan", $text['text']);
        $this->assertSame('#ffcc00', $text['color']);
        $this->assertSame('serif', $text['font']);
        $this->assertSame('center', $text['align']);
        $this->assertTrue($text['hidden']);

        [$look, $vignette, $fade] = $edit['effects'];
        $this->assertSame('vintage', $look['preset']);
        $this->assertEquals(1.1, $look['brightness']);
        $this->assertEquals(1, $look['saturation']);
        $this->assertEquals(0.5, $vignette['size']);
        $this->assertNotEmpty($vignette['id']);
        $this->assertSame('out', $fade['at']);
        $this->assertEquals(2, $fade['dur']);
        $this->assertArrayNotHasKey('s', $fade);

        // the draft comes back with the recording
        $this->actingAs($user)->getJson(route('recordings.data', ['id' => $rec->id]))
            ->assertOk()
            ->assertJsonPath('data.edit.overlays.1.mediaId', $clip->id)
            ->assertJsonPath('data.edit.effects.2.color', 'white');
    }

    public function test_an_older_draft_reads_with_no_layers_or_effects(): void
    {
        $user = User::factory()->create();
        $rec = $this->makeRecording($user, ['edit' => json_encode(['version' => 2, 'pieces' => [['id' => 'p1', 's' => 0, 'e' => 60]], 'cuts' => [], 'mutes' => [], 'blurs' => []])]);

        $this->actingAs($user)->getJson(route('recordings.data', ['id' => $rec->id]))
            ->assertOk()
            ->assertJsonPath('data.edit.pieces.0.e', 60)
            ->assertJsonPath('data.edit.overlays', [])
            ->assertJsonPath('data.edit.effects', []);
    }

    public function test_bad_layers_and_effects_are_refused_with_a_message(): void
    {
        $user = User::factory()->create();
        $rec = $this->makeRecording($user);
        $pieces = [['id' => 'a', 's' => 0, 'e' => 60]];
        $save = fn (array $overlays, array $effects = []) => $this->actingAs($user)->postJson(route('recordings.edit.save', ['id' => $rec->id]), ['edit' => ['version' => 3, 'pieces' => $pieces, 'overlays' => $overlays, 'effects' => $effects]]);
        $box = ['all' => true, 'x' => 0.1, 'y' => 0.1, 'w' => 0.2, 'h' => 0.2];
        $text = $box + ['kind' => 'text', 'text' => 'Hello'];

        $save([$box + ['kind' => 'sticker']])->assertStatus(422)->assertJsonPath('message', 'Layer 1 has to be a picture, a video or a text.');
        $save([$box + ['kind' => 'image']])->assertStatus(422)->assertJsonPath('message', 'Layer 1 has no picture from your library.');
        $save([$box + ['kind' => 'video', 'mediaId' => 'abc']])->assertStatus(422);
        $save([['kind' => 'text', 'text' => 'Hi', 'all' => true]])->assertStatus(422)->assertJsonPath('message', 'Layer 1 has no place on the picture.');
        $save([array_merge($text, ['x' => 0.9, 'w' => 0.5])])->assertStatus(422)->assertJsonPath('message', 'Layer 1\'s box goes off the picture.');
        $save([array_merge($text, ['text' => "  \n "])])->assertStatus(422);
        $save([array_merge($text, ['text' => str_repeat('a', 301)])])->assertStatus(422);
        $save([array_merge($text, ['color' => 'red'])])->assertStatus(422)->assertJsonPath('message', 'Layer 1\'s colour has to be a colour like #ffffff.');
        $save([array_merge($text, ['opacity' => 2])])->assertStatus(422);
        $save([array_merge($text, ['fadeIn' => 30])])->assertStatus(422);
        $save([array_merge($text, ['font' => 'Comic Sans'])])->assertStatus(422);
        // times are on the copy, which is never longer than the recording
        $save([array_merge($text, ['all' => false, 's' => 10, 'e' => 500])])->assertStatus(422);
        // too many layers, too many videos at once
        $save(array_fill(0, 51, $text))->assertStatus(422);
        $save(array_fill(0, 7, $box + ['kind' => 'video', 'mediaId' => 5]))->assertStatus(422)
            ->assertJsonPath('message', 'A copy can have at most 6 video layers (7 were sent). Remove some.');

        $save([], [['kind' => 'sparkles', 'all' => true]])->assertStatus(422);
        $save([], [['kind' => 'look', 'preset' => 'neon', 'all' => true]])->assertStatus(422);
        $save([], [['kind' => 'look', 'all' => true, 'contrast' => 3]])->assertStatus(422);
        $save([], [['kind' => 'vignette']])->assertStatus(422)->assertJsonPath('message', 'Effect 1 needs a start and an end.');
        $save([], [['kind' => 'fade', 'at' => 'middle']])->assertStatus(422);
        $save([], [['kind' => 'fade', 'at' => 'in', 'dur' => 60]])->assertStatus(422);
        $save([], [['kind' => 'fade', 'at' => 'in', 'color' => 'pink']])->assertStatus(422);
        $save([], array_fill(0, 51, ['kind' => 'fade', 'at' => 'in']))->assertStatus(422);

        $this->assertNull($rec->fresh()->edit);
    }

    public function test_a_copy_made_with_layers_keeps_the_share_page_times(): void
    {
        $user = User::factory()->create();
        $rec = $this->makeRecording($user);
        $copy = $this->makeMedia($user, ['source' => 'edit', 'durationMs' => 60000]);
        $pieces = [['id' => 'b', 's' => 60, 'e' => 90], ['id' => 'a', 's' => 0, 'e' => 30]];

        $this->actingAs($user)->postJson(route('recordings.action', ['id' => $rec->id]), [
            'action' => 'edited',
            'mediaId' => $copy->id,
            'edit' => [
                'version' => 3,
                'pieces' => $pieces,
                'overlays' => [['kind' => 'text', 'text' => 'Chapter two', 's' => 30, 'e' => 35, 'x' => 0.1, 'y' => 0.1, 'w' => 0.5, 'h' => 0.2]],
                'effects' => [['kind' => 'fade', 'at' => 'in', 'dur' => 1]],
            ],
        ])->assertOk()->assertJsonPath('data.editedMedia.id', $copy->id);

        // the share page moves times through the pieces only: layers and effects do not change the copy's length
        $kept = MeetEdit::piecesOf($rec->fresh(), $copy->fresh());
        $this->assertSame([60, 0], array_map(fn ($p) => (int) $p['s'], $kept));
        $this->assertEquals(30.0, MeetEdit::mapTime(0, $kept));
        $this->assertEquals(5.0, MeetEdit::mapTime(65, $kept));
        $this->assertSame('Chapter two', json_decode($rec->fresh()->edit, true)['overlays'][0]['text']);
    }

    public function test_someone_elses_draft_cannot_be_saved(): void
    {
        $rec = $this->makeRecording(User::factory()->create());

        $this->actingAs(User::factory()->create())->postJson(route('recordings.edit.save', ['id' => $rec->id]), ['edit' => ['v' => 2, 'pieces' => [['id' => 'a', 's' => 0, 'e' => 60]]]])
            ->assertNotFound();
        $this->assertNull($rec->fresh()->edit);
    }
}
