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
 * The recordings list and the recording page: only the owner's recordings
 * show, anyone else's is a 404; renaming; deleting. Recordings are saved on
 * the host's computer, so there is no player, transcript, AI, clips or share
 * page any more, and the video editor opens the file on that computer
 * (VideoEditorTest).
 */
class RecordingLibraryTest extends TestCase
{
    use MakesRecordings;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeMediaDisk();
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
        $this->assertSame('uploaded', $rows[0]['status']);
    }

    public function test_an_empty_library_says_how_to_record(): void
    {
        $this->actingAs(User::factory()->create())->get(route('recordings.index'))
            ->assertOk()
            ->assertSee('No recordings yet')
            ->assertSee('Start a meeting and press');
    }

    public function test_a_recording_kept_on_the_computer_says_where_it_is(): void
    {
        $user = User::factory()->create();
        $rec = $this->makeRecording($user, ['title' => 'Coaching session', 'status' => 'local', 'mediaId' => null, 'durationMs' => 3_725_000]);

        $this->actingAs($user)->get(route('recordings.show', ['id' => $rec->id]))
            ->assertOk()
            ->assertSee('Coaching session')
            ->assertSee('Saved on your computer.')
            // it plays here from this computer: its file found by meet-rec-files.js, or chosen
            ->assertSee('data-rec-play', false)
            ->assertSee('meet-app/js/meet-rec-files.js', false)
            ->assertSee('Choose the file')
            // and a picture of the moment it shows can be saved
            ->assertSee('data-rec-snap', false)
            ->assertSee('meet-app/js/meet-snap.js', false)
            ->assertDontSee('Transcript')
            ->assertDontSee('AI summary')
            ->assertDontSee('Highlight clips')
            ->assertDontSee('Edit a copy')
            ->assertDontSee('Share page');
        $this->actingAs($user)->getJson(route('recordings.data', ['id' => $rec->id]))
            ->assertOk()
            ->assertJsonPath('data.title', 'Coaching session')
            ->assertJsonPath('data.state', 'local')
            ->assertJsonPath('data.duration', '1:02:05')
            ->assertJsonPath('data.room.title', 'Weekly team sync')
            ->assertJsonPath('data.download', null);
    }

    public function test_the_list_looks_for_each_recording_s_file_on_this_computer(): void
    {
        $user = User::factory()->create();
        $startedAtMs = 1_798_000_000_000;
        $this->makeRecording($user, ['title' => 'Coaching session', 'status' => 'local', 'mediaId' => null, 'startedAtMs' => $startedAtMs, 'durationMs' => 3_725_000]);

        $this->actingAs($user)->get(route('recordings.index'))
            ->assertOk()
            ->assertSee('meet-app/js/meet-rec-files.js', false)
            ->assertSee('Find it')
            ->assertSee('data-play-rec', false)
            ->assertSee('data-play-snap', false);

        // the page finds the file by the name the recorder gave it (the title and the time it started) and by how long it is
        $row = $this->actingAs($user)->getJson(route('recordings.list'))->assertOk()->json('data.rows.0');
        $this->assertSame(
            ['Coaching session', 'local', intdiv($startedAtMs, 1000), 3_725_000],
            [$row['title'], $row['status'], $row['ts'], $row['durationMs']],
        );
    }

    public function test_one_uploaded_before_can_be_downloaded_while_its_file_is_there(): void
    {
        $user = User::factory()->create();
        $rec = $this->makeRecording($user, ['title' => 'Old upload'], $this->makeMedia($user, [], str_repeat('v', 2048)));

        $this->actingAs($user)->getJson(route('recordings.data', ['id' => $rec->id]))
            ->assertOk()
            ->assertJsonPath('data.state', 'uploaded')
            ->assertJsonPath('data.download.size', '2.0 KB');

        MeetMedia::whereKey($rec->mediaId)->update(['delete_status' => 'deleted']);
        $this->actingAs($user)->getJson(route('recordings.data', ['id' => $rec->id]))
            ->assertOk()
            ->assertJsonPath('data.download', null);
    }

    public function test_the_removed_features_addresses_are_gone(): void
    {
        $user = User::factory()->create();
        $rec = $this->makeRecording($user, ['isPublic' => true, 'publicToken' => str_repeat('T', 32)]);

        $this->actingAs($user)->get('/recordings/'.$rec->id.'/edit')->assertNotFound();
        $this->actingAs($user)->postJson('/recordings/'.$rec->id.'/clips', ['startSec' => 1, 'endSec' => 5])->assertNotFound();
        $this->get('/r/'.str_repeat('T', 32))->assertNotFound();
        foreach (['transcribe', 'summarize', 'findClips', 'share'] as $action) {
            $this->actingAs($user)->postJson(route('recordings.action', ['id' => $rec->id]), ['action' => $action])
                ->assertStatus(422)
                ->assertJsonPath('message', 'Unknown action.');
        }
    }

    public function test_someone_elses_recording_is_a_404(): void
    {
        $owner = User::factory()->create();
        $rec = $this->makeRecording($owner);
        $intruder = User::factory()->create();

        $this->actingAs($intruder)->get(route('recordings.show', ['id' => $rec->id]))->assertNotFound();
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
}
