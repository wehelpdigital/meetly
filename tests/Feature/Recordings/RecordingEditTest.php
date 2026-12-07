<?php

namespace Tests\Feature\Recordings;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * "Edit a copy": the editor page, and its autosaved draft (MeetEdit v2:
 * pieces, mutes, blurs) checked on the server.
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

    public function test_someone_elses_draft_cannot_be_saved(): void
    {
        $rec = $this->makeRecording(User::factory()->create());

        $this->actingAs(User::factory()->create())->postJson(route('recordings.edit.save', ['id' => $rec->id]), ['edit' => ['v' => 2, 'pieces' => [['id' => 'a', 's' => 0, 'e' => 60]]]])
            ->assertNotFound();
        $this->assertNull($rec->fresh()->edit);
    }
}
