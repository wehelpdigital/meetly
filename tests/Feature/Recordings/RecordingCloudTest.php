<?php

namespace Tests\Feature\Recordings;

use App\Models\CloudDrive;
use App\Models\MeetRecording;
use App\Models\User;
use App\Services\Cloud\CloudSave;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * A recording sent to the host's Google Drive or Dropbox (recordings.cloud):
 * the server opens the upload for the host's browser, which sends the video
 * straight there, then checks it arrived whole. Meetly never holds the video.
 */
class RecordingCloudTest extends TestCase
{
    use MakesRecordings, RefreshDatabase;

    private const SESSION = 'https://www.googleapis.com/upload/drive/v3/files?uploadType=resumable&upload_id=ABC123';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    public function test_the_hosts_room_knows_where_recordings_go_and_a_guest_does_not(): void
    {
        $drive = CloudDrive::factory()->create();
        $room = $this->makeRoom($drive->user);

        $cloud = $this->roomConfig($this->actingAs($drive->user)->get(route('room', $room->code))->assertOk()->getContent())['cloud'];
        $this->assertSame(['google', 'Google Drive', true], [$cloud['provider'], $cloud['name'], $cloud['auto']]);
        $this->assertSame(route('recordings.cloud', ['id' => 7]), str_replace('__ID__', '7', $cloud['url']));

        $guest = $this->roomConfig($this->actingAs(User::factory()->create())->get(route('room', $room->code))->getContent());
        $this->assertArrayNotHasKey('cloud', $guest);
    }

