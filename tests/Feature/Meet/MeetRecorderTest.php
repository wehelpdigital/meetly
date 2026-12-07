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
 * The host's browser records the meeting: begin (only the room's owner, not
 * while suspended), update while it runs, attach the uploaded library files
 * (the recording becomes ready, linked to its media), and the Studio's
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
            'status' => 'uploading',
            'durationMs' => 95000,
            'speakers' => [['name' => 'Ana', 'fromMs' => 0, 'toMs' => 5000]],
        ])->assertOk()->assertJsonPath('data.status', 'uploading');

        $rec = MeetRecording::findOrFail($id);
        $this->assertSame(95000, (int) $rec->durationMs);
        $this->assertSame('Ana', json_decode($rec->speakers, true)[0]['name']);

        // not ready before its video is attached; nobody else's to change
        $this->actingAs($owner)->postJson(route('meet-rec.update'), ['id' => $id, 'status' => 'ready'])->assertStatus(422);
        $this->actingAs(User::factory()->create())->postJson(route('meet-rec.update'), ['id' => $id, 'status' => 'failed'])->assertNotFound();
        $this->assertSame('uploading', $rec->fresh()->status);
    }

    public function test_attaching_the_uploaded_files_links_them_and_makes_it_ready(): void
    {
        $owner = User::factory()->create();
        $room = $this->meetRoom($owner);
        $id = $this->actingAs($owner)->postJson(route('meet-rec.begin'), ['code' => $room->code])->assertOk()->json('data.id');
        $video = $this->makeMedia($owner, ['kind' => 'video']);
        $audio = $this->makeMedia($owner, ['kind' => 'audio']);
        $notMine = $this->makeMedia(User::factory()->create(), ['kind' => 'video']);

        $this->actingAs($owner)->postJson(route('meet-rec.attach'), ['id' => $id, 'kind' => 'video', 'mediaId' => $notMine->id])->assertNotFound();
        $this->actingAs($owner)->postJson(route('meet-rec.attach'), ['id' => $id, 'kind' => 'video', 'mediaId' => $audio->id])->assertStatus(422);

        $this->actingAs($owner)->postJson(route('meet-rec.attach'), ['id' => $id, 'kind' => 'video', 'mediaId' => $video->id])
            ->assertOk()->assertJsonPath('data.status', 'ready');
        $this->actingAs($owner)->postJson(route('meet-rec.attach'), ['id' => $id, 'kind' => 'audio', 'mediaId' => $audio->id])
            ->assertOk()->assertJsonPath('data.transcriptStatus', 'queued');

        $rec = MeetRecording::findOrFail($id);
        $this->assertSame($video->id, (int) $rec->mediaId);
        $this->assertSame($audio->id, (int) $rec->audioMediaId);
        $this->assertSame(120000, (int) $rec->durationMs);
        $this->assertSame(1280, (int) $rec->width);

        $this->actingAs($owner)->get(route('recordings.index'))->assertOk()->assertSee($rec->title);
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
