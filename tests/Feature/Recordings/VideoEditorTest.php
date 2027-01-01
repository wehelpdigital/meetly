<?php

namespace Tests\Feature\Recordings;

use App\Http\Controllers\Recordings\VideoEditorController;
use App\Models\CloudDrive;
use App\Models\User;
use App\Services\Meet\MeetThemes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The video editor (/editor, /recordings/{id}/edit): it opens videos on the
 * person's computer, so the page only carries what the editor needs, and a
 * finished video can go from the browser to the person's own Google Drive or
 * Dropbox (editor.cloud) without Meetly holding it or a recording changing.
 */
class VideoEditorTest extends TestCase
{
    use MakesRecordings, RefreshDatabase;

    private const SESSION = 'https://www.googleapis.com/upload/drive/v3/files?uploadType=resumable&upload_id=EDIT123';

    private const UPLOAD = 'up_k3x9w2a1';

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeMediaDisk();
        Http::preventStrayRequests();
    }

    public function test_guests_are_sent_to_log_in(): void
    {
        $this->get(route('editor'))->assertRedirect(route('login'));
        $this->get(route('recordings.edit', ['id' => 1]))->assertRedirect(route('login'));
        $this->postJson(route('editor.cloud'), ['step' => 'start', 'upload' => self::UPLOAD, 'bytes' => 3000])->assertUnauthorized();
    }

    public function test_the_editor_opens_on_the_free_plan_with_the_recordings_on_this_computer(): void
    {
        $user = User::factory()->create();
        $this->makeRecording($user, ['title' => 'Coaching session', 'status' => 'local', 'mediaId' => null, 'durationMs' => 3_725_000]);
        $this->makeRecording($user, ['title' => 'Uploaded long ago']);
        $this->makeRecording($user, ['title' => 'Deleted one', 'status' => 'local', 'mediaId' => null, 'delete_status' => 'deleted']);
        $this->makeRecording(User::factory()->create(), ['title' => 'Somebody else’s call', 'status' => 'local', 'mediaId' => null]);

        $response = $this->actingAs($user)->get(route('editor', ['frame' => 1]))
            ->assertOk()
            ->assertSee('studio-app/js/studio-editor-ui.js', false)
            ->assertSee('studio-app/css/studio-editor.css', false)
            ->assertSeeInOrder(['studio-app/js/studio-export.js', 'meet-app/js/meet-snap.js', 'studio-app/js/studio-parts.js', 'studio-app/js/studio-aiclips.js', 'studio-app/js/studio-editor-ui.js'], false);

        $config = $response->viewData('config');
        $this->assertSame(['Coaching session'], array_column($config['recordings'], 'title'));
        $this->assertSame('1:02:05', $config['recordings'][0]['duration']);
        $this->assertNull($config['recording']);
        $this->assertNull($config['drive']);
        $this->assertSame(route('editor.cloud'), $config['routes']['cloud']);
        $this->assertSame(route('recordings.index'), $config['routes']['back']);
        $this->assertContains('Pacifico', $config['fonts']);
    }

    /**
     * Firefox and Safari make AAC sound with a helper that imports "./mediabunny.min.js":
     * the page sends that import to the versioned library the editor loads, so both share one.
     */
    public function test_the_aac_helper_shares_the_editors_video_library(): void
    {
        $html = $this->actingAs(User::factory()->create())->get(route('editor', ['frame' => 1]))->assertOk()->getContent();

        $this->assertSame(1, preg_match('~<script type="importmap">(.+?)</script>~s', $html, $map));
        $this->assertSame(1, preg_match('~mediabunnyUrl: [\'"]([^\'"]+)[\'"]~', $html, $loaded));
        $versioned = str_replace('\\/', '/', $loaded[1]);
        $this->assertStringContainsString('studio-app/vendor/mediabunny.min.js?v=', $versioned);
        $this->assertSame([asset('studio-app/vendor/mediabunny.min.js') => $versioned], json_decode($map[1], true)['imports']);
    }

    public function test_the_editor_opens_inside_the_apps_page_with_its_side_menu(): void
    {
        $user = User::factory()->create();
        $rec = $this->makeRecording($user, ['status' => 'local', 'mediaId' => null]);
        $pages = [
            route('editor') => route('editor', ['frame' => 1]),
            route('recordings.edit', ['id' => $rec->id]) => route('recordings.edit', ['id' => $rec->id, 'frame' => 1]),
        ];

        foreach ($pages as $page => $editor) {
            $this->actingAs($user)->get($page)->assertOk()
                ->assertViewIs('app.editor-frame')
                ->assertSee('New meeting')
                ->assertSee('src="'.e($editor).'"', false)
                ->assertDontSee('window.STUDIO_EDITOR', false)
                ->assertHeader('X-Frame-Options', 'SAMEORIGIN');
            $this->get($editor)->assertOk()
                ->assertViewIs('recordings.edit')
                ->assertSee('window.STUDIO_EDITOR', false)
                ->assertHeader('X-Frame-Options', 'SAMEORIGIN');
        }
    }

    public function test_a_recordings_own_editor_offers_that_recording_first(): void
    {
        $user = User::factory()->create();
        $rec = $this->makeRecording($user, ['title' => 'Coaching session', 'status' => 'local', 'mediaId' => null]);

        $chosen = $this->actingAs($user)->get(route('recordings.edit', ['id' => $rec->id, 'frame' => 1]))->assertOk()->viewData('config')['recording'];

        $this->assertSame([$rec->id, 'Coaching session', '2:00'], [$chosen['id'], $chosen['title'], $chosen['duration']]);
    }

    public function test_only_the_owners_recordings_on_their_computer_open_in_the_editor(): void
    {
        $user = User::factory()->create();
        $theirs = $this->makeRecording(User::factory()->create(), ['status' => 'local', 'mediaId' => null]);
        $deleted = $this->makeRecording($user, ['status' => 'local', 'mediaId' => null, 'delete_status' => 'deleted']);
        $uploaded = $this->makeRecording($user);

        foreach ([$theirs, $deleted, $uploaded] as $rec) {
            $this->actingAs($user)->get(route('recordings.edit', ['id' => $rec->id]))->assertNotFound();
        }
    }

    public function test_the_recordings_list_and_page_lead_to_the_editor_for_recordings_on_the_computer(): void
    {
        $user = User::factory()->create();
        $local = $this->makeRecording($user, ['status' => 'local', 'mediaId' => null]);
        $uploaded = $this->makeRecording($user);

        $rows = collect($this->actingAs($user)->getJson(route('recordings.list'))->assertOk()->json('data.rows'))->keyBy('id');
        $this->assertSame(route('recordings.edit', ['id' => $local->id]), $rows[$local->id]['edit']);
        $this->assertNull($rows[$uploaded->id]['edit']);

        $this->getJson(route('recordings.data', ['id' => $local->id]))->assertJsonPath('data.routes.edit', route('recordings.edit', ['id' => $local->id]));
        $this->get(route('recordings.show', ['id' => $local->id]))->assertSee('Edit video');
    }

    public function test_free_plan_videos_carry_the_meetly_mark_and_paid_ones_do_not(): void
    {
        $free = $this->actingAs(User::factory()->create())->get(route('editor', ['frame' => 1]))->assertOk()->viewData('config');
        $this->assertTrue($free['watermark']);
        $this->assertSame('Free', $free['plan']);
        $this->assertSame(route('billing.index').'#plans', $free['routes']['upgrade']);

        foreach ([User::factory()->onPlan('starter')->create(), User::factory()->admin()->create()] as $user) {
            $config = $this->actingAs($user)->get(route('editor', ['frame' => 1]))->assertOk()->viewData('config');
            $this->assertFalse($config['watermark'], $config['plan'].' videos carry no mark.');
            $this->assertNull($config['routes']['upgrade']);
        }
    }

    public function test_a_connected_drive_is_named_but_its_keys_stay_on_the_server(): void
    {
        $drive = CloudDrive::factory()->create(['account_email' => 'host@example.test']);

        $response = $this->actingAs($drive->user)->get(route('editor', ['frame' => 1]))->assertOk();

        $this->assertSame(['provider' => 'google', 'name' => 'Google Drive', 'account' => 'host@example.test'], $response->viewData('config')['drive']);
        $response->assertDontSee($drive->access_token, false)->assertDontSee($drive->refresh_token, false);
    }

    public function test_every_icon_the_editor_draws_comes_with_the_page(): void
    {
        $icons = $this->actingAs(User::factory()->create())->get(route('editor', ['frame' => 1]))->assertOk()->viewData('icons');

        $this->assertSame(VideoEditorController::ICONS, array_keys($icons));
        foreach ($icons as $name => $shapes) {
            $this->assertStringContainsString('<', $shapes, "The icon {$name} has shapes.");
        }
        foreach (glob(public_path('studio-app/js/studio-*.js')) as $script) {
            preg_match_all("/\\bic\\('([a-z0-9-]+)'/", (string) file_get_contents($script), $found);
            foreach (array_unique($found[1]) as $name) {
                $this->assertArrayHasKey($name, $icons, basename($script)." draws the icon {$name}.");
            }
        }
    }

    public function test_the_promo_cards_load_between_the_layers_and_the_editor_with_their_icons_and_fonts(): void
    {
        $response = $this->actingAs(User::factory()->create())->get(route('editor', ['frame' => 1]))
            ->assertOk()
            ->assertSeeInOrder(['studio-app/js/studio-layers.js', 'studio-app/js/studio-callouts.js', 'studio-app/js/studio-editor.js', 'studio-app/js/studio-panels.js'], false);

        $script = (string) file_get_contents(public_path('studio-app/js/studio-callouts.js'));
        preg_match_all("/\\bicon: '([a-z0-9-]+)'/", $script, $icons);
        $this->assertCount(11, $icons[1], 'Eleven kinds of promo cards, each with its icon.');
        foreach ($icons[1] as $name) {
            $this->assertArrayHasKey($name, $response->viewData('icons'), "The promo card icon {$name} comes with the page.");
        }
        preg_match_all("/\\bfont2?: '([A-Za-z0-9 ]+)'/", $script, $fonts);
        $this->assertNotEmpty($fonts[1]);
        foreach (array_unique($fonts[1]) as $font) {
            $this->assertContains($font, $response->viewData('config')['fonts'], "The promo looks' font {$font} is loaded.");
        }
    }

    public function test_the_editor_loads_every_font_it_offers(): void
    {
        $url = $this->actingAs(User::factory()->create())->get(route('editor', ['frame' => 1]))->assertOk()->viewData('fontsUrl');

        foreach (MeetThemes::EDITOR_FONTS as $font) {
            $this->assertStringContainsString(str_replace(' ', '-', strtolower($font)), $url, "{$font} is loaded.");
        }
    }

    public function test_an_edited_video_goes_to_google_drive_and_is_checked_when_it_arrives(): void
    {
        $drive = CloudDrive::factory()->create();
        $rec = $this->makeRecording($drive->user, ['status' => 'local', 'mediaId' => null]);
        $this->fakeGoogle(['www.googleapis.com/drive/v3/files/file-edited-123*' => Http::response(['id' => 'file-edited-123', 'name' => 'Coaching edited.mp4', 'size' => '5000000', 'webViewLink' => 'https://drive.google.com/file/d/file-edited-123/view', 'trashed' => false])]);

        $this->actingAs($drive->user)
            ->postJson(route('editor.cloud'), ['step' => 'start', 'upload' => self::UPLOAD, 'bytes' => 5_000_000, 'name' => 'Coaching: edited.mp4'], ['Origin' => $this->origin()])
            ->assertOk()
            ->assertJsonPath('data.kind', 'google')
            ->assertJsonPath('data.url', self::SESSION)
            ->assertJsonPath('data.file', 'Coaching edited.mp4');
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'uploadType=resumable')
            && $r->hasHeader('Origin', $this->origin()) && $r->hasHeader('X-Upload-Content-Length', '5000000')
            && $r['parents'] === [$drive->folder_id] && $r['name'] === 'Coaching edited.mp4');

        $this->postJson(route('editor.cloud'), ['step' => 'done', 'upload' => self::UPLOAD, 'fileId' => 'file-edited-123'])
            ->assertOk()
            ->assertJsonPath('message', 'Saved to Google Drive.')
            ->assertJsonPath('data.cloud.status', 'saved')
            ->assertJsonPath('data.cloud.file', 'Coaching edited.mp4')
            ->assertJsonPath('data.cloud.url', 'https://drive.google.com/file/d/file-edited-123/view');

        $this->assertNotNull($drive->fresh()->last_saved_at);
        $this->assertNull($rec->fresh()->cloudStatus, 'The recording itself is not marked as sent.');
        $this->postJson(route('editor.cloud'), ['step' => 'done', 'upload' => self::UPLOAD, 'fileId' => 'file-edited-123'])->assertStatus(422);
    }

    public function test_an_edited_video_that_did_not_arrive_whole_is_not_called_saved(): void
    {
        $drive = CloudDrive::factory()->create();
        $this->fakeGoogle(['www.googleapis.com/drive/v3/files/file-edited-123*' => Http::response(['id' => 'file-edited-123', 'size' => '4000000', 'trashed' => false])]);
        $this->actingAs($drive->user)->postJson(route('editor.cloud'), ['step' => 'start', 'upload' => self::UPLOAD, 'bytes' => 5_000_000])->assertOk();

        $this->postJson(route('editor.cloud'), ['step' => 'done', 'upload' => self::UPLOAD, 'fileId' => 'file-edited-123'])
            ->assertStatus(422)
            ->assertJsonPath('message', fn (string $m) => str_contains($m, 'Send it again'));
        $this->assertNull($drive->fresh()->last_saved_at);
    }

    public function test_a_full_drive_is_said_before_anything_is_sent(): void
    {
        $drive = CloudDrive::factory()->create();
        $this->fakeGoogle(['www.googleapis.com/drive/v3/about*' => Http::response(['storageQuota' => ['limit' => '1000', 'usage' => '900']])]);

        $this->actingAs($drive->user)->postJson(route('editor.cloud'), ['step' => 'start', 'upload' => self::UPLOAD, 'bytes' => 5000])
            ->assertStatus(422)
            ->assertJsonPath('message', fn (string $m) => str_contains($m, 'Make room in your Drive'));
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'uploadType=resumable'));
        $this->assertStringContainsString('Make room', (string) $drive->fresh()->last_error);
    }

    public function test_dropbox_gets_a_short_write_only_token_for_an_upload_it_started(): void
    {
        $drive = CloudDrive::factory()->dropbox()->create();
        $stored = $drive->access_token;
        Http::fake([
            'api.dropboxapi.com/2/users/get_space_usage' => Http::response(['used' => 100, 'allocation' => ['.tag' => 'individual', 'allocated' => 2_000_000_000]]),
            'api.dropboxapi.com/oauth2/token' => Http::response(['access_token' => 'sl.write-only', 'expires_in' => 14400]),
        ]);

        $this->actingAs($drive->user)->postJson(route('editor.cloud'), ['step' => 'start', 'upload' => self::UPLOAD, 'bytes' => 3000, 'name' => 'Coaching edited.mp4'])
            ->assertOk()
            ->assertJsonPath('data.kind', 'dropbox')
            ->assertJsonPath('data.token', 'sl.write-only')
            ->assertJsonPath('data.path', '/Coaching edited.mp4');
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), 'oauth2/token') && $r['scope'] === 'files.content.write');
        $this->assertSame($stored, $drive->fresh()->access_token, 'The browser’s token is not kept.');

        $this->postJson(route('editor.cloud'), ['step' => 'token', 'upload' => self::UPLOAD])->assertOk()->assertJsonPath('data.token', 'sl.write-only');
        $this->postJson(route('editor.cloud'), ['step' => 'token', 'upload' => 'up_never_started'])
            ->assertStatus(422)->assertJsonPath('message', 'Start sending the video first.');
    }

    public function test_a_finished_dropbox_upload_is_checked(): void
    {
        $drive = CloudDrive::factory()->dropbox()->create();
        Http::fake([
            'api.dropboxapi.com/2/users/get_space_usage' => Http::response(['used' => 100, 'allocation' => ['.tag' => 'individual', 'allocated' => 2_000_000_000]]),
            'api.dropboxapi.com/oauth2/token' => Http::response(['access_token' => 'sl.write-only', 'expires_in' => 14400]),
            'api.dropboxapi.com/2/files/get_metadata' => Http::response(['id' => 'id:abc123', 'size' => 3000, 'path_display' => '/Coaching edited (1).mp4']),
        ]);
        $this->actingAs($drive->user)->postJson(route('editor.cloud'), ['step' => 'start', 'upload' => self::UPLOAD, 'bytes' => 3000])->assertOk();

        $this->postJson(route('editor.cloud'), ['step' => 'done', 'upload' => self::UPLOAD, 'id' => 'id:abc123', 'path' => '/Coaching edited (1).mp4', 'size' => 3000])
            ->assertOk()
            ->assertJsonPath('message', 'Saved to Dropbox.')
            ->assertJsonPath('data.cloud.file', 'Coaching edited (1).mp4');
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), 'files/get_metadata') && $r['path'] === 'id:abc123');
    }

    public function test_done_comes_only_after_start_by_the_same_person(): void
    {
        $drive = CloudDrive::factory()->create();
        $other = CloudDrive::factory()->create();
        $this->fakeGoogle();
        $this->actingAs($drive->user)->postJson(route('editor.cloud'), ['step' => 'start', 'upload' => self::UPLOAD, 'bytes' => 5000])->assertOk();

        $this->actingAs($other->user)->postJson(route('editor.cloud'), ['step' => 'done', 'upload' => self::UPLOAD, 'fileId' => 'file-123456789'])
            ->assertStatus(422)->assertJsonPath('message', 'Start sending the video first.');
        $this->actingAs($drive->user)->postJson(route('editor.cloud'), ['step' => 'done', 'upload' => 'up_never_started', 'fileId' => 'file-123456789'])
            ->assertStatus(422);
        $this->assertNull($drive->fresh()->last_saved_at);
    }

    public function test_the_browser_saying_it_did_not_finish_changes_nothing(): void
    {
        $drive = CloudDrive::factory()->create();

        $this->actingAs($drive->user)->postJson(route('editor.cloud'), ['step' => 'failed', 'upload' => self::UPLOAD, 'error' => 'The connection dropped.'])->assertOk();

        $this->assertNull($drive->fresh()->last_error);
        Http::assertNothingSent();
    }

    public function test_nothing_starts_without_a_connected_drive(): void
    {
        $this->actingAs(User::factory()->create())->postJson(route('editor.cloud'), ['step' => 'start', 'upload' => self::UPLOAD, 'bytes' => 3000])
            ->assertStatus(409);
    }

    public function test_an_account_on_hold_sends_nothing(): void
    {
        $drive = CloudDrive::factory()->create(['user_id' => User::factory()->suspended()]);

        $this->actingAs($drive->user)->postJson(route('editor.cloud'), ['step' => 'start', 'upload' => self::UPLOAD, 'bytes' => 3000])->assertForbidden();
        Http::assertNothingSent();
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function badRequests(): array
    {
        return [
            'an unknown step' => [['step' => 'share', 'upload' => self::UPLOAD], 'step'],
            'no upload id' => [['step' => 'start', 'bytes' => 3000], 'upload'],
            'an upload id with odd characters' => [['step' => 'start', 'upload' => '../../x', 'bytes' => 3000], 'upload'],
            'start without a size' => [['step' => 'start', 'upload' => self::UPLOAD], 'How big is the file?'],
            'an empty file' => [['step' => 'start', 'upload' => self::UPLOAD, 'bytes' => 0], 'bytes'],
        ];
    }

    /** @param  array<string, mixed>  $body */
    #[DataProvider('badRequests')]
    public function test_a_request_that_makes_no_sense_is_refused(array $body, string $said): void
    {
        $drive = CloudDrive::factory()->create();

        $this->actingAs($drive->user)->postJson(route('editor.cloud'), $body)
            ->assertStatus(422)
            ->assertJsonPath('message', fn (string $m) => str_contains($m, $said));
        Http::assertNothingSent();
    }

    // ------------------------------------------------------------------

    /** @param  array<string, mixed>  $more */
    private function fakeGoogle(array $more = []): void
    {
        Http::fake($more + [
            'www.googleapis.com/drive/v3/about*' => Http::response(['storageQuota' => ['limit' => '16106127360', 'usage' => '1073741824']]),
            'www.googleapis.com/drive/v3/files/*' => Http::response(['id' => 'folder', 'trashed' => false]),
            'www.googleapis.com/upload/drive/v3/files*' => Http::response('', 200, ['Location' => self::SESSION]),
        ]);
    }

    /** This site's own address, as a browser sends it in Origin. */
    private function origin(): string
    {
        $url = parse_url(url('/'));

        return $url['scheme'].'://'.$url['host'].(isset($url['port']) ? ':'.$url['port'] : '');
    }
}