    public function test_starting_a_google_upload_opens_it_for_the_page_into_the_folder(): void
    {
        $drive = CloudDrive::factory()->create();
        $rec = $this->localRecording($drive->user);
        $this->fakeGoogle();

        $this->actingAs($drive->user)
            ->postJson(route('recordings.cloud', $rec->id), ['step' => 'start', 'bytes' => 5_000_000, 'name' => 'Weekly sync: 14.05.mp4'], ['Origin' => $this->origin()])
            ->assertOk()
            ->assertJsonPath('data.kind', 'google')
            ->assertJsonPath('data.url', self::SESSION)
            ->assertJsonPath('data.file', 'Weekly sync 14.05.mp4')
            ->assertJsonPath('data.cloud.status', 'uploading');

        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'upload/drive/v3/files?uploadType=resumable')
            && $r->hasHeader('Origin', $this->origin()) && $r->hasHeader('X-Upload-Content-Length', '5000000') && $r->hasHeader('X-Upload-Content-Type', 'video/mp4')
            && $r['parents'] === [$drive->folder_id] && $r['name'] === 'Weekly sync 14.05.mp4');
        $rec->refresh();
        $this->assertSame(['google', 'uploading', 'Weekly sync 14.05.mp4', 5_000_000], [$rec->cloudProvider, $rec->cloudStatus, $rec->cloudFile, (int) $rec->cloudBytes]);
    }

    public function test_a_full_drive_is_said_before_anything_is_sent(): void
    {
        $drive = CloudDrive::factory()->create();
        $rec = $this->localRecording($drive->user);
        $this->fakeGoogle(['www.googleapis.com/drive/v3/about*' => Http::response(['storageQuota' => ['limit' => '1000', 'usage' => '900']])]);

        $this->actingAs($drive->user)->postJson(route('recordings.cloud', $rec->id), ['step' => 'start', 'bytes' => 5000])
            ->assertStatus(422)
            ->assertJsonPath('message', fn (string $m) => str_contains($m, 'Make room in your Drive'))
            ->assertJsonPath('data.cloud.status', 'failed');
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'uploadType=resumable'));
        $this->assertStringContainsString('Make room', (string) $drive->fresh()->last_error);
    }

    public function test_a_folder_the_person_deleted_is_made_again(): void
    {
        $drive = CloudDrive::factory()->create();
        $rec = $this->localRecording($drive->user);
        $this->fakeGoogle([
            'www.googleapis.com/drive/v3/files/*' => Http::response(['error' => ['code' => 404]], 404),
            'www.googleapis.com/drive/v3/files?*' => Http::response(['id' => 'new-folder-1234']),
        ]);

        $this->actingAs($drive->user)->postJson(route('recordings.cloud', $rec->id), ['step' => 'start', 'bytes' => 5000])->assertOk();

        $this->assertSame('new-folder-1234', $drive->fresh()->folder_id);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'uploadType=resumable') && $r['parents'] === ['new-folder-1234']);
    }

    public function test_an_access_token_that_ran_out_is_renewed_first(): void
    {
        $drive = CloudDrive::factory()->expired()->create();
        $rec = $this->localRecording($drive->user);
        $this->fakeGoogle(['oauth2.googleapis.com/token' => Http::response(['access_token' => 'ya29.renewed', 'expires_in' => 3599])]);

        $this->actingAs($drive->user)->postJson(route('recordings.cloud', $rec->id), ['step' => 'start', 'bytes' => 5000])->assertOk();

        $this->assertSame('ya29.renewed', $drive->fresh()->access_token);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'uploadType=resumable') && $r->hasHeader('Authorization', 'Bearer ya29.renewed'));
    }

    public function test_a_google_sign_in_that_ended_says_to_connect_again(): void
    {
        $drive = CloudDrive::factory()->expired()->create();
        $rec = $this->localRecording($drive->user);
        Http::fake(['oauth2.googleapis.com/token' => Http::response(['error' => 'invalid_grant'], 400)]);

        $this->actingAs($drive->user)->postJson(route('recordings.cloud', $rec->id), ['step' => 'start', 'bytes' => 5000])
            ->assertStatus(422)->assertJsonPath('message', fn (string $m) => str_contains($m, 'Connect Google Drive again'));
        $this->assertStringContainsString('Connect Google Drive again', (string) $drive->fresh()->last_error);
    }

    public function test_a_finished_google_upload_is_checked_and_linked(): void
    {
        $drive = CloudDrive::factory()->create();
        $rec = $this->localRecording($drive->user, ['cloudProvider' => 'google', 'cloudStatus' => 'uploading', 'cloudFile' => 'Weekly sync.mp4', 'cloudBytes' => 5_000_000]);
        Http::fake(['www.googleapis.com/drive/v3/files/*' => Http::response(['id' => 'file-123456789', 'name' => 'Weekly sync.mp4', 'size' => '5000000', 'webViewLink' => 'https://drive.google.com/file/d/file-123456789/view?usp=drivesdk', 'trashed' => false])]);

        $this->actingAs($drive->user)->postJson(route('recordings.cloud', $rec->id), ['step' => 'done', 'fileId' => 'file-123456789'])
            ->assertOk()
            ->assertJsonPath('data.cloud.status', 'saved')
            ->assertJsonPath('data.cloud.url', 'https://drive.google.com/file/d/file-123456789/view?usp=drivesdk');

        $this->assertNotNull($rec->fresh()->cloudSavedAt);
        $this->assertNotNull($drive->fresh()->last_saved_at);
        $this->actingAs($drive->user)->getJson(route('recordings.list'))->assertJsonPath('data.rows.0.cloud.status', 'saved');
        $this->getJson(route('recordings.data', $rec->id))->assertJsonPath('data.cloud.name', 'Google Drive');
    }

    public function test_a_file_that_did_not_arrive_whole_is_not_called_saved(): void
    {
        $drive = CloudDrive::factory()->create();
        $rec = $this->localRecording($drive->user, ['cloudProvider' => 'google', 'cloudStatus' => 'uploading', 'cloudBytes' => 5_000_000]);
        Http::fake(['www.googleapis.com/drive/v3/files/*' => Http::response(['id' => 'file-123456789', 'size' => '4000000', 'trashed' => false])]);

        $this->actingAs($drive->user)->postJson(route('recordings.cloud', $rec->id), ['step' => 'done', 'fileId' => 'file-123456789'])
            ->assertStatus(422)->assertJsonPath('data.cloud.status', 'failed');
        $this->assertStringContainsString('Send it again', (string) $rec->fresh()->cloudError);
    }

    public function test_done_comes_only_after_start(): void
    {
        $drive = CloudDrive::factory()->create();
        $rec = $this->localRecording($drive->user);

        $this->actingAs($drive->user)->postJson(route('recordings.cloud', $rec->id), ['step' => 'done', 'fileId' => 'file-123456789'])->assertStatus(422);
        $this->assertNull($rec->fresh()->cloudUrl);
    }

    public function test_dropbox_gets_a_short_token_that_can_only_write(): void
    {
        $drive = CloudDrive::factory()->dropbox()->create();
        $rec = $this->localRecording($drive->user);
        $stored = $drive->access_token;
        Http::fake([
            'api.dropboxapi.com/2/users/get_space_usage' => Http::response(['used' => 100, 'allocation' => ['.tag' => 'individual', 'allocated' => 2_000_000_000]]),
            'api.dropboxapi.com/oauth2/token' => Http::response(['access_token' => 'sl.write-only', 'expires_in' => 14400]),
        ]);

        $this->actingAs($drive->user)->postJson(route('recordings.cloud', $rec->id), ['step' => 'start', 'bytes' => 3000, 'name' => 'Weekly sync.mp4'])
            ->assertOk()
            ->assertJsonPath('data.kind', 'dropbox')
            ->assertJsonPath('data.token', 'sl.write-only')
            ->assertJsonPath('data.path', '/Weekly sync.mp4');

        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), 'oauth2/token') && $r['grant_type'] === 'refresh_token' && $r['scope'] === 'files.content.write');
        $this->assertSame($stored, $drive->fresh()->access_token, 'The browser’s token is not kept.');

        $this->postJson(route('recordings.cloud', $rec->id), ['step' => 'token'])->assertOk()->assertJsonPath('data.token', 'sl.write-only');
    }

    public function test_a_full_dropbox_is_said_before_anything_is_sent(): void
    {
        $drive = CloudDrive::factory()->dropbox()->create();
        $rec = $this->localRecording($drive->user);
        Http::fake(['api.dropboxapi.com/2/users/get_space_usage' => Http::response(['used' => 900, 'allocation' => ['.tag' => 'individual', 'allocated' => 1000]])]);

        $this->actingAs($drive->user)->postJson(route('recordings.cloud', $rec->id), ['step' => 'start', 'bytes' => 3000])
            ->assertStatus(422)->assertJsonPath('message', fn (string $m) => str_contains($m, 'Make room in your Dropbox'));
    }

    public function test_a_finished_dropbox_upload_is_checked(): void
    {
        $drive = CloudDrive::factory()->dropbox()->create();
        $rec = $this->localRecording($drive->user, ['cloudProvider' => 'dropbox', 'cloudStatus' => 'uploading', 'cloudBytes' => 3000]);
        Http::fake(['api.dropboxapi.com/2/files/get_metadata' => Http::response(['id' => 'id:abc123', 'size' => 3000, 'path_display' => '/Weekly sync (1).mp4'])]);

        $this->actingAs($drive->user)->postJson(route('recordings.cloud', $rec->id), ['step' => 'done', 'id' => 'id:abc123', 'path' => '/Weekly sync (1).mp4', 'size' => 3000])
            ->assertOk()->assertJsonPath('data.cloud.status', 'saved')->assertJsonPath('data.cloud.file', 'Weekly sync (1).mp4');
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), 'files/get_metadata') && $r['path'] === 'id:abc123');
    }

    public function test_a_dropbox_app_that_may_not_look_trusts_what_dropbox_told_the_browser(): void
    {
        $drive = CloudDrive::factory()->dropbox()->create();
        $rec = $this->localRecording($drive->user, ['cloudProvider' => 'dropbox', 'cloudStatus' => 'uploading', 'cloudBytes' => 3000]);
        Http::fake(['api.dropboxapi.com/2/files/get_metadata' => Http::response(['error_summary' => 'missing_scope/', 'error' => ['.tag' => 'missing_scope', 'required_scope' => 'files.metadata.read']], 401)]);

        $this->actingAs($drive->user)->postJson(route('recordings.cloud', $rec->id), ['step' => 'done', 'id' => 'id:abc123', 'path' => '/Weekly sync.mp4', 'size' => 2999])
            ->assertStatus(422);
        $rec->refresh()->forceFill(['cloudStatus' => 'uploading'])->save();
        $this->postJson(route('recordings.cloud', $rec->id), ['step' => 'done', 'id' => 'id:abc123', 'path' => '/Weekly sync.mp4', 'size' => 3000])
            ->assertOk()->assertJsonPath('data.cloud.status', 'saved');
    }

    public function test_the_browser_says_why_it_did_not_finish(): void
    {
        $drive = CloudDrive::factory()->create();
        $rec = $this->localRecording($drive->user, ['cloudProvider' => 'google', 'cloudStatus' => 'uploading', 'cloudBytes' => 3000]);

        $this->actingAs($drive->user)->postJson(route('recordings.cloud', $rec->id), ['step' => 'failed', 'error' => 'The connection dropped while sending.'])
            ->assertOk()->assertJsonPath('data.cloud.status', 'failed')->assertJsonPath('data.cloud.error', 'The connection dropped while sending.');

        $saved = $this->localRecording($drive->user, ['cloudProvider' => 'google', 'cloudStatus' => 'saved', 'cloudUrl' => 'https://drive.google.com/file/d/x/view']);
        $this->postJson(route('recordings.cloud', $saved->id), ['step' => 'failed', 'error' => 'A stale tab'])->assertOk();
        $this->assertSame('saved', $saved->fresh()->cloudStatus, 'A copy that is there stays saved.');
    }

    public function test_nothing_starts_without_a_connected_drive(): void
    {
        $user = User::factory()->create();
        $rec = $this->localRecording($user);

        $this->actingAs($user)->postJson(route('recordings.cloud', $rec->id), ['step' => 'start', 'bytes' => 3000])->assertStatus(409);
    }

    public function test_nobody_sends_another_accounts_recording(): void
    {
        $drive = CloudDrive::factory()->create();
        $theirs = $this->localRecording(User::factory()->create());

        $this->actingAs($drive->user)->postJson(route('recordings.cloud', $theirs->id), ['step' => 'start', 'bytes' => 3000])->assertNotFound();
        $this->postJson(route('recordings.cloud', $theirs->id), ['step' => 'failed', 'error' => 'x'])->assertNotFound();
    }

    public function test_an_account_on_hold_sends_nothing(): void
    {
        $drive = CloudDrive::factory()->create(['user_id' => User::factory()->suspended()]);
        $rec = $this->localRecording($drive->user);

        $this->actingAs($drive->user)->postJson(route('recordings.cloud', $rec->id), ['step' => 'start', 'bytes' => 3000])->assertForbidden();
    }

    /** @return array<string, array{string, string}> */
    public static function names(): array
    {
        return [
            'as it is' => ['Weekly sync 14.05.mp4', 'Weekly sync 14.05.mp4'],
            'slashes and colons' => ['Q1/Q2: review?.mp4', 'Q1 Q2 review.mp4'],
            'no extension' => ['Sunday Mass', 'Sunday Mass.mp4'],
            'webm stays webm' => ['Talk.WEBM', 'Talk.webm'],
            'nothing left' => ['///.mp4', 'LemonJuice recording.mp4'],
        ];
    }

    #[DataProvider('names')]
    public function test_file_names_lose_what_drives_refuse(string $given, string $saved): void
    {
        $this->assertSame($saved, CloudSave::fileName($given));
    }

    // ------------------------------------------------------------------

    /** @param  array<string, mixed>  $attributes */
    private function localRecording(User $user, array $attributes = []): MeetRecording
    {
        $rec = new MeetRecording;
        $rec->forceFill(array_merge([
            'roomId' => $this->makeRoom($user)->id,
            'usersId' => $user->id,
            'title' => 'Weekly team sync',
            'status' => 'local',
            'startedAtMs' => now()->subHour()->getTimestampMs(),
            'durationMs' => 120000,
            'transcriptStatus' => 'none',
            'aiStatus' => 'none',
            'delete_status' => 'active',
        ], $attributes))->save();

        return $rec;
    }

    /** @param  array<string, mixed>  $more */
    private function fakeGoogle(array $more = []): void
    {
        Http::fake($more + [
            'www.googleapis.com/drive/v3/about*' => Http::response(['storageQuota' => ['limit' => '16106127360', 'usage' => '1073741824']]),
            'www.googleapis.com/drive/v3/files/*' => Http::response(['id' => 'folder', 'trashed' => false]),
            'www.googleapis.com/upload/drive/v3/files*' => Http::response('', 200, ['Location' => self::SESSION]),
        ]);
    }

    public function test_an_upload_is_opened_only_for_meetlys_own_pages(): void
    {
        $drive = CloudDrive::factory()->create();
        $rec = $this->localRecording($drive->user);
        $this->fakeGoogle();

        $this->actingAs($drive->user)->postJson(route('recordings.cloud', $rec->id), ['step' => 'start', 'bytes' => 5000], ['Origin' => 'https://elsewhere.example'])->assertOk();

        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'uploadType=resumable') && $r->hasHeader('Origin', $this->origin()));
    }

    /** This site's own address, as a browser sends it in Origin. */
    private function origin(): string
    {
        $url = parse_url(url('/'));

        return $url['scheme'].'://'.$url['host'].(isset($url['port']) ? ':'.$url['port'] : '');
    }

    /** @return array<string, mixed> window.MEET from the room page */
    private function roomConfig(string $html): array
    {
        $this->assertSame(1, preg_match('#<script>window\.MEET = (.+?);</script>#s', $html, $m), 'The page carries window.MEET.');

        return json_decode($m[1], true, 512, JSON_THROW_ON_ERROR);
    }
}
