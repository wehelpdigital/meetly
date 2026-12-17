<?php

namespace Tests\Feature\Media;

use App\Models\MeetMedia;
use App\Models\User;
use App\Services\Media\MediaStorage;
use App\Services\Usage\UsageMeter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Recordings\MakesRecordings;
use Tests\TestCase;

/**
 * media:forget-lost: files the database points at that are no longer in
 * storage are forgotten (library files leave the library, profile photos and
 * brand logos are cleared); files that are there are never touched, and
 * without --force nothing changes.
 */
class MediaForgetLostTest extends TestCase
{
    use MakesRecordings;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeMediaDisk();
    }

    /**
     * An account with one file of each kind still in storage and one of each lost.
     *
     * @return array{user: User, kept: MeetMedia, lost: MeetMedia, thumbless: MeetMedia, uploading: MeetMedia}
     */
    private function mixedAccount(): array
    {
        $user = User::factory()->create();
        MediaStorage::disk()->put('media/'.$user->id.'/avatars/gone.jpg', 'x');
        MediaStorage::disk()->delete('media/'.$user->id.'/avatars/gone.jpg');
        $user->forceFill([
            'avatar_path' => 'media/'.$user->id.'/avatars/gone.jpg',
            'brand' => ['name' => 'Acme', 'logoPath' => 'media/'.$user->id.'/brand/gone.png', 'primary' => '#123456'],
        ])->save();

        $kept = $this->makeMedia($user, ['kind' => 'image', 'source' => 'upload'], str_repeat('k', 300));
        $lost = $this->makeMedia($user, ['kind' => 'image', 'source' => 'upload', 'withThumb' => true], str_repeat('l', 700));
        MediaStorage::disk()->delete($lost->path);
        $thumbless = $this->makeMedia($user, ['withThumb' => true], str_repeat('t', 100));
        MediaStorage::disk()->delete($thumbless->thumbPath);
        // an upload still on its way has no file yet: never forgotten
        $uploading = $this->makeMedia($user, ['status' => 'uploading'], 'part');
        MediaStorage::disk()->delete($uploading->path);

        return compact('user', 'kept', 'lost', 'thumbless', 'uploading');
    }

    public function test_a_dry_run_changes_nothing(): void
    {
        ['user' => $user, 'lost' => $lost] = $this->mixedAccount();

        $this->artisan('media:forget-lost')
            ->expectsOutputToContain('Dry run')
            ->expectsOutputToContain('Would remove 1 library file(s) (700 B) and forget 1 thumbnail(s), 1 profile photo(s) and 1 brand logo(s).')
            ->assertSuccessful();

        $this->assertSame('active', $lost->fresh()->delete_status);
        $this->assertNotNull($user->fresh()->avatar_path);
        $this->assertNotNull($user->fresh()->brand['logoPath']);
    }

    public function test_force_forgets_only_what_is_gone(): void
    {
        ['user' => $user, 'kept' => $kept, 'lost' => $lost, 'thumbless' => $thumbless, 'uploading' => $uploading] = $this->mixedAccount();
        $meter = app(UsageMeter::class);
        $this->assertSame(1104, $meter->storageUsedBytes($user));

        $this->artisan('media:forget-lost', ['--force' => true])
            ->expectsOutputToContain('Removed 1 library file(s) (700 B)')
            ->assertSuccessful();

        $this->assertSame('deleted', $lost->fresh()->delete_status);
        $this->assertNull($lost->fresh()->thumbPath);
        $this->assertSame('active', $kept->fresh()->delete_status);
        MediaStorage::disk()->assertExists($kept->path);
        $this->assertSame('active', $thumbless->fresh()->delete_status);
        $this->assertNull($thumbless->fresh()->thumbPath);
        MediaStorage::disk()->assertExists($thumbless->path);
        $this->assertSame('active', $uploading->fresh()->delete_status);
        $this->assertSame(404, $meter->storageUsedBytes($user->fresh()));

        $user->refresh();
        $this->assertNull($user->avatar_path);
        $this->assertNull($user->brand['logoPath']);
        $this->assertSame('Acme', $user->brand['name']);
        $this->assertSame('#123456', $user->brand['primary']);
    }

    public function test_photos_and_logos_that_are_there_stay(): void
    {
        $user = User::factory()->create();
        MediaStorage::disk()->put('media/'.$user->id.'/avatars/me.jpg', 'jpeg');
        MediaStorage::disk()->put('media/'.$user->id.'/brand/logo.png', 'png');
        $user->forceFill(['avatar_path' => 'media/'.$user->id.'/avatars/me.jpg', 'brand' => ['logoPath' => 'media/'.$user->id.'/brand/logo.png']])->save();

        $this->artisan('media:forget-lost', ['--force' => true])
            ->expectsOutputToContain('Removed 0 library file(s) (0 B) and forgot 0 thumbnail(s), 0 profile photo(s) and 0 brand logo(s).')
            ->assertSuccessful();

        $user->refresh();
        $this->assertSame('media/'.$user->id.'/avatars/me.jpg', $user->avatar_path);
        $this->assertSame('media/'.$user->id.'/brand/logo.png', $user->brand['logoPath']);
    }
}
