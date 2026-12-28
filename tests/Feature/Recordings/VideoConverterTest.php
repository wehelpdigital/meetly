<?php

namespace Tests\Feature\Recordings;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The video converter (/converter): it converts files on the person's computer in the browser, so the page only
 * carries where its libraries are and, for Make smaller, which recording to look for there.
 */
class VideoConverterTest extends TestCase
{
    use MakesRecordings, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeMediaDisk();
    }

    public function test_guests_are_sent_to_log_in(): void
    {
        $this->get(route('converter'))->assertRedirect(route('login'));
    }

    public function test_the_converter_opens_on_the_free_plan_in_the_apps_page(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get(route('converter'))
            ->assertOk()
            ->assertViewIs('recordings.converter')
            ->assertSee('New meeting')
            ->assertSee('Video converter')
            ->assertSee('nothing is uploaded')
            ->assertSeeInOrder(['meet-app/js/meet-rec-files.js', 'studio-app/js/studio-convert.js'], false);

        $config = $response->viewData('config');
        $this->assertNull($config['recording']);
        $this->assertStringContainsString('studio-app/vendor/mediabunny.min.js?v=', $config['mediabunnyUrl']);
        $this->assertStringContainsString('studio-app/vendor/mediabunny-aac-encoder.min.js?v=', $config['aacEncoderUrl']);
    }

    /**
     * Firefox and Safari make AAC sound with a helper that imports "./mediabunny.min.js":
     * the page sends that import to the versioned library the converter loads, so both share one.
     * Firefox ignores an import map that comes after a module, so it is put before the app's bundle.
     */
    public function test_the_aac_helper_shares_the_converters_video_library(): void
    {
        $response = $this->actingAs(User::factory()->create())->get(route('converter'))->assertOk();

        $this->assertSame(1, preg_match('~<script type="importmap">(.+?)</script>~s', $response->getContent(), $map));
        $this->assertSame(
            [asset('studio-app/vendor/mediabunny.min.js') => $response->viewData('config')['mediabunnyUrl']],
            json_decode($map[1], true)['imports'],
        );
        $this->assertLessThan(strpos($response->getContent(), 'type="module"'), strpos($response->getContent(), 'type="importmap"'));
    }

    public function test_the_app_menu_leads_to_the_converter(): void
    {
        $this->actingAs(User::factory()->create())->get(route('dashboard'))
            ->assertOk()
            ->assertSee('href="'.route('converter').'"', false)
            ->assertSee('Video converter');
    }

    public function test_the_video_editor_converts_with_the_same_converter(): void
    {
        $this->actingAs(User::factory()->create())->get(route('editor', ['frame' => 1]))
            ->assertOk()
            ->assertSeeInOrder(['studio-app/js/studio-export.js', 'studio-app/js/studio-convert.js', 'studio-app/js/studio-editor-convert.js', 'studio-app/js/studio-editor-ui.js'], false);
    }

    public function test_make_smaller_offers_the_owners_recording_on_their_computer_first(): void
    {
        $user = User::factory()->create();
        $rec = $this->makeRecording($user, ['title' => 'Coaching session', 'status' => 'local', 'mediaId' => null, 'durationMs' => 3_725_000]);

        $chosen = $this->actingAs($user)->get(route('converter', ['recording' => $rec->id]))->assertOk()->viewData('config')['recording'];

        $this->assertSame($rec->id, $chosen['id']);
        $this->assertSame('Coaching session', $chosen['title']);
        $this->assertSame('local', $chosen['status']);
        $this->assertSame(3_725_000, $chosen['durationMs']);
        $this->assertSame($rec->startedAt()->getTimestamp(), $chosen['ts']);
    }

    public function test_recordings_on_the_computer_lead_to_make_smaller(): void
    {
        $user = User::factory()->create();
        $local = $this->makeRecording($user, ['status' => 'local', 'mediaId' => null]);
        $uploaded = $this->makeRecording($user);
        $makeSmaller = route('converter', ['recording' => $local->id]);

        $rows = collect($this->actingAs($user)->getJson(route('recordings.list'))->assertOk()->json('data.rows'))->keyBy('id');
        $this->assertSame($makeSmaller, $rows[$local->id]['convert']);
        $this->assertNull($rows[$uploaded->id]['convert']);

        $this->getJson(route('recordings.data', ['id' => $local->id]))->assertJsonPath('data.routes.convert', $makeSmaller);
        $this->get(route('recordings.show', ['id' => $local->id]))->assertSee('Make smaller');
        $this->get(route('dashboard'))->assertSee('href="'.e($makeSmaller).'"', false)
            ->assertDontSee('href="'.e(route('converter', ['recording' => $uploaded->id])).'"', false);
    }

    public function test_only_the_owners_recordings_on_their_computer_can_be_offered(): void
    {
        $user = User::factory()->create();
        $theirs = $this->makeRecording(User::factory()->create(), ['status' => 'local', 'mediaId' => null]);
        $deleted = $this->makeRecording($user, ['status' => 'local', 'mediaId' => null, 'delete_status' => 'deleted']);
        $uploaded = $this->makeRecording($user);

        foreach ([$theirs, $deleted, $uploaded] as $rec) {
            $this->actingAs($user)->get(route('converter', ['recording' => $rec->id]))->assertNotFound();
        }
    }
}
