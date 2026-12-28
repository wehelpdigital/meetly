<?php

namespace Tests\Feature\Recordings;

use App\Models\MeetMedia;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The sound editor (/sound-editor): it edits sounds in the browser, so the page only carries what the
 * editor needs; "Save to My sounds" goes through the library's upload as source "sound", and the
 * meeting room's Studio lists those sounds for its sound board.
 */
class SoundEditorTest extends TestCase
{
    use MakesRecordings, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeMediaDisk();
    }

    public function test_guests_are_sent_to_log_in(): void
    {
        $this->get(route('sounds.editor'))->assertRedirect(route('login'));
        $this->getJson(route('sounds.list'))->assertUnauthorized();
    }

    public function test_the_app_page_holds_the_editor_in_a_frame_with_the_side_menu(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get(route('sounds.editor'))
            ->assertOk()
            ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
            ->assertSee('data-editor-frame', false)
            ->assertSee(route('sounds.editor', ['frame' => 1]), false)
            ->assertSee('Sound editor');
    }

    public function test_the_editor_opens_on_the_free_plan_with_its_scripts_in_order(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get(route('sounds.editor', ['frame' => 1]))
            ->assertOk()
            ->assertHeader('Content-Security-Policy', "frame-ancestors 'self'")
            ->assertSee('studio-app/css/sound-editor.css', false)
            ->assertSee('meet-app/js/meet-choices.js', false)
            ->assertSeeInOrder(['studio-app/js/studio-core.js', 'meet-app/js/meet-sfx.js', 'studio-app/js/sound-dsp.js', 'studio-app/js/sound-editor.js', 'studio-app/js/sound-editor-ui.js'], false);

        $config = $response->viewData('config');
        $this->assertSame('Free', $config['plan']);
        $this->assertSame(route('media.upload.start'), $config['routes']['uploadStart']);
        $this->assertSame(route('sounds.list'), $config['routes']['sounds']);
        $this->assertGreaterThan(0, $config['storage']['cap']);
        $this->assertArrayHasKey('mic', $response->viewData('icons'));
    }

    public function test_the_side_menu_offers_the_sound_editor(): void
    {
        $this->actingAs(User::factory()->create())->get(route('dashboard'))
            ->assertOk()
            ->assertSee(route('sounds.editor'), false)
            ->assertSee('Sound editor');
    }

    public function test_my_sounds_lists_only_the_accounts_own_ready_sounds_from_the_editor(): void
    {
        $user = User::factory()->create();
        $this->makeMedia($user, ['kind' => 'audio', 'source' => 'sound', 'name' => 'Ding.m4a', 'durationMs' => 1500]);
        $this->makeMedia($user, ['kind' => 'audio', 'source' => 'sound', 'name' => 'Still uploading.m4a', 'status' => 'uploading']);
        $this->makeMedia($user, ['kind' => 'audio', 'source' => 'sound', 'name' => 'Deleted.m4a', 'delete_status' => 'deleted']);
        $this->makeMedia($user, ['kind' => 'audio', 'source' => 'upload', 'name' => 'A song.mp3']);
        $this->makeMedia(User::factory()->create(), ['kind' => 'audio', 'source' => 'sound', 'name' => 'Someone else’s.m4a']);

        $rows = $this->actingAs($user)->getJson(route('sounds.list'))->assertOk()->json('data');

        $this->assertSame(['Ding.m4a'], array_column($rows, 'name'));
        $this->assertSame(1.5, $rows[0]['duration']);
        $this->assertStringContainsString('/media/file', $rows[0]['url']);
    }

    public function test_a_sound_can_be_uploaded_to_my_sounds_and_counts_as_the_accounts_file(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->postJson(route('media.upload.start'), [
            'kind' => 'audio', 'name' => 'Whoosh.m4a', 'mime' => 'audio/mp4', 'size' => 2048, 'source' => 'sound',
        ])->assertOk()->assertJsonPath('success', true);

        $media = MeetMedia::sole();
        $this->assertSame($user->id, $media->usersId);
        $this->assertSame(['audio', 'sound', 'uploading'], [$media->kind, $media->source, $media->status]);
        $this->assertSame('My sound', $media->toLibrary()['sourceLabel']);
    }

    public function test_only_a_sound_goes_to_my_sounds(): void
    {
        $this->actingAs(User::factory()->create())->postJson(route('media.upload.start'), [
            'kind' => 'image', 'name' => 'Cover.png', 'mime' => 'image/png', 'size' => 2048, 'source' => 'sound',
        ])->assertJsonPath('success', false)->assertJsonPath('message', 'Only a sound can be saved to My sounds.');

        $this->assertSame(0, MeetMedia::count());
    }

    public function test_the_rooms_library_can_list_only_my_sounds(): void
    {
        $user = User::factory()->create();
        $this->makeMedia($user, ['kind' => 'audio', 'source' => 'sound', 'name' => 'Ding.m4a']);
        $this->makeMedia($user, ['kind' => 'audio', 'source' => 'upload', 'name' => 'A song.mp3']);

        $this->actingAs($user);
        $mine = $this->getJson(route('meet.library', ['kind' => 'audio', 'source' => 'sound']))->assertOk()->json('data');
        $all = $this->getJson(route('meet.library', ['kind' => 'audio']))->assertOk()->json('data');
        $unknown = $this->getJson(route('meet.library', ['kind' => 'audio', 'source' => 'nonsense']))->assertOk()->json('data');

        $this->assertSame(['Ding.m4a'], array_column($mine, 'name'));
        $this->assertCount(2, $all);
        $this->assertCount(2, $unknown);
    }

    public function test_the_meeting_rooms_studio_and_the_video_editor_lead_to_the_sound_editor(): void
    {
        $owner = User::factory()->create();
        $room = $this->makeRoom($owner);

        $roomConfig = $this->actingAs($owner)->get(route('room', $room->code))->assertOk()->viewData('config');
        $this->assertSame(route('sounds.editor'), $roomConfig['studio']['routes']['soundEditor']);

        $editorConfig = $this->actingAs($owner)->get(route('editor', ['frame' => 1]))->assertOk()->viewData('config');
        $this->assertSame(route('sounds.editor'), $editorConfig['routes']['soundEditor']);
        $this->assertSame(route('sounds.list'), $editorConfig['routes']['mySounds']);
    }
}
