<?php

namespace Tests\Feature\Meet;

use App\Jobs\FindClips;
use App\Jobs\SummarizeRecording;
use App\Jobs\TranscribeRecording;
use App\Models\MeetRecording;
use App\Models\User;
use App\Services\Meet\MeetRooms;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Recordings\MakesRecordings;
use Tests\TestCase;

/**
 * The host's browser records the meeting: begin (only the room's owner, not
 * while suspended), update while it runs (saved on the host's computer, then
 * uploading once the host says so, or not uploaded with the reason), attach
 * the uploaded library files (the recording becomes ready, linked to its
 * media; nothing is transcribed by itself, only the AI summary the host
 * ticked), and the Studio's library pickers and room links.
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

        $this->actingAs($owner)->postJson(route('meet-rec.attach'), ['id' => $id, 'kind' => 'audio', 'mediaId' => $audio->id])
            ->assertOk()->assertJsonPath('data.transcriptStatus', 'none');
        $this->actingAs($owner)->postJson(route('meet-rec.attach'), ['id' => $id, 'kind' => 'video', 'mediaId' => $video->id])
            ->assertOk()->assertJsonPath('data.status', 'ready');

        $rec = MeetRecording::findOrFail($id);
        $this->assertSame($video->id, (int) $rec->mediaId);
        $this->assertSame($audio->id, (int) $rec->audioMediaId);
        $this->assertSame(120000, (int) $rec->durationMs);
        $this->assertSame(1280, (int) $rec->width);

        $this->actingAs($owner)->get(route('recordings.index'))->assertOk()->assertSee($rec->title);
    }

    public function test_attaching_never_transcribes_or_starts_the_ai_by_itself(): void
    {
        Queue::fake();
        $this->withOpenAi();
        $owner = User::factory()->onPlan('starter')->create();
        // a room saved before auto transcripts were retired still says autoClips: true
        $room = $this->makeRoom($owner, ['autoClips' => true]);
        $id = $this->actingAs($owner)->postJson(route('meet-rec.begin'), ['code' => $room->code])->assertOk()->json('data.id');

        $this->actingAs($owner)->postJson(route('meet-rec.attach'), ['id' => $id, 'kind' => 'audio', 'mediaId' => $this->makeMedia($owner, ['kind' => 'audio'])->id])->assertOk();
        $this->actingAs($owner)->postJson(route('meet-rec.attach'), ['id' => $id, 'kind' => 'video', 'mediaId' => $this->makeMedia($owner)->id])
            ->assertOk()
            ->assertJsonPath('data.status', 'ready')
            ->assertJsonPath('data.transcriptStatus', 'none')
            ->assertJsonPath('data.summaryStatus', 'none')
            ->assertJsonMissingPath('data.summary');

        Queue::assertNothingPushed();
        $rec = MeetRecording::findOrFail($id);
        $this->assertSame(['none', 'none', 'none'], [$rec->transcriptStatus, $rec->aiStatus, $rec->summaryStatus]);
    }

    public function test_the_host_can_ask_for_an_ai_summary_after_the_upload(): void
    {
        Queue::fake();
        $this->withOpenAi();
        $owner = User::factory()->onPlan('starter')->create();
        $room = $this->meetRoom($owner);
        $this->actingAs($owner)->postJson(route('meet-rec.begin'), ['code' => $room->code])
            ->assertOk()->assertJsonPath('data.ai.summary', true);
        $id = MeetRecording::sole()->id;

        $this->actingAs($owner)->postJson(route('meet-rec.attach'), ['id' => $id, 'kind' => 'video', 'mediaId' => $this->makeMedia($owner)->id, 'summarize' => true])
            ->assertOk()
            ->assertJsonPath('data.status', 'ready')
            ->assertJsonPath('data.summary.queued', true)
            ->assertJsonPath('data.summaryStatus', 'queued');

        // only the summary: its job makes the transcript first, nothing else is queued
        Queue::assertPushed(SummarizeRecording::class, fn ($job) => $job->recordingId === $id);
        Queue::assertNotPushed(TranscribeRecording::class);
        Queue::assertNotPushed(FindClips::class);
        $this->assertSame('none', MeetRecording::find($id)->aiStatus);
    }

    public function test_a_plan_without_ai_summaries_still_saves_the_recording(): void
    {
        Queue::fake();
        $this->withOpenAi();
        $owner = User::factory()->create(); // Free
        $room = $this->meetRoom($owner);
        $begin = $this->actingAs($owner)->postJson(route('meet-rec.begin'), ['code' => $room->code])
            ->assertOk()->assertJsonPath('data.ai.summary', false)->json('data');
        $this->assertStringContainsString('Starter plan', $begin['ai']['why']);

        $res = $this->actingAs($owner)->postJson(route('meet-rec.attach'), ['id' => $begin['id'], 'kind' => 'video', 'mediaId' => $this->makeMedia($owner)->id, 'summarize' => true])
            ->assertOk()
            ->assertJsonPath('data.status', 'ready')
            ->assertJsonPath('data.summary.queued', false);

        $this->assertStringContainsString('Starter plan', $res->json('data.summary.message'));
        Queue::assertNothingPushed();
        $this->assertSame('none', MeetRecording::find($begin['id'])->summaryStatus);
    }

    public function test_a_recording_kept_on_the_hosts_computer_is_marked_not_uploaded(): void
    {
        $owner = User::factory()->create();
        $room = $this->meetRoom($owner);
        $id = $this->actingAs($owner)->postJson(route('meet-rec.begin'), ['code' => $room->code])->assertOk()->json('data.id');

        $this->actingAs($owner)->postJson(route('meet-rec.update'), ['id' => $id, 'status' => 'saving', 'durationMs' => 60000])->assertOk();
        $this->actingAs($owner)->postJson(route('meet-rec.update'), ['id' => $id, 'status' => 'local'])
            ->assertOk()->assertJsonPath('data.status', 'local');
        $this->actingAs($owner)->postJson(route('meet-rec.update'), ['id' => $id, 'status' => 'uploading', 'error' => ''])->assertOk();
        // the upload failed: still on the host's computer, with the reason
        $this->actingAs($owner)->postJson(route('meet-rec.update'), ['id' => $id, 'status' => 'local', 'error' => 'The connection dropped while uploading.'])
            ->assertOk()->assertJsonPath('data.status', 'local');
        $this->actingAs($owner)->postJson(route('meet-rec.update'), ['id' => $id, 'status' => 'stuck'])->assertStatus(422);

        $rec = MeetRecording::findOrFail($id);
        $this->assertSame('local', $rec->status);
        $this->assertFalse($rec->isSaving());
        $this->assertSame('The connection dropped while uploading.', $rec->error);
        $row = $this->actingAs($owner)->getJson(route('recordings.list'))->assertOk()->json('data.rows.0');
        $this->assertSame('local', $row['status']);
        $this->assertSame('The connection dropped while uploading.', $row['error']);
    }

    public function test_an_upload_in_progress_keeps_its_row_fresh(): void
    {
        $owner = User::factory()->create();
        $room = $this->meetRoom($owner);
        $id = $this->actingAs($owner)->postJson(route('meet-rec.begin'), ['code' => $room->code])->assertOk()->json('data.id');
        $this->actingAs($owner)->postJson(route('meet-rec.update'), ['id' => $id, 'status' => 'uploading'])->assertOk();
        MeetRecording::whereKey($id)->update(['updated_at' => now()->subHours(2)]);

        $this->actingAs($owner)->postJson(route('meet-rec.update'), ['id' => $id, 'status' => 'uploading'])->assertOk();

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
