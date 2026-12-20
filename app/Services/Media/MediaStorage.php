<?php

namespace App\Services\Media;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Where Meetly's library files live (port of DS AXIS's StudioStorage): the
 * media disk = MEDIA_DISK, or the app's default disk (a local folder in
 * development; on Laravel Cloud the private bucket attached as the default
 * disk), under media/{usersId}/Y/m/.
 *
 * Everything the browser reads goes through this app (same origin), so the
 * editors can draw videos onto a canvas and export them: a canvas that drew a
 * cross-origin video without CORS can never be exported. Range requests are
 * answered on both drivers, so <video> can seek.
 */
class MediaStorage
{
    /** The most bytes one open-ended range answer from the bucket carries (serve()). */
    public const PIECE = 8 * 1024 * 1024;

    public static function diskName(): string
    {
        return (string) (config('meetly.media.disk') ?: config('filesystems.default', 'local'));
    }

    public static function disk(): Filesystem
    {
        return Storage::disk(self::diskName());
    }

    public static function onBucket(): bool
    {
        return config('filesystems.disks.'.self::diskName().'.driver') === 's3';
    }

    /** A new, unguessable path for a file of this user's. */
    public static function newPath(int $userId, string $ext, string $folder = ''): string
    {
        $ext = strtolower(preg_replace('/[^a-z0-9]/i', '', $ext) ?: 'bin');

        return 'media/'.$userId.'/'.($folder !== '' ? trim($folder, '/').'/' : '').now()->format('Y/m').'/'.Str::random(32).'.'.$ext;
    }

    /**
     * The address of a picture path (brand logo, avatar, thumbnail): one
     * shipped with the app ("meet-app/...", in public/) is a plain file,
     * anything else comes from storage through route('media.asset'). Both
     * are same-origin, so a canvas that draws them can still be exported.
     */
    public static function assetUrl(?string $path): ?string
    {
        if ($path === null || $path === '') {
            return null;
        }
        if ((str_starts_with($path, 'meet-app/') || str_starts_with($path, 'studio-app/')) && ! str_contains($path, '..')) {
            return asset($path);
        }

        return route('media.asset', ['p' => $path]);
    }

    /** 1.5 GB, 320 MB, 12 KB. */
    public static function humanBytes(int $bytes): string
    {
        $value = (float) $bytes;
        foreach (['B', 'KB', 'MB', 'GB', 'TB'] as $unit) {
            if ($value < 1024 || $unit === 'TB') {
                return ($unit === 'B' ? (string) (int) $value : number_format($value, $value < 10 ? 1 : 0)).' '.$unit;
            }
            $value /= 1024;
        }

        return '';
    }

    /** @var array<string, string> */
    private static array $versions = [];

    /**
     * The address of one of the app's own files in public/ with a
     * fingerprint of its content (?v=...), so a browser fetches it again
     * exactly when it changed. Not the file's date: on Laravel Cloud every
     * deployed file is dated 1 Jan 1980, so a date never changes and
     * browsers kept running an old editor for hours (scripts are cached
     * for 4 h).
     */
    public static function versioned(string $path): string
    {
        $path = ltrim($path, '/');
        if (! array_key_exists($path, self::$versions)) {
            $full = public_path($path);
            self::$versions[$path] = is_file($full) ? substr((string) hash_file('xxh3', $full), 0, 12) : '';
        }

        return asset($path).(self::$versions[$path] !== '' ? '?v='.self::$versions[$path] : '');
    }

    public static function putBytes(string $path, string $bytes, ?string $mime = null): void
    {
        $ok = self::disk()->put($path, $bytes, $mime ? ['ContentType' => $mime, 'mimetype' => $mime] : []);
        if ($ok === false) {
            throw new RuntimeException('The file could not be saved to storage.');
        }
    }

