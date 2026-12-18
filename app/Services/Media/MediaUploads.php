<?php

namespace App\Services\Media;

use App\Models\MeetMedia;
use App\Models\MeetUpload;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Big files arrive in 8 MiB chunks (port of DS AXIS StudioUploads) (a two-minute 1080p video is 100+ MB, far
 * over any single request's limit). On the bucket each chunk becomes a part
 * of an S3 multipart upload, sent straight on, so it does not matter which
 * server a chunk lands on. On a local disk the chunks are appended to a
 * ".part" file that is renamed when the last one is in.
 *
 * Chunks carry their index: one already stored (a retry after a lost answer)
 * is acknowledged and skipped; one out of order is refused with the index the
 * server expects, one cut short is refused so it is sent again
 * (UploadRefused). Before the file is called ready its stored size is
 * checked: one that is not whole is thrown away and the upload starts over.
 */
class MediaUploads
{
    public static function begin(MeetMedia $media, int $totalBytes, string $ext): MeetUpload
    {
        $path = MediaStorage::newPath($media->usersId, $ext);
        $driver = MediaStorage::onBucket() ? 's3' : 'local';
        $chunk = self::chunkSize();
        $s3UploadId = null;

        if ($driver === 's3') {
            $res = MediaStorage::s3()->createMultipartUpload([
                'Bucket' => MediaStorage::bucket(),
                'Key' => MediaStorage::key($path),
                'ContentType' => $media->mime ?: 'application/octet-stream',
            ]);
            $s3UploadId = (string) $res['UploadId'];
        } else {
            $full = MediaStorage::localPath($path).'.part';
            File::ensureDirectoryExists(dirname($full));
            if (file_put_contents($full, '') === false) {
                throw new RuntimeException('The upload could not be started on this server\'s disk.');
            }
        }

        try {
            $media->forceFill(['path' => $path, 'status' => 'uploading'])->save();

            return MeetUpload::create([
                'usersId' => $media->usersId,
                'mediaId' => $media->id,
                'uploadKey' => Str::random(48),
                'driver' => $driver,
                'path' => $path,
                's3UploadId' => $s3UploadId,
                'parts' => [],
                'chunkSize' => $chunk,
                'totalBytes' => $totalBytes,
                'receivedBytes' => 0,
                'nextPart' => 1,
                'status' => 'open',
                'expiresAt' => now()->addHours((int) 24),
                'delete_status' => 'active',
            ]);
        } catch (\Throwable $e) {
            self::discardStarted($driver, $path, $s3UploadId);

            throw $e;
        }
    }

    /** The bytes in each chunk but the last: a bucket takes parts of at least 5 MiB. */
    public static function chunkSize(): int
    {
        return MediaStorage::onBucket()
            ? max(5, (int) config('meetly.media.chunk_mb', 5)) * 1024 * 1024
            : max(1, (int) config('meetly.media.local_chunk_mb', 2)) * 1024 * 1024;
    }

    /** An upload begun in storage that could not be written down is not left behind there. */
    private static function discardStarted(string $driver, string $path, ?string $s3UploadId): void
    {
        try {
            if ($driver === 's3' && $s3UploadId) {
                MediaStorage::s3()->abortMultipartUpload(['Bucket' => MediaStorage::bucket(), 'Key' => MediaStorage::key($path), 'UploadId' => $s3UploadId]);
            } else {
                @unlink(MediaStorage::localPath($path).'.part');
            }
        } catch (\Throwable $e) {
            // The bucket forgets abandoned parts by itself in time.
        }
    }

    /** Stores chunk $index (0-based). Returns the bytes received so far. */
    public static function chunk(MeetUpload $u, int $index, string $bytes): int
    {
        if ($u->status !== 'open') {
            throw new RuntimeException('This upload is already '.$u->status.'.');
        }
        $partNumber = $index + 1;
        if ($partNumber < $u->nextPart) {
            return (int) $u->receivedBytes; // already stored: a retry
        }
        if ($partNumber !== $u->nextPart) {
            throw new UploadRefused('Chunk '.$index.' came out of order (expected '.($u->nextPart - 1).').', 409, $u->nextPart - 1);
        }
        $last = $partNumber === $u->totalParts();
        $expected = $last ? $u->totalBytes - ($u->chunkSize * $index) : $u->chunkSize;
        if (strlen($bytes) !== $expected) {
            throw new UploadRefused('Chunk '.$index.' arrived cut short ('.strlen($bytes).' of '.$expected.' bytes).', 503);
        }

        $parts = (array) $u->parts;
        if ($u->driver === 's3') {
            $res = MediaStorage::s3()->uploadPart([
                'Bucket' => MediaStorage::bucket(),
                'Key' => MediaStorage::key($u->path),
                'UploadId' => $u->s3UploadId,
                'PartNumber' => $partNumber,
                'Body' => $bytes,
            ]);
            $parts[] = ['PartNumber' => $partNumber, 'ETag' => (string) $res['ETag']];
        } else {
            $full = MediaStorage::localPath($u->path).'.part';
            if (file_put_contents($full, $bytes, FILE_APPEND | LOCK_EX) === false) {
                throw new RuntimeException('The chunk could not be written to this server\'s disk.');
            }
        }

        // Moved on only if nobody else did meanwhile (two tabs, a double send).
        $received = (int) $u->receivedBytes + strlen($bytes);
        $moved = MeetUpload::where('id', $u->id)->where('nextPart', $partNumber)
            ->update(['nextPart' => $partNumber + 1, 'receivedBytes' => $received, 'parts' => json_encode($parts), 'updated_at' => now()]);
        if ($moved !== 1) {
            throw new RuntimeException('This chunk was stored twice at the same time; refresh and upload again.');
        }
        $u->forceFill(['nextPart' => $partNumber + 1, 'receivedBytes' => $received, 'parts' => $parts]);

        return $received;
    }

    /** Closes the upload; the media is "ready" with its path and size. */
    public static function finish(MeetUpload $u, array $media = []): MeetMedia
    {
        if ($u->status !== 'open') {
            throw new RuntimeException('This upload is already '.$u->status.'.');
        }
        if ((int) $u->receivedBytes !== (int) $u->totalBytes) {
            throw new RuntimeException('Only '.$u->receivedBytes.' of '.$u->totalBytes.' bytes arrived; the upload is not complete.');
        }

        if ($u->driver === 's3') {
            $parts = collect((array) $u->parts)->sortBy('PartNumber')->values()->all();
            MediaStorage::s3()->completeMultipartUpload([
                'Bucket' => MediaStorage::bucket(),
                'Key' => MediaStorage::key($u->path),
                'UploadId' => $u->s3UploadId,
                'MultipartUpload' => ['Parts' => $parts],
            ]);
            $stored = MediaStorage::size($u->path);
            if ($stored === 0) {
                usleep(500000); // the bucket's answer about a file it just put together can lag
                $stored = MediaStorage::size($u->path);
            }
            if ($stored !== (int) $u->totalBytes) {
                MediaStorage::delete($u->path);
                self::notWhole($u, $stored);
            }
        } else {
            $full = MediaStorage::localPath($u->path);
            clearstatcache(true, $full.'.part');
            $stored = is_file($full.'.part') ? (int) filesize($full.'.part') : 0;
            if ($stored !== (int) $u->totalBytes) {
                @unlink($full.'.part');
                self::notWhole($u, $stored);
            }
            if (! @rename($full.'.part', $full)) {
                throw new RuntimeException('The uploaded file could not be put in place.');
            }
        }

        $u->forceFill(['status' => 'done'])->save();
        $file = $u->media;
        $file->forceFill(array_merge([
            'path' => $u->path,
            'sizeBytes' => $u->totalBytes,
            'status' => 'ready',
        ], $media))->save();

        return $file;
    }

    /**
     * The stored file is not the size that was sent (a chunk lost on a server
     * that restarted, say): the upload is closed and the browser starts over.
     */
    private static function notWhole(MeetUpload $u, int $stored): never
    {
        $u->forceFill(['status' => 'aborted'])->save();
        $media = $u->media;
        if ($media && $media->status === 'uploading') {
            $media->forceFill(['status' => 'failed', 'delete_status' => 'deleted'])->save();
        }

        throw new UploadRefused('The stored copy came out '.$stored.' of '.$u->totalBytes.' bytes, so it was thrown away. Uploading again from the start.', 410, null, true);
    }

    public static function abort(MeetUpload $u): void
    {
        if ($u->status === 'open') {
            self::discardStarted($u->driver, $u->path, $u->s3UploadId);
        }
        $u->forceFill(['status' => 'aborted'])->save();
        $media = $u->media;
        if ($media && $media->status === 'uploading') {
            $media->forceFill(['status' => 'failed', 'delete_status' => 'deleted'])->save();
        }
    }

    /** Uploads nobody finished, thrown away (meet:prune). Returns how many. */
    public static function abortExpired(): int
    {
        $n = 0;
        MeetUpload::where('status', 'open')->where('expiresAt', '<', now())->limit(50)->get()
            ->each(function (MeetUpload $u) use (&$n) {
                self::abort($u);
                $n++;
            });

        return $n;
    }
}
