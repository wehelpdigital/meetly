<?php

namespace Tests\Feature\Media;

use App\Models\MeetMedia;
use App\Models\MeetUpload;
use App\Models\User;
use App\Services\Media\MediaStorage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Recordings\MakesRecordings;
use Tests\TestCase;

/**
 * media:check tries every kind of upload against the storage and leaves
 * nothing behind: no files, no library rows, no uploads in progress.
 */
class MediaCheckTest extends TestCase
{
    use MakesRecordings;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeMediaDisk();
        config(['meetly.media.local_chunk_mb' => 1]);
    }

    public function test_every_kind_of_upload_passes_and_nothing_is_left_behind(): void
    {
        $owner = User::factory()->create();

        $this->artisan('media:check')
            ->expectsOutputToContain('PASS  Pictures saved in one go')
            ->expectsOutputToContain('PASS  Files streamed in')
            ->expectsOutputToContain('PASS  Chunked uploads')
            ->expectsOutputToContain('PASS  A chunked upload stopped half-way')
            ->expectsOutputToContain('PASS  A webinar\'s video pieces')
            ->expectsOutputToContain('Every kind of upload works.')
            ->assertSuccessful();

        $this->assertSame(0, MeetMedia::count());
        $this->assertSame(0, MeetUpload::count());
        $this->assertSame([], MediaStorage::disk()->allFiles('media/'.$owner->id));
        $this->assertSame([], MediaStorage::disk()->allFiles('live'));
    }
}
