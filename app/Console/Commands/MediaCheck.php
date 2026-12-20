<?php

namespace App\Console\Commands;

use App\Models\MeetMedia;
use App\Models\MeetSession;
use App\Models\MeetUpload;
use App\Models\User;
use App\Services\Media\MediaStorage;
use App\Services\Media\MediaUploads;
use App\Services\Meet\WebinarCast;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Tries each way Meetly writes to and reads from its media storage, the way
 * the features themselves do, then removes everything it made:
 *
 *   - a small picture stored in one go (profile photos, brand logos,
 *     thumbnails);
 *   - a file streamed in (chat files, slides from Google), read back in
 *     pieces as videos and slides are;
 *   - a chunked upload of two parts (everything uploaded in the room and the
 *     Studio: pictures, videos, music, logos for calls to action, slide
 *     decks, sponsors, backdrops), then served to the browser;
 *   - a chunked upload stopped half-way;
 *   - a webinar's video pieces: put in and read by browsers themselves, at
 *     signed addresses (the bucket must allow the site's own address: CORS),
 *     and deleted many at a time.
 *
 * Run it after changing the storage (a new bucket, new keys): a bucket can
 * accept a plain file and still refuse an upload in parts.
 */
#[Signature('media:check')]
#[Description('Try every kind of upload against the media storage, then remove what it made')]
class MediaCheck extends Command
{
    public function handle(): int
    {
        $disk = MediaStorage::diskName();
        $this->info('Checking the media storage: disk "'.$disk.'" ('.(MediaStorage::onBucket() ? 'bucket '.MediaStorage::bucket() : 'local folder').')');
        $owner = (int) (User::query()->min('id') ?? 0);

        $checks = [
            'Pictures saved in one go (profile photos, brand logos, thumbnails)' => fn (): string => $this->wholeFile($owner),
            'Files streamed in (chat files, slides from Google)' => fn (): string => $this->streamedFile($owner),
            'Chunked uploads (Studio and room uploads, call-to-action logos, slide decks, sponsors, backdrops, music)' => fn (): string => $this->chunkedUpload($owner),
            'A chunked upload stopped half-way' => fn (): string => $this->stoppedUpload($owner),
            'A webinar\'s video pieces (sent and watched by browsers directly)' => fn (): string => $this->webinarPieces(),
        ];
        $failed = 0;
        foreach ($checks as $name => $check) {
            try {
                $this->line('  <fg=green>PASS</>  '.$name.': '.$check());
            } catch (Throwable $e) {
                $failed++;
                $this->line('  <fg=red>FAIL</>  '.$name.': '.$e->getMessage());
            }
        }

        if ($failed > 0) {
            $this->error($failed.' of '.count($checks).' checks failed.');

            return self::FAILURE;
        }
        $this->info('Every kind of upload works.');

        return self::SUCCESS;
    }

    private function wholeFile(int $owner): string
    {
        $bytes = (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');
        $path = MediaStorage::newPath($owner, 'png', 'check');
        try {
            MediaStorage::putBytes($path, $bytes, 'image/png');
            $this->expect(MediaStorage::disk()->exists($path), 'the saved picture is not there');
            $this->expect(MediaStorage::size($path) === strlen($bytes), 'the saved picture has the wrong size');
            [$status, $body] = $this->served($path, 'image/png');
            $this->expect($status === 200 && $body === $bytes, 'the picture came back different ('.$status.')');
        } finally {
            MediaStorage::delete($path);
        }
        $this->expect(! MediaStorage::disk()->exists($path), 'the picture could not be deleted');

        return 'saved, served and deleted';
    }

    private function streamedFile(int $owner): string
    {
        $bytes = random_bytes(300_000);
        $tmp = (string) tempnam(sys_get_temp_dir(), 'meetly-check');
        $path = MediaStorage::newPath($owner, 'pdf', 'check');
        try {
            file_put_contents($tmp, $bytes);
            MediaStorage::putLocalFile($path, $tmp, 'application/pdf');
            $this->expect(MediaStorage::readRange($path, 1000, 500) === substr($bytes, 1000, 500), 'a piece read back came out different');
            [$status, $body] = $this->served($path, 'application/pdf', 'bytes=2000-2999');
            $this->expect($status === 206 && $body === substr($bytes, 2000, 1000), 'a range served to the browser came out different ('.$status.')');
        } finally {
            @unlink($tmp);
            MediaStorage::delete($path);
        }

        return MediaStorage::humanBytes(strlen($bytes)).' saved, read in pieces and deleted';
    }

    private function chunkedUpload(int $owner): string
    {
        $chunk = MediaUploads::chunkSize();
        $bytes = random_bytes($chunk + 1234);
        $media = $this->newMedia($owner, strlen($bytes));
        $upload = null;
        try {
            $upload = MediaUploads::begin($media, strlen($bytes), 'bin');

            MediaUploads::chunk($upload, 0, substr($bytes, 0, $chunk));
            MediaUploads::chunk($upload, 1, substr($bytes, $chunk));
            $done = MediaUploads::finish($upload);

            $this->expect($done->status === 'ready', 'the upload did not finish');
            $this->expect(MediaStorage::size($done->path) === strlen($bytes), 'the stored file has the wrong size');
            $this->expect(MediaStorage::readRange($done->path, $chunk - 100, 200) === substr($bytes, $chunk - 100, 200), 'the two parts were not joined in order');
            [$status, $body] = $this->served($done->path, 'application/octet-stream', 'bytes=0-');
            $this->expect(in_array($status, [200, 206], true) && $body === substr($bytes, 0, strlen($body)) && strlen($body) > 0, 'the file served to the browser came out different ('.$status.')');

            return MediaStorage::humanBytes(strlen($bytes)).' in 2 parts'
                .($upload->s3UploadId ? ' (the bucket\'s upload id has '.strlen((string) $upload->s3UploadId).' characters)' : '')
                .', joined, served and deleted';
        } finally {
            $this->forget($media, $upload);
        }
    }

    private function stoppedUpload(int $owner): string
    {
        $chunk = MediaUploads::chunkSize();
        $media = $this->newMedia($owner, $chunk * 2);
        $upload = null;
        try {
            $upload = MediaUploads::begin($media, $chunk * 2, 'bin');
            MediaUploads::chunk($upload, 0, random_bytes($chunk));
            MediaUploads::abort($upload);

            $this->expect($upload->fresh()->status === 'aborted' && $media->fresh()->status === 'failed', 'the upload was not stopped');
            $this->expect(! MediaStorage::disk()->exists($upload->path), 'a stopped upload left a file behind');

            return 'stopped and cleared';
        } finally {
            $this->forget($media, $upload);
        }
    }

    /** The addresses a webinar's pages get, used as they do (a local folder has no server of its own: there the file is just put in). */
    private function webinarPieces(): string
    {
        $session = (new MeetSession)->forceFill(['castKey' => 'check-'.Str::random(26), 'castTake' => 1]);
        $folder = WebinarCast::FOLDER.'/'.$session->castKey;
        $file = $folder.'/1/0.m4s';
        $bytes = random_bytes(300_000);
        try {
            if (MediaStorage::onBucket()) {
                $piece = WebinarCast::pieces($session, 0)['pieces'][0];
                $origin = rtrim((string) config('app.url'), '/');
                foreach (['PUT' => $piece['put'], 'GET' => $piece['get']] as $method => $url) {
                    $asked = Http::withHeaders(['Origin' => $origin, 'Access-Control-Request-Method' => $method] + ($method === 'PUT' ? ['Access-Control-Request-Headers' => 'content-type'] : []))->send('OPTIONS', $url);
                    $this->expect($asked->successful() && in_array($asked->header('Access-Control-Allow-Origin'), [$origin, '*'], true), 'the bucket does not let browsers on '.$origin.' '.($method === 'PUT' ? 'send' : 'read').' files ('.$asked->status().')');
                }
                $sent = Http::withBody($bytes, 'video/mp4')->put($piece['put']);
                $this->expect($sent->successful(), 'a piece was refused ('.$sent->status().')');
                $read = Http::get($piece['get']);
                $this->expect($read->successful() && $read->body() === $bytes, 'a piece came back different ('.$read->status().')');
            } else {
                MediaStorage::disk()->put($file, $bytes);
            }
            $this->expect(MediaStorage::disk()->exists($file), 'the piece is not there');
            WebinarCast::forgetBefore($session, WebinarCast::KEEP + WebinarCast::BATCH);
            $this->expect(! MediaStorage::disk()->exists($file), 'the pieces could not be deleted together');
        } finally {
            MediaStorage::disk()->deleteDirectory($folder);
        }

        return 'sent, read and deleted';
    }

    /** A library row nobody sees (already marked deleted, so it never counts against the plan's storage). */
    private function newMedia(int $owner, int $size): MeetMedia
    {
        return MeetMedia::create([
            'usersId' => $owner,
            'kind' => 'document',
            'source' => 'upload',
            'name' => 'Storage check',
            'mime' => 'application/octet-stream',
            'sizeBytes' => $size,
            'status' => 'uploading',
            'meta' => ['check' => true],
            'delete_status' => 'deleted',
        ]);
    }

    /** The check's own file and rows, gone whatever happened. */
    private function forget(MeetMedia $media, ?MeetUpload $upload): void
    {
        if ($upload !== null && $upload->status === 'open') {
            MediaUploads::abort($upload);
        }
        MediaStorage::delete($media->fresh()?->path);
        $upload?->delete();
        $media->delete();
    }

    /**
     * The file as the browser gets it (MediaStorage::serve).
     *
     * @return array{0: int, 1: string}
     */
    private function served(string $path, string $mime, ?string $range = null): array
    {
        $request = Request::create('/media/check', 'GET', [], [], [], $range ? ['HTTP_RANGE' => $range] : []);
        $response = MediaStorage::serve($request, $path, $mime);
        $response->prepare($request);
        ob_start();
        ob_start();
        try {
            $response->sendContent();
        } finally {
            $inner = (string) ob_get_clean();
            $outer = (string) ob_get_clean();
        }

        return [$response->getStatusCode(), $outer.$inner];
    }

    private function expect(bool $ok, string $problem): void
    {
        if (! $ok) {
            throw new RuntimeException($problem);
        }
    }
}
