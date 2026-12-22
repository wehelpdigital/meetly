<?php

namespace Tests\Feature\Recordings;

use App\Models\MeetMedia;
use App\Models\MeetRoom;
use App\Models\User;
use App\Services\Media\MediaStorage;
use App\Services\Usage\UsageMeter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Videos put online: a library video gets a link anyone can watch it at
 * (/v/{token}, never in search, framed only by Meetly) and a player any
 * website may show (/embed/v/{token}); no sign-in to watch; any plan may do
 * it; deleting it frees its space and its link stops working, unless a
 * pre-recorded webinar still plays it.
 */
class OnlineVideosTest extends TestCase
{
    use MakesRecordings;
    use RefreshDatabase;

    private const BYTES = 'the bytes of a short video, for the player';

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeMediaDisk();
    }

    /** A Free account's video, already online. */
    private function onlineVideo(?User $owner = null): MeetMedia
    {
        $owner ??= User::factory()->create();
        $video = $this->makeMedia($owner, ['name' => 'Spring launch.mp4'], self::BYTES);
        $video->forceFill(['shareToken' => Str::random(32)])->save();

        return $video;
    }

    public function test_guests_cannot_put_videos_online_or_delete_them(): void
    {
        $this->postJson(route('videos.store'), ['media' => 1])->assertUnauthorized();
        $this->deleteJson(route('videos.destroy', ['id' => 1]))->assertUnauthorized();
    }

    public function test_any_plan_puts_its_own_video_online_and_keeps_its_link(): void
    {
        $owner = User::factory()->create();
        $video = $this->makeMedia($owner, ['name' => 'Spring launch.mp4', 'meta' => ['recordingId' => 7]]);

        $first = $this->actingAs($owner)->postJson(route('videos.store'), ['media' => $video->id])
            ->assertOk()
            ->assertJsonPath('message', 'It’s online. Anyone with the link can watch it.')
            ->assertJsonPath('data.id', $video->id)
            ->assertJsonPath('data.recordingId', 7)
            ->json('data');
        $token = $video->fresh()->shareToken;
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9]{32}$/', (string) $token);
        $this->assertSame(route('video.show', $token), $first['watchUrl']);
        $this->assertSame(route('video.embed', $token), $first['embedUrl']);

        // putting it online again keeps the link already shared
        $this->actingAs($owner)->postJson(route('videos.store'), ['media' => $video->id])->assertOk()->assertJsonPath('data.watchUrl', $first['watchUrl']);
        $this->assertSame($token, $video->fresh()->shareToken);
    }

    public function test_only_the_owners_own_ready_videos_go_online(): void
    {
        $owner = User::factory()->create();
        $someoneElses = $this->makeMedia(User::factory()->create());
        $picture = $this->makeMedia($owner, ['kind' => 'image', 'mime' => 'image/png']);
        $deleted = $this->makeMedia($owner, ['delete_status' => 'deleted']);
        $halfUploaded = $this->makeMedia($owner, ['status' => 'uploading']);

        foreach ([$someoneElses, $picture, $deleted, $halfUploaded] as $media) {
            $this->actingAs($owner)->postJson(route('videos.store'), ['media' => $media->id])->assertNotFound();
            $this->assertNull($media->fresh()->shareToken);
        }
        $this->actingAs($owner)->postJson(route('videos.store'), ['media' => 'nope'])->assertNotFound();
    }

    public function test_anyone_with_the_link_watches_it_and_search_engines_do_not_list_it(): void
    {
        $video = $this->onlineVideo();

        $page = $this->get(route('video.show', $video->shareToken))
            ->assertOk()
            ->assertSee('Spring launch')
            ->assertSee(route('video.file', $video->shareToken), false)
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
            ->assertHeader('Content-Security-Policy', "frame-ancestors 'self'")
            ->assertHeader('X-Frame-Options', 'SAMEORIGIN');
        $this->assertSame(route('video.embed', $video->shareToken), $page->viewData('embedUrl'));

        $this->get(route('video.file', $video->shareToken))
            ->assertOk()
            ->assertHeader('Content-Type', 'video/mp4')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow');
    }

    public function test_the_file_plays_in_parts_so_the_player_can_skip_ahead(): void
    {
        $video = $this->onlineVideo();

        $part = $this->get(route('video.file', $video->shareToken), ['Range' => 'bytes=4-8']);

        $part->assertStatus(206)->assertHeader('Content-Range', 'bytes 4-8/'.strlen(self::BYTES));
        $this->assertSame(substr(self::BYTES, 4, 5), $part->streamedContent());
    }

    public function test_the_player_alone_can_be_shown_on_any_website(): void
    {
        $video = $this->onlineVideo();

        $embed = $this->get(route('video.embed', $video->shareToken))
            ->assertOk()
            ->assertSee('Spring launch')
            ->assertSee(route('video.file', $video->shareToken), false)
            ->assertHeader('Content-Security-Policy', 'frame-ancestors *')
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        $this->assertFalse($embed->headers->has('X-Frame-Options'));
    }

    public function test_a_wrong_link_or_one_whose_video_or_owner_has_gone_finds_nothing(): void
    {
        $this->get('/v/'.Str::random(32))->assertNotFound();
        $this->get('/embed/v/'.Str::random(32))->assertNotFound();
        $this->get('/v/too-short')->assertNotFound();

        $gone = $this->onlineVideo();
        $gone->removeFromLibrary();
        $this->get(route('video.show', $gone->shareToken))->assertNotFound();
        $this->get(route('video.file', $gone->shareToken))->assertNotFound();

        $suspended = $this->onlineVideo(User::factory()->suspended()->create());
        $this->get(route('video.show', $suspended->shareToken))->assertNotFound();
        $this->get(route('video.embed', $suspended->shareToken))->assertNotFound();
        $this->get(route('video.file', $suspended->shareToken))->assertNotFound();
    }

    public function test_deleting_it_frees_its_space_and_its_link_stops_working(): void
    {
        $owner = User::factory()->create();
        $video = $this->onlineVideo($owner);
        $usage = app(UsageMeter::class);
        $this->assertSame(strlen(self::BYTES), $usage->storageUsedBytes($owner));

        $this->actingAs(User::factory()->create())->deleteJson(route('videos.destroy', ['id' => $video->id]))->assertNotFound();

        $this->actingAs($owner)->deleteJson(route('videos.destroy', ['id' => $video->id]))
            ->assertOk()
            ->assertJsonPath('data.freedBytes', strlen(self::BYTES))
            ->assertJsonPath('message', fn (string $message) => str_starts_with($message, 'Deleted. Its link no longer works (') && str_ends_with($message, ' freed).'));

        $this->assertSame('deleted', $video->fresh()->delete_status);
        MediaStorage::disk()->assertMissing($video->path);
        $this->assertSame(0, $usage->storageUsedBytes($owner));
        $this->get(route('video.show', $video->shareToken))->assertNotFound();
    }

    public function test_a_video_a_webinar_will_play_cannot_be_deleted_until_it_is_over(): void
    {
        $owner = User::factory()->onPlan('starter')->create();
        $video = $this->onlineVideo($owner);
        $room = $this->makeRoom($owner);
        $room->forceFill([
            'title' => 'Spring launch webinar', 'mode' => 'webinar', 'webinarKind' => 'recorded', 'videoMediaId' => $video->id,
            'videoSeconds' => 120, 'durationMinutes' => 2, 'scheduledAt' => now()->addDay(),
        ])->save();

        $this->actingAs($owner)->deleteJson(route('videos.destroy', ['id' => $video->id]))
            ->assertStatus(409)
            ->assertJsonPath('message', fn (string $message) => str_contains($message, 'Your webinar “Spring launch webinar”') && str_contains($message, 'plays this video'));
        $this->assertSame('active', $video->fresh()->delete_status);
        $this->get(route('video.show', $video->shareToken))->assertOk();

        MeetRoom::whereKey($room->id)->update(['delete_status' => 'deleted']);
        $this->actingAs($owner)->deleteJson(route('videos.destroy', ['id' => $video->id]))->assertOk();
    }

    public function test_the_recordings_page_lists_the_videos_online_and_where_to_put_more(): void
    {
        $owner = User::factory()->create();
        $recording = $this->makeRecording($owner, ['title' => 'Coaching call', 'mediaId' => null, 'status' => 'local']);
        $copy = $this->onlineVideo($owner);
        $copy->forceFill(['meta' => ['recordingId' => $recording->id]])->save();
        $this->onlineVideo(User::factory()->create());
        $this->makeMedia($owner, ['name' => 'Not shared.mp4']);

        $page = $this->actingAs($owner)->get(route('recordings.index'))->assertOk()->assertSee('data-online-tab', false);
        $this->assertSame([$copy->id], array_column($page->viewData('online'), 'id'));
        $put = $page->viewData('putOnline');
        $this->assertSame(route('videos.store'), $put['store']);
        $this->assertSame(route('billing.index').'#storage', $put['storageUrl']);
        $this->assertSame(app(UsageMeter::class)->storageUsedBytes($owner), $put['used']);
        $this->assertGreaterThan(0, $put['used']);
        $this->assertSame(app(UsageMeter::class)->storageCapBytes($owner), $put['cap']);

        // the recording's own page links to its copy online
        $config = $this->actingAs($owner)->get(route('recordings.show', ['id' => $recording->id]))->assertOk()->viewData('config');
        $this->assertSame($copy->watchUrl(), $config['online']['watchUrl']);
        $this->assertSame(route('videos.store'), $config['putOnline']['store']);
    }

    public function test_the_editor_offers_to_put_what_it_saves_online(): void
    {
        $owner = User::factory()->create();

        $online = $this->actingAs($owner)->get(route('editor', ['frame' => 1]))->assertOk()->viewData('config')['online'];

        $this->assertSame(route('videos.store'), $online['store']);
        $this->assertSame(route('media.upload.start'), $online['routes']['uploadStart']);
        $this->assertSame(route('recordings.index').'#online', $online['list']);
    }
}