    /** Stores a local file (a download, a temp file) at $path. */
    public static function putLocalFile(string $path, string $localFile, ?string $mime = null): void
    {
        $stream = fopen($localFile, 'rb');
        if ($stream === false) {
            throw new RuntimeException('The downloaded file could not be read.');
        }
        try {
            $ok = self::disk()->writeStream($path, $stream, $mime ? ['ContentType' => $mime, 'mimetype' => $mime] : []);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
        if ($ok === false) {
            throw new RuntimeException('The file could not be saved to storage.');
        }
    }

    /** "data:image/jpeg;base64,..." from the browser, stored as a picture; returns its path or null. */
    public static function putDataUrl(int $userId, ?string $dataUrl, string $folder = 'thumbs', int $maxBytes = 2_000_000): ?string
    {
        if (! is_string($dataUrl) || ! preg_match('#^data:image/(jpeg|png|webp);base64,([A-Za-z0-9+/=\r\n]+)$#', $dataUrl, $m)) {
            return null;
        }
        $bytes = base64_decode($m[2], true);
        if ($bytes === false || $bytes === '' || strlen($bytes) > $maxBytes || @getimagesizefromstring($bytes) === false) {
            return null;
        }
        $ext = $m[1] === 'jpeg' ? 'jpg' : $m[1];
        $path = self::newPath($userId, $ext, $folder);
        self::putBytes($path, $bytes, 'image/'.$m[1]);

        return $path;
    }

    public static function delete(?string $path): void
    {
        if ($path) {
            try {
                self::disk()->delete($path);
            } catch (\Throwable $e) {
                // A file already gone is not worth an error.
            }
        }
    }

    /**
     * Deletes many files at once (the bucket takes up to 1,000 in one request).
     *
     * @param  list<string>  $paths
     */
    public static function deleteMany(array $paths): void
    {
        if ($paths === []) {
            return;
        }
        if (! self::onBucket()) {
            self::disk()->delete($paths);

            return;
        }
        foreach (array_chunk($paths, 1000) as $some) {
            self::s3()->deleteObjects([
                'Bucket' => self::bucket(),
                'Delete' => ['Objects' => array_map(fn (string $path) => ['Key' => self::key($path)], $some), 'Quiet' => true],
            ]);
        }
    }

    public static function size(string $path): int
    {
        try {
            return (int) self::disk()->size($path);
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /**
     * Reads $length bytes from $offset of a stored file (uploads to the
     * platforms go in pieces, so a 1 GB video never sits in memory).
     */
    public static function readRange(string $path, int $offset, int $length): string
    {
        if (self::onBucket()) {
            $result = self::s3()->getObject([
                'Bucket' => self::bucket(),
                'Key' => self::key($path),
                'Range' => 'bytes='.$offset.'-'.($offset + $length - 1),
            ]);

            return (string) $result['Body'];
        }
        $full = self::localPath($path);
        $fh = fopen($full, 'rb');
        if ($fh === false) {
            throw new RuntimeException('The stored file could not be opened.');
        }
        try {
            fseek($fh, $offset);
            $out = '';
            while (strlen($out) < $length && ! feof($fh)) {
                $piece = fread($fh, min(1024 * 1024, $length - strlen($out)));
                if ($piece === false || $piece === '') {
                    break;
                }
                $out .= $piece;
            }

            return $out;
        } finally {
            fclose($fh);
        }
    }

    /**
     * The file as an HTTP answer: whole, or the byte range asked for.
     * $download names it for "Save as" instead of showing it inline.
     */
    public static function serve(Request $request, string $path, string $mime, ?string $download = null, string $cache = 'private, max-age=3600'): Response
    {
        $disposition = $download !== null
            ? 'attachment; filename="'.str_replace('"', '', Str::ascii($download)).'"'
            : 'inline';

        if (! self::onBucket()) {
            $full = self::localPath($path);
            if (! is_file($full)) {
                abort(404);
            }

            // BinaryFileResponse answers Range requests by itself.
            return response()->file($full, ['Content-Type' => $mime, 'Cache-Control' => $cache, 'Content-Disposition' => $disposition, 'Accept-Ranges' => 'bytes']);
        }

        $size = self::size($path);
        if ($size <= 0) {
            abort(404);
        }
        // An open-ended range ("bytes=0-", what video players send) gets at
        // most one piece: every byte passes through PHP here, and one long
        // answer for a whole video can be cut off half-way. Players and the
        // editor simply ask for the next piece.
        [$start, $end, $partial] = self::range((string) $request->header('Range'), $size, self::PIECE);
        if ($start === null) {
            return response('', 416, ['Content-Range' => 'bytes */'.$size]);
        }
        @set_time_limit(0);
        $args = ['Bucket' => self::bucket(), 'Key' => self::key($path), '@http' => ['stream' => true]];
        if ($partial) {
            $args['Range'] = 'bytes='.$start.'-'.$end;
        }
        try {
            $body = self::s3()->getObject($args)['Body'];
        } catch (\Throwable $e) {
            abort(404);
        }
        $headers = [
            'Content-Type' => $mime,
            'Content-Length' => (string) ($end - $start + 1),
            'Accept-Ranges' => 'bytes',
            'Cache-Control' => $cache,
            'Content-Disposition' => $disposition,
            // stream it on as it comes, not after a proxy has buffered it all
            'X-Accel-Buffering' => 'no',
        ];
        if ($partial) {
            $headers['Content-Range'] = 'bytes '.$start.'-'.$end.'/'.$size;
        }

        return response()->stream(function () use ($body) {
            while (! $body->eof()) {
                echo $body->read(1024 * 512);
                if (ob_get_level() > 0) {
                    ob_flush();
                }
                flush();
            }
        }, $partial ? 206 : 200, $headers);
    }

    /**
     * [start, end, partial] for a Range header; [null, ...] when it cannot be
     * met. $cap limits an open-ended range ("bytes=100-") to that many bytes.
     */
    public static function range(string $header, int $size, ?int $cap = null): array
    {
        if (! preg_match('/^bytes=(\d*)-(\d*)$/', trim($header), $m) || ($m[1] === '' && $m[2] === '')) {
            return [0, $size - 1, false];
        }
        if ($m[1] === '') {
            $start = max(0, $size - (int) $m[2]);
            $end = $size - 1;
        } else {
            $start = (int) $m[1];
            $end = $m[2] === '' ? $size - 1 : min((int) $m[2], $size - 1);
            if ($m[2] === '' && $cap !== null && $cap > 0) {
                $end = min($end, $start + $cap - 1);
            }
        }
        if ($start > $end || $start >= $size) {
            return [null, null, false];
        }

        return [$start, $end, true];
    }

    // ------------------------------------------------------------------

    public static function s3()
    {
        $disk = self::disk();
        if (! method_exists($disk, 'getClient')) {
            throw new RuntimeException('The media disk is not an S3 bucket.');
        }

        return $disk->getClient();
    }

    public static function bucket(): string
    {
        return (string) config('filesystems.disks.'.self::diskName().'.bucket');
    }

    /** The object key for a disk path (with the disk's root prefix, if any). */
    public static function key(string $path): string
    {
        return ltrim(self::disk()->path($path), '/');
    }

    public static function localPath(string $path): string
    {
        return self::disk()->path($path);
    }
}
