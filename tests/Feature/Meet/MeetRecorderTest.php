<?php

namespace Tests\Feature\Meet;

use App\Models\MeetRecording;
use App\Models\User;
use App\Services\Meet\MeetRooms;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Recordings\MakesRecordings;
use Tests\TestCase;

/**
 * The host's browser records the meeting and saves it only on the host's
 * computer: begin (only the room's owner, not while suspended), update while
 * it runs and once it is saved (local, with the reason when it is not in its
 * folder yet); nothing can be uploaded to the recording. And the Studio's
 * library pickers and room links.
 */
class MeetRecorderTest extends TestCase
{
    use MakesMeetings;
    use MakesRecordings;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        MeetRooms::flush();
        $this->fakeMediaDisk();
        $this->withoutAiKeys();
    }

    public function test_recording_needs_a_login(): void
    {
        $this->postJson(route('meet-rec.begin'), ['code' => 'abcdefghjk'])->assertUnauthorized();
        $this->getJson(route('meet.library'))->assertUnauthorized();
    }

    public function test_only_the_owner_records_their_room(): void
    {
        $owner = User::factory()->create();
        $room = $this->meetRoom($owner, ['title' => 'Design review']);

        $this->actingAs(User::factory()->create())->postJson(route('meet-rec.begin'), ['code' => $room->code])->assertNotFound();
        $this->assertSame(0, MeetRecording::count());

        $answer = $this->actingAs($owner)->postJson(route('meet-rec.begin'), [
            'code' => $room->code,
            'startedAtMs' => 1765000000000,
            'width' => 1280,
            'height' => 720,
        ])->assertOk()->assertJsonPath('data.status', 'recording')->json('data');

        $rec = MeetRecording::findOrFail($answer['id']);
        $this->assertSame($room->id, (int) $rec->roomId);
        $this->assertSame($owner->id, (int) $rec->usersId);
        $this->assertStringStartsWith('Design review · ', $rec->title);
        $this->assertSame(1280, (int) $rec->width);
        $this->assertSame(route('recordings.show', $rec->id), $answer['url']);
    }

    public function test_a_suspended_owner_cant_record(): void
    {
        $owner = User::factory()->suspended()->create();
        $room = $this->meetRoom($owner);

        $this->actingAs($owner)->postJson(route('meet-rec.begin'), ['code' => $room->code])->assertForbidden();
    }

    public function test_a_recording_is_updated_while_it_runs(): void
    {
        $owner = User::factory()->create();
        $room = $this->meetRoom($owner);
        $id = $this->actingAs($owner)->postJson(route('meet-rec.begin'), ['code' => $room->code])->assertOk()->json('data.id');

        $this->actingAs($owner)->postJson(route('meet-rec.update'), [
            'id' => $id,
            'status' => 'saving',
            'durationMs' => 95000,
            'speakers' => [['name' => 'Ana', 'fromMs' => 0, 'toMs' => 5000]],
        ])->assertOk()->assertJsonPath('data.status', 'saving');

        $rec = MeetRecording::findOrFail($id);
        $this->assertSame(95000, (int) $rec->durationMs);
        $this->assertSame('Ana', json_decode($rec->speakers, true)[0]['name']);

        // never ready (it has no video here); nobody else's to change
        $this->actingAs($owner)->postJson(route('meet-rec.update'), ['id' => $id, 'status' => 'ready'])->assertStatus(422);
        $this->actingAs(User::factory()->create())->postJson(route('meet-rec.update'), ['id' => $id, 'status' => 'failed'])->assertNotFound();
        $this->assertSame('saving', $rec->fresh()->status);
    }

    public function test_a_recording_is_never_uploaded(): void
    {
        $owner = User::factory()->onPlan('starter')->create();
        $room = $this->meetRoom($owner);
        $begin = $this->actingAs($owner)->postJson(route('meet-rec.begin'), ['code' => $room->code])->assertOk();
        $begin->assertJsonMissingPath('data.storage')->assertJsonMissingPath('data.ai');

        // nothing takes a file for it any more
        $video = $this->makeMedia($owner, ['kind' => 'video']);
        $this->actingAs($owner)->postJson('/meet/rec/attach', ['id' => $begin->json('data.id'), 'kind' => 'video', 'mediaId' => $video->id])->assertNotFound();
        $rec = MeetRecording::findOrFail($begin->json('data.id'));
        $this->assertNull($rec->mediaId);
        $this->assertSame('recording', $rec->status);
    }

    public function test_a_recording_saved_on_the_hosts_computer_is_listed_as_local(): void
    {
        $owner = User::factory()->create();
        $room = $this->meetRoom($owner);
        $id = $this->actingAs($owner)->postJson(route('meet-rec.begin'), ['code' => $room->code])->assertOk()->json('data.id');

        $this->actingAs($owner)->postJson(route('meet-rec.update'), ['id' => $id, 'status' => 'saving', 'durationMs' => 60000])->assertOk();
        // its folder refused it: kept in the host's browser, with the reason
        $this->actingAs($owner)->postJson(route('meet-rec.update'), ['id' => $id, 'status' => 'local', 'error' => 'Not saved in the folder “Videos” yet: the disk is full.'])
            ->assertOk()->assertJsonPath('data.status', 'local');
        $this->actingAs($owner)->postJson(route('meet-rec.update'), ['id' => $id, 'status' => 'stuck'])->assertStatus(422);
        $this->assertSame('Not saved in the folder “Videos” yet: the disk is full.', MeetRecording::findOrFail($id)->error);

        // then saved in a folder
        $this->actingAs($owner)->postJson(route('meet-rec.update'), ['id' => $id, 'status' => 'local', 'error' => ''])->assertOk();

        $rec = MeetRecording::findOrFail($id);
        $this->assertSame('local', $rec->status);
        $this->assertFalse($rec->isSaving());
        $this->assertNull($rec->error);
        $this->assertSame(60000, (int) $rec->durationMs);
        $row = $this->actingAs($owner)->getJson(route('recordings.list'))->assertOk()->json('data.rows.0');
        $this->assertSame('local', $row['status']);
        $this->actingAs($owner)->get(route('recordings.index'))->assertOk()->assertSee($rec->title)->assertSee('On your computer');
    }

    public function test_the_same_status_again_keeps_the_row_fresh(): void
    {
        $owner = User::factory()->create();
        $room = $this->meetRoom($owner);
        $id = $this->actingAs($owner)->postJson(route('meet-rec.begin'), ['code' => $room->code])->assertOk()->json('data.id');
        $this->actingAs($owner)->postJson(route('meet-rec.update'), ['id' => $id, 'status' => 'saving'])->assertOk();
        MeetRecording::whereKey($id)->update(['updated_at' => now()->subHours(2)]);

        $this->actingAs($owner)->postJson(route('meet-rec.update'), ['id' => $id, 'status' => 'saving'])->assertOk();

        $this->assertTrue(MeetRecording::find($id)->updated_at->isAfter(now()->subMinute()));
    }

    public function test_a_stale_tab_cannot_unsave_a_recording_that_is_in_the_library(): void
    {
        $owner = User::factory()->create();
        $rec = $this->makeRecording($owner);

        $this->actingAs($owner)->postJson(route('meet-rec.update'), ['id' => $rec->id, 'status' => 'failed', 'error' => 'Discarded on the host’s computer.'])
            ->assertOk()->assertJsonPath('data.status', 'ready');
        $this->actingAs($owner)->postJson(route('meet-rec.update'), ['id' => $rec->id, 'status' => 'local'])
            ->assertOk()->assertJsonPath('data.status', 'ready');

        $this->assertSame('ready', $rec->fresh()->status);
        $this->assertNull($rec->fresh()->error);
    }

    public function test_the_library_pickers_list_only_the_owners_ready_files(): void
    {
        $owner = User::factory()->create();
        $song = $this->makeMedia($owner, ['kind' => 'audio', 'name' => 'Intro song.webm']);
        $this->makeMedia($owner, ['kind' => 'video', 'name' => 'Old call.mp4']);
        $this->makeMedia($owner, ['kind' => 'audio', 'name' => 'Half uploaded.webm', 'status' => 'uploading']);
        $this->makeMedia(User::factory()->create(), ['kind' => 'audio', 'name' => 'Not mine.webm']);

        $rows = $this->actingAs($owner)->getJson(route('meet.library', ['kind' => 'audio']))->assertOk()->json('data');
        $this->assertSame(['Intro song.webm'], array_column($rows, 'name'));

        $link = $this->actingAs($owner)->getJson(route('meet.media-link', ['id' => $song->id]))->assertOk()->json('data');
        $this->assertSame('audio', $link['kind']);
        $this->assertStringContainsString('signature=', $link['url']);
        $this->actingAs(User::factory()->create())->getJson(route('meet.media-link', ['id' => $song->id]))->assertNotFound();
    }

    public function test_the_room_page_hands_out_a_fresh_csrf_token(): void
    {
        $this->actingAs(User::factory()->create())->getJson(route('meet.csrf'))
            ->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertJsonStructure(['token']);
    }
}
