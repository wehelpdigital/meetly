<?php

namespace Tests\Feature\Recordings;

use App\Models\MeetClip;
use App\Models\MeetMedia;
use App\Models\User;
use App\Services\Media\MediaStorage;
use App\Services\Usage\UsageMeter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The library and the recording page: only the owner's recordings show,
 * anyone else's is a 404; renaming; deleting frees the storage.
 */
class RecordingLibraryTest extends TestCase
{
    use MakesRecordings;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeMediaDisk();
        $this->withoutAiKeys();
    }

    public function test_guests_are_sent_to_log_in(): void
    {
        $this->get(route('recordings.index'))->assertRedirect(route('login'));
        $this->get(route('recordings.show', ['id' => 1]))->assertRedirect(route('login'));
    }

    public function test_the_library_lists_only_the_users_own_recordings(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $this->makeRecording($user, ['title' => 'Our product review']);
        $this->makeRecording($other, ['title' => 'Somebody else’s call']);
        $this->makeRecording($user, ['title' => 'Deleted one', 'delete_status' => 'deleted']);

        $this->actingAs($user)->get(route('recordings.index'))
            ->assertOk()
            ->assertSee('Our product review')
            ->assertDontSee('Somebody else’s call')
            ->assertDontSee('Deleted one');

        $rows = $this->actingAs($user)->getJson(route('recordings.list'))->assertOk()->json('data.rows');
        $this->assertCount(1, $rows);
        $this->assertSame('Our product review', $rows[0]['title']);
        $this->assertSame('ready', $rows[0]['status']);
    }

    public function test_an_empty_library_says_how_to_record(): void
    {
        $this->actingAs(User::factory()->create())->get(route('recordings.index'))
            ->assertOk()
            ->assertSee('No recordings yet')
            ->assertSee('Start a meeting and press');
    }

    public function test_the_owner_sees_the_recording_page_and_its_data(): void
    {
        $user = User::factory()->create();
        $rec = $this->makeRecording($user, ['title' => 'Coaching session']);

        $this->actingAs($user)->get(route('recordings.show', ['id' => $rec->id]))->assertOk()->assertSee('Coaching session');
        $this->actingAs($user)->getJson(route('recordings.data', ['id' => $rec->id]))
            ->assertOk()
            ->assertJsonPath('data.recording.title', 'Coaching session')
            ->assertJsonPath('data.video.id', $rec->mediaId)
            ->assertJsonPath('data.ai.configured', false);
    }

    public function test_someone_elses_recording_is_a_404(): void
    {
        $owner = User::factory()->create();
        $rec = $this->makeRecording($owner);
        $intruder = User::factory()->create();

        $this->actingAs($intruder)->get(route('recordings.show', ['id' => $rec->id]))->assertNotFound();
        $this->actingAs($intruder)->get(route('recordings.edit', ['id' => $rec->id]))->assertNotFound();
        $this->actingAs($intruder)->getJson(route('recordings.data', ['id' => $rec->id]))->assertNotFound();
        $this->actingAs($intruder)->postJson(route('recordings.action', ['id' => $rec->id]), ['action' => 'rename', 'title' => 'Mine now'])->assertNotFound();
        $this->actingAs($intruder)->postJson(route('recordings.action', ['id' => $rec->id]), ['action' => 'delete'])->assertNotFound();
        $this->assertSame('Weekly team sync', $rec->fresh()->title);
        $this->assertSame('active', $rec->fresh()->delete_status);
    }

    public function test_rename(): void
    {
        $user = User::factory()->create();
        $rec = $this->makeRecording($user);

        $this->actingAs($user)->postJson(route('recordings.action', ['id' => $rec->id]), ['action' => 'rename', 'title' => '  Q3 planning  '])
            ->assertOk()
            ->assertJsonPath('data.title', 'Q3 planning');
        $this->assertSame('Q3 planning', $rec->fresh()->title);

        $this->actingAs($user)->postJson(route('recordings.action', ['id' => $rec->id]), ['action' => 'rename', 'title' => ''])
            ->assertStatus(422)
            ->assertJsonPath('success', false);
        $this->actingAs($user)->postJson(route('recordings.action', ['id' => $rec->id]), ['action' => 'rename', 'title' => str_repeat('a', 151)])
            ->assertStatus(422);
        $this->assertSame('Q3 planning', $rec->fresh()->title);
    }

    public function test_deleting_a_recording_deletes_its_files_and_frees_the_storage(): void
    {
        $user = User::factory()->create();
        $video = $this->makeMedia($user, ['withThumb' => true], str_repeat('v', 5000));
        $audio = $this->makeMedia($user, ['kind' => 'audio'], str_repeat('a', 1000));
        $copy = $this->makeMedia($user, ['source' => 'edit'], str_repeat('e', 3000));
        $clipFile = $this->makeMedia($user, ['source' => 'clip'], str_repeat('c', 700));
        $keep = $this->makeMedia($user, ['source' => 'upload'], str_repeat('k', 400));
        $rec = $this->makeRecording($user, ['audioMediaId' => $audio->id, 'editedMediaId' => $copy->id, 'isPublic' => true, 'publicToken' => str_repeat('T', 32)], $video);
        $clip = $this->makeClip($rec, ['mediaId' => $clipFile->id, 'status' => 'made']);
        $meter = app(UsageMeter::class);
        $this->assertSame(10100, $meter->storageUsedBytes($user));

        $this->actingAs($user)->postJson(route('recordings.action', ['id' => $rec->id]), ['action' => 'delete'])
            ->assertOk()
            ->assertJsonPath('data.redirect', route('recordings.index'))
            ->assertJsonPath('data.freedBytes', 9700);

        $rec->refresh();
        $this->assertSame('deleted', $rec->delete_status);
        $this->assertFalse($rec->isPublic);
        $this->assertSame('deleted', MeetClip::find($clip->id)->delete_status);
        foreach ([$video, $audio, $copy, $clipFile] as $media) {
            $this->assertSame('deleted', MeetMedia::find($media->id)->delete_status);
            MediaStorage::disk()->assertMissing($media->path);
        }
        MediaStorage::disk()->assertMissing($video->thumbPath);
        // other library files stay
        MediaStorage::disk()->assertExists($keep->path);
        $this->assertSame(400, $meter->storageUsedBytes($user));

        $this->actingAs($user)->get(route('recordings.show', ['id' => $rec->id]))->assertNotFound();
        $this->get(route('recordings.public', ['token' => str_repeat('T', 32)]))->assertNotFound();
    }

    public function test_deleting_never_touches_another_users_files(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $theirs = $this->makeMedia($other);
        // a recording pointing at a file that is not the owner's (should never happen; must stay safe)
        $rec = $this->makeRecording($user, ['editedMediaId' => $theirs->id]);

        $this->actingAs($user)->postJson(route('recordings.action', ['id' => $rec->id]), ['action' => 'delete'])->assertOk();

        $this->assertSame('active', $theirs->fresh()->delete_status);
        MediaStorage::disk()->assertExists($theirs->path);
    }

    public function test_clips_by_hand_and_their_saved_files(): void
    {
        $user = User::factory()->create();
        $rec = $this->makeRecording($user);

        $id = $this->actingAs($user)->postJson(route('recordings.clips.save', ['id' => $rec->id]), ['startSec' => 12, 'endSec' => 42, 'title' => 'Best tip', 'hashtags' => 'tips meetly'])
            ->assertOk()
            ->assertJsonPath('data.title', 'Best tip')
            ->assertJsonPath('data.hashtags', '#tips #meetly')
            ->json('data.id');

        $this->actingAs($user)->postJson(route('recordings.clips.save', ['id' => $rec->id]), ['startSec' => 50, 'endSec' => 40])->assertStatus(422);
        $this->actingAs($user)->postJson(route('recordings.clips.save', ['id' => $rec->id]), ['startSec' => 100, 'endSec' => 300])->assertStatus(422);

        // the clip cut in the browser and uploaded (source "clip")
        $file = $this->makeMedia($user, ['source' => 'clip', 'durationMs' => 30000]);
        $this->actingAs($user)->postJson(route('recordings.clips.action', ['id' => $rec->id, 'clip' => $id]), ['action' => 'made', 'mediaId' => $file->id])
            ->assertOk()
            ->assertJsonPath('data.status', 'made')
            ->assertJsonPath('data.file.id', $file->id);

        // another user's file cannot be linked
        $theirs = $this->makeMedia(User::factory()->create());
        $this->actingAs($user)->postJson(route('recordings.clips.action', ['id' => $rec->id, 'clip' => $id]), ['action' => 'made', 'mediaId' => $theirs->id])->assertNotFound();

        // a video cut at times the clip no longer has (Save, then Save as video at once) is refused and deleted
        $stale = $this->makeMedia($user, ['source' => 'clip', 'durationMs' => 90000]);
        $this->actingAs($user)->postJson(route('recordings.clips.action', ['id' => $rec->id, 'clip' => $id]), ['action' => 'made', 'mediaId' => $stale->id])
            ->assertStatus(422)
            ->assertJsonPath('message', 'The clip changed while its video was being made. Press Save as video again.');
        $this->assertSame('deleted', $stale->fresh()->delete_status);
        MediaStorage::disk()->assertMissing($stale->path);
        $this->assertSame($file->id, MeetClip::find($id)->mediaId);

        // deleting the clip deletes its file
        $this->actingAs($user)->postJson(route('recordings.clips.action', ['id' => $rec->id, 'clip' => $id]), ['action' => 'delete'])->assertOk();
        $this->assertSame('deleted', MeetClip::find($id)->delete_status);
        $this->assertSame('deleted', $file->fresh()->delete_status);
        MediaStorage::disk()->assertMissing($file->path);
    }
}
