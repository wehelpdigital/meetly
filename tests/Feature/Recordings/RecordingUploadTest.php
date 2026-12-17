<?php

namespace Tests\Feature\Recordings;

use App\Models\MeetMedia;
use App\Models\MeetRecording;
use App\Models\MeetUpload;
use App\Models\User;
use App\Services\Media\MediaStorage;
use App\Services\Meet\MeetRooms;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Meet\MakesMeetings;
use Tests\TestCase;

/**
 * A recording's upload into the library (MediaController + MediaUploads, sent
 * by Studio.upload): small chunks that arrive within the host's request time
 * limit, a chunk out of step answered with the one the server expects, a
 * chunk cut short refused so it is sent again, a stored file that is not
 * whole thrown away so the upload starts over, and a video whose stored copy
 * is not whole never attached to a recording. The host is told the
 * library's storage before being asked whether to upload.
 */
class RecordingUploadTest extends TestCase
{
    use MakesMeetings;
    use MakesRecordings;
    use RefreshDatabase;

    private const MIB = 1024 * 1024;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        MeetRooms::flush();
        $this->fakeMediaDisk();
        $this->withoutAiKeys();
        config(['meetly.media.local_chunk_mb' => 1]);
    }

    public function test_a_local_disk_takes_the_upload_in_small_chunks(): void
    {
        config(['meetly.media.local_chunk_mb' => 2]);
        $owner = User::factory()->create();

        $this->startUpload($owner, 10 * self::MIB)->assertOk()->assertJsonPath('data.chunkSize', 2 * self::MIB);
    }

    public function test_a_chunk_out_of_step_is_answered_with_the_chunk_the_server_expects(): void
    {
        $owner = User::factory()->create();
        $bytes = str_repeat('a', self::MIB).str_repeat('b', 10);
        $key = $this->startUpload($owner, strlen($bytes))->json('data.uploadKey');

        $this->sendChunk($owner, $key, 1, substr($bytes, self::MIB))
            ->assertStatus(409)->assertJsonPath('next', 0);
        $this->sendChunk($owner, $key, 0, substr($bytes, 0, self::MIB))->assertOk();
        // the same chunk again (its answer was lost): acknowledged, stored once
        $this->sendChunk($owner, $key, 0, substr($bytes, 0, self::MIB))->assertOk()->assertJsonPath('data.received', self::MIB);
        $this->sendChunk($owner, $key, 1, substr($bytes, self::MIB))->assertOk();

        $media = $this->finishUpload($owner, $key)->assertOk()->json('data');
        $stored = MeetMedia::findOrFail($media['id']);
        $this->assertSame('ready', $stored->status);
        $this->assertSame($bytes, MediaStorage::disk()->get($stored->path));
    }

    public function test_a_chunk_cut_short_is_refused_so_it_is_sent_again(): void
    {
        $owner = User::factory()->create();
        $bytes = str_repeat('c', self::MIB + 5);
        $key = $this->startUpload($owner, strlen($bytes))->json('data.uploadKey');

        $this->sendChunk($owner, $key, 0, substr($bytes, 0, 1000))->assertStatus(503);
        $this->assertSame(1, (int) MeetUpload::sole()->nextPart);

        $this->sendChunk($owner, $key, 0, substr($bytes, 0, self::MIB))->assertOk();
        $this->sendChunk($owner, $key, 1, substr($bytes, self::MIB))->assertOk();
        $this->finishUpload($owner, $key)->assertOk();
        $this->assertSame(strlen($bytes), MediaStorage::size(MeetMedia::sole()->path));
    }

    public function test_a_stored_file_that_is_not_whole_is_thrown_away_and_the_upload_starts_over(): void
    {
        $owner = User::factory()->create();
        $bytes = str_repeat('d', 4000);
        $key = $this->startUpload($owner, strlen($bytes))->json('data.uploadKey');
        $this->sendChunk($owner, $key, 0, $bytes)->assertOk();
        // the server's disk lost part of it (a restart between chunks, say)
        $upload = MeetUpload::sole();
        file_put_contents(MediaStorage::localPath($upload->path).'.part', substr($bytes, 0, 1000));

        $this->finishUpload($owner, $key)->assertStatus(410)->assertJsonPath('restart', true);

        $this->assertSame('aborted', $upload->fresh()->status);
        $this->assertSame('failed', MeetMedia::sole()->status);
        $this->assertFalse(MediaStorage::disk()->exists($upload->path));
        $this->assertFileDoesNotExist(MediaStorage::localPath($upload->path).'.part');
    }

    public function test_a_video_whose_stored_copy_is_not_whole_is_not_attached(): void
    {
        $owner = User::factory()->create();
        $room = $this->meetRoom($owner);
        $id = $this->actingAs($owner)->postJson(route('meet-rec.begin'), ['code' => $room->code])->json('data.id');
        $video = $this->makeMedia($owner, ['kind' => 'video']);
        MediaStorage::disk()->delete($video->path);

        $this->actingAs($owner)->postJson(route('meet-rec.attach'), ['id' => $id, 'kind' => 'video', 'mediaId' => $video->id])
            ->assertStatus(409)->assertJsonPath('message', 'The uploaded copy is not whole in Meetly’s storage, so it was not kept. Upload it again: your copy on this computer is fine.');

        $this->assertSame('recording', MeetRecording::findOrFail($id)->status);
        $this->assertNull(MeetRecording::findOrFail($id)->mediaId);
        $this->assertSame('failed', $video->fresh()->status);
    }

    public function test_the_host_is_told_the_librarys_storage_before_the_upload_question(): void
    {
        $owner = User::factory()->create();
        $room = $this->meetRoom($owner);
        $this->makeMedia($owner, ['kind' => 'video'], str_repeat('v', 5000));

        $begin = $this->actingAs($owner)->postJson(route('meet-rec.begin'), ['code' => $room->code])->assertOk();
        $begin->assertJsonPath('data.storage.used', 5000);
        $this->assertGreaterThan(0, $begin->json('data.storage.cap'));

        $this->actingAs($owner)->postJson(route('meet-rec.update'), ['id' => $begin->json('data.id'), 'status' => 'local'])
            ->assertOk()->assertJsonPath('data.status', 'local')->assertJsonPath('data.storage.used', 5000);
        $this->actingAs($owner)->postJson(route('meet-rec.update'), ['id' => $begin->json('data.id'), 'status' => 'uploading'])
            ->assertOk()->assertJsonMissingPath('data.storage');
    }

    private function startUpload(User $owner, int $size): TestResponse
    {
        return $this->actingAs($owner)->postJson(route('media.upload.start'), [
            'kind' => 'video', 'name' => 'Weekly sync.mp4', 'mime' => 'video/mp4', 'size' => $size, 'source' => 'meet',
        ]);
    }

    private function sendChunk(User $owner, string $key, int $index, string $bytes): TestResponse
    {
        return $this->actingAs($owner)->call('POST', route('media.upload.chunk', ['key' => $key, 'index' => $index]), [], [], [], [
            'CONTENT_TYPE' => 'application/octet-stream',
            'HTTP_ACCEPT' => 'application/json',
        ], $bytes);
    }

    private function finishUpload(User $owner, string $key): TestResponse
    {
        return $this->actingAs($owner)->postJson(route('media.upload.finish'), ['key' => $key, 'width' => 1920, 'height' => 1080, 'duration' => 12]);
    }
}
