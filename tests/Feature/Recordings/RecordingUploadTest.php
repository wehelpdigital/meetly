<?php

namespace Tests\Feature\Recordings;

use App\Models\MeetMedia;
use App\Models\MeetUpload;
use App\Models\User;
use App\Services\Media\MediaStorage;
use App\Services\Meet\MeetRooms;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * A video's upload into the library (MediaController + MediaUploads, sent by
 * Studio.upload: a clip, an edited copy, the Studio's media; meetings'
 * recordings stay on the host's computer): small chunks that arrive within
 * the request time limit, a chunk out of step answered with the one the
 * server expects, a chunk cut short refused so it is sent again, and a stored
 * file that is not whole thrown away so the upload starts over.
 */
class RecordingUploadTest extends TestCase
{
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
