<?php

namespace Tests\Feature\Recordings;

use App\Models\MeetRecording;
use App\Models\User;
use App\Services\Media\MediaStorage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The share page: off by default; on, anyone with the link can watch (and
 * search engines stay out unless the owner lets them in); off again, the link
 * is a 404.
 */
class RecordingShareTest extends TestCase
{
    use MakesRecordings;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeMediaDisk();
        $this->withoutAiKeys();
    }

    public function test_share_on_and_off(): void
    {
        $user = User::factory()->create(['name' => 'Ana Cruz']);
        $rec = $this->makeRecording($user, ['title' => 'Launch retro', 'notes' => json_encode(['summary' => 'We look back at the launch.', 'chapters' => [['t' => 0, 'title' => 'Hello']]])], $this->makeMedia($user, ['withThumb' => true]));

        $url = $this->actingAs($user)->postJson(route('recordings.action', ['id' => $rec->id]), ['action' => 'share'])
            ->assertOk()
            ->assertJsonPath('data.isPublic', true)
            ->assertJsonPath('data.isIndexable', false)
            ->json('data.publicUrl');
        $token = $rec->fresh()->publicToken;
        $this->assertSame(route('recordings.public', ['token' => $token]), $url);

        // a guest (not signed in) can watch; search engines are told to stay away
        auth()->logout();
        $page = $this->get($url)->assertOk()
            ->assertSee('Launch retro')
            ->assertSee('We look back at the launch.')
            ->assertSee('Shared by', false)
            ->assertSee('<meta property="og:type" content="video.other">', false)
            ->assertSee('<meta property="og:image" content="'.route('recordings.public.media', ['token' => $token, 'part' => 'thumb']).'">', false)
            ->assertSee('<meta name="robots" content="noindex, nofollow">', false);
        $this->assertStringContainsString('noindex', (string) $page->headers->get('X-Robots-Tag'));

        // the video is a fresh signed link; the poster is served
        $this->get(route('recordings.public.media', ['token' => $token]))->assertRedirect();
        $this->get(route('recordings.public.media', ['token' => $token, 'part' => 'thumb']))->assertOk();
        $this->get($url.'?embed=1')->assertOk()->assertSee('<video', false);

        // sharing off: the link is a 404
        $this->actingAs($user)->postJson(route('recordings.action', ['id' => $rec->id]), ['action' => 'unshare'])
            ->assertOk()
            ->assertJsonPath('data.isPublic', false)
            ->assertJsonPath('data.publicUrl', null);
        auth()->logout();
        $this->get($url)->assertNotFound()->assertSee('isn’t available', false);
        $this->get(route('recordings.public.media', ['token' => $token]))->assertNotFound();

        // on again: the same link works again
        $this->actingAs($user)->postJson(route('recordings.action', ['id' => $rec->id]), ['action' => 'share'])->assertOk()->assertJsonPath('data.publicUrl', $url);
    }

    public function test_search_engines_only_when_the_owner_allows_it(): void
    {
        $user = User::factory()->create();
        $rec = $this->makeRecording($user);

        $this->actingAs($user)->postJson(route('recordings.action', ['id' => $rec->id]), ['action' => 'indexable', 'on' => 1])
            ->assertStatus(422);

        $this->actingAs($user)->postJson(route('recordings.action', ['id' => $rec->id]), ['action' => 'share'])->assertOk();
        $this->actingAs($user)->postJson(route('recordings.action', ['id' => $rec->id]), ['action' => 'indexable', 'on' => 1])
            ->assertOk()
            ->assertJsonPath('data.isIndexable', true);

        auth()->logout();
        $page = $this->get($rec->fresh()->shareUrl())->assertOk()
            ->assertSee('<meta name="robots" content="index, follow, max-image-preview:large">', false)
            ->assertSee('VideoObject', false);
        $this->assertStringNotContainsString('noindex', (string) $page->headers->get('X-Robots-Tag'));
    }

    public function test_a_recording_without_its_video_cannot_be_shared(): void
    {
        $user = User::factory()->create();
        $rec = $this->makeRecording($user);
        $rec->media->removeFromLibrary();

        $this->actingAs($user)->postJson(route('recordings.action', ['id' => $rec->id]), ['action' => 'share'])->assertStatus(422);
        $this->assertFalse($rec->fresh()->isPublic);
    }

    public function test_unknown_or_other_tokens_are_a_404(): void
    {
        $this->get(route('recordings.public', ['token' => str_repeat('x', 32)]))->assertNotFound();

        $user = User::factory()->create();
        $rec = $this->makeRecording($user, ['publicToken' => str_repeat('P', 32), 'isPublic' => false]);
        $this->get(route('recordings.public', ['token' => $rec->publicToken]))->assertNotFound();
    }

    public function test_the_share_page_plays_the_edited_copy_when_chosen(): void
    {
        $user = User::factory()->create();
        $rec = $this->makeRecording($user, ['isPublic' => true, 'publicToken' => str_repeat('E', 32)]);
        $copy = $this->makeMedia($user, ['source' => 'edit', 'durationMs' => 60000]);

        $this->actingAs($user)->postJson(route('recordings.action', ['id' => $rec->id]), [
            'action' => 'edited',
            'mediaId' => $copy->id,
            'edit' => ['v' => 2, 'pieces' => [['id' => 'a', 's' => 0, 'e' => 30], ['id' => 'b', 's' => 60, 'e' => 90]], 'mutes' => [], 'blurs' => []],
        ])->assertOk()->assertJsonPath('data.editedMedia.id', $copy->id);

        $this->actingAs($user)->postJson(route('recordings.action', ['id' => $rec->id]), ['action' => 'useEdit', 'on' => 1])
            ->assertOk()
            ->assertJsonPath('data.episodeUsesEdit', true);

        $location = $this->get(route('recordings.public.media', ['token' => $rec->publicToken]))->assertRedirect()->headers->get('Location');
        $this->assertStringContainsString('/media/public/'.$copy->id.'/', (string) $location);

        // a new copy replaces the old one: the old file is deleted
        $newer = $this->makeMedia($user, ['source' => 'edit', 'durationMs' => 50000]);
        $this->actingAs($user)->postJson(route('recordings.action', ['id' => $rec->id]), ['action' => 'edited', 'mediaId' => $newer->id])->assertOk();
        $this->assertSame('deleted', $copy->fresh()->delete_status);
        MediaStorage::disk()->assertMissing($copy->path);

        // dropping the copy deletes its file; the original stays
        $this->actingAs($user)->postJson(route('recordings.action', ['id' => $rec->id]), ['action' => 'dropEdit'])
            ->assertOk()
            ->assertJsonPath('data.editedMedia', null);
        $this->assertSame('deleted', $newer->fresh()->delete_status);
        $this->assertNull(MeetRecording::find($rec->id)->editedMediaId);
        MediaStorage::disk()->assertExists($rec->media->path);
    }
}
