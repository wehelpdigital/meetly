<?php

namespace App\Console\Commands;

use App\Models\MeetMedia;
use App\Models\User;
use App\Services\Media\MediaStorage;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;

/**
 * Forgets files the database points at that are no longer in storage, so
 * nothing shows as a broken picture or a dead download: uploads made before
 * production had its storage bucket lived on a temporary disk and were lost.
 *
 *   - a ready library file (Studio pictures, videos and music, slides,
 *     sponsor logos, chat files, older recordings and clips) whose file is
 *     gone leaves the library (delete_status deleted), which frees its share
 *     of the plan's storage; a thumbnail that is gone is forgotten;
 *   - a profile photo or a brand logo that is gone is forgotten.
 *
 * Without --force it only reports what it would do.
 */
#[Signature('media:forget-lost {--force : Make the changes (without it, only report what would change)}')]
#[Description('Forget library files, thumbnails, profile photos and brand logos whose files are no longer in storage')]
class MediaForgetLost extends Command
{
    public function handle(): int
    {
        $apply = (bool) $this->option('force');
        $this->info($apply ? 'Forgetting files that are no longer in storage…' : 'Dry run (add --force to make the changes):');

        [$files, $bytes, $thumbs] = $this->library($apply);
        [$photos, $logos] = $this->accounts($apply);

        $this->line(($apply ? 'Removed ' : 'Would remove ').$files.' library file(s) ('.MediaStorage::humanBytes($bytes).') and '.($apply ? 'forgot ' : 'forget ')
            .$thumbs.' thumbnail(s), '.$photos.' profile photo(s) and '.$logos.' brand logo(s).');

        return self::SUCCESS;
    }

    /**
     * Ready library files whose file is gone, and thumbnails that are gone.
     *
     * @return array{0: int, 1: int, 2: int} files, their bytes, thumbnails
     */
    private function library(bool $apply): array
    {
        $files = 0;
        $bytes = 0;
        $thumbs = 0;
        MeetMedia::active()->where('status', 'ready')->whereNotNull('path')
            ->chunkById(200, function (Collection $rows) use ($apply, &$files, &$bytes, &$thumbs): void {
                foreach ($rows as $media) {
                    if (! $this->exists($media->path)) {
                        $files++;
                        $bytes += (int) $media->sizeBytes;
                        $this->line('  file #'.$media->id.' ('.$media->kind.', '.$media->source.', user '.$media->usersId.'): '.$media->name);
                        if ($apply) {
                            $media->forceFill(['delete_status' => 'deleted', 'thumbPath' => null])->save();
                        }

                        continue;
                    }
                    if ($media->thumbPath && ! $this->exists($media->thumbPath)) {
                        $thumbs++;
                        if ($apply) {
                            $media->forceFill(['thumbPath' => null])->save();
                        }
                    }
                }
            });

        return [$files, $bytes, $thumbs];
    }

    /**
     * Profile photos and brand logos whose file is gone.
     *
     * @return array{0: int, 1: int} photos, logos
     */
    private function accounts(bool $apply): array
    {
        $photos = 0;
        $logos = 0;
        User::query()->where(fn ($q) => $q->whereNotNull('avatar_path')->orWhereNotNull('brand'))
            ->chunkById(200, function (Collection $users) use ($apply, &$photos, &$logos): void {
                foreach ($users as $user) {
                    $changes = [];
                    if ($user->avatar_path && ! $this->exists($user->avatar_path)) {
                        $photos++;
                        $changes['avatar_path'] = null;
                        $this->line('  profile photo of user '.$user->id);
                    }
                    $brand = (array) $user->brand;
                    if (! empty($brand['logoPath']) && ! $this->exists((string) $brand['logoPath'])) {
                        $logos++;
                        $brand['logoPath'] = null;
                        $changes['brand'] = $brand;
                        $this->line('  brand logo of user '.$user->id);
                    }
                    if ($apply && $changes) {
                        $user->forceFill($changes)->save();
                    }
                }
            });

        return [$photos, $logos];
    }

    private function exists(string $path): bool
    {
        return MediaStorage::disk()->exists($path);
    }
}
