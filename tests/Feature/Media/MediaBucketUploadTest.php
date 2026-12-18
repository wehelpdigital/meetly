<?php

namespace Tests\Feature\Media;

use App\Models\MeetMedia;
use App\Models\MeetUpload;
use App\Models\User;
use Aws\CommandInterface;
use Aws\Result;
use Aws\S3\S3Client;
use GuzzleHttp\Promise\Create;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use League\Flysystem\AwsS3V3\AwsS3V3Adapter as FlysystemS3Adapter;
use League\Flysystem\Filesystem;
use Psr\Http\Message\RequestInterface;
use RuntimeException;
use Tests\TestCase;

/**
 * Uploads into a bucket (production's Laravel Cloud bucket, Cloudflare R2):
 * every picture, video, song, logo and slide deck goes through the chunked
 * uploader as an S3 multipart upload. R2's upload ids are longer than Amazon
 * S3's (about 260 characters); they have to be kept whole, or no upload ever
 * gets past its first byte.
 */
class MediaBucketUploadTest extends TestCase
{
    use RefreshDatabase;

    private const MIB = 1024 * 1024;

    /** @var list<array{name: string, args: array<string, mixed>}> */
    private array $calls = [];

    private string $uploadId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->uploadId = 'AN_7rno5YCCgZ92iRXLpqLpNSHYDOnf7xaWNTvIiCNh7RFbzXxj08HRrix786wo-'.str_repeat('MQoUsWIa9H0rSzR3o9cK35j6Qs9nHuYuqcpMw25U', 5).'bCnKerH5DznQ';
        $this->useFakeBucket();
    }

    public function test_an_upload_into_the_bucket_keeps_its_long_upload_id(): void
    {
        $this->assertGreaterThan(255, strlen($this->uploadId));
        $this->assertSame('text', Schema::getColumnType('meet_uploads', 's3UploadId'));
        $owner = User::factory()->create();
        $bytes = str_repeat('a', 5 * self::MIB).'logo-end';

        $start = $this->startUpload($owner, strlen($bytes))->assertOk()->assertJsonPath('data.chunkSize', 5 * self::MIB);
        $key = $start->json('data.uploadKey');
        $this->assertSame($this->uploadId, MeetUpload::sole()->s3UploadId);

        $this->sendChunk($owner, $key, 0, substr($bytes, 0, 5 * self::MIB))->assertOk();
        $this->sendChunk($owner, $key, 1, substr($bytes, 5 * self::MIB))->assertOk()->assertJsonPath('data.received', strlen($bytes));
        $this->actingAs($owner)->postJson(route('media.upload.finish'), ['key' => $key, 'width' => 400, 'height' => 120])
            ->assertOk()->assertJsonPath('data.id', $start->json('data.media.id'));

        $media = MeetMedia::sole();
        $this->assertSame('ready', $media->status);
        $this->assertSame(strlen($bytes), (int) $media->sizeBytes);
        $this->assertSame(['CreateMultipartUpload', 'UploadPart', 'UploadPart', 'CompleteMultipartUpload'], array_values(array_filter(
            array_column($this->calls, 'name'),
            fn (string $name): bool => $name !== 'HeadObject',
        )));
        foreach ($this->calls as $call) {
            if ($call['name'] !== 'CreateMultipartUpload' && $call['name'] !== 'HeadObject') {
                $this->assertSame($this->uploadId, $call['args']['UploadId'], $call['name'].' used a cut-down upload id');
            }
        }
    }

    public function test_an_upload_the_server_cannot_note_down_is_cancelled_in_the_bucket(): void
    {
        $owner = User::factory()->create();
        MeetUpload::creating(function (): void {
            throw new RuntimeException('The database refused the upload.');
        });

        $this->startUpload($owner, 2048)->assertStatus(500)->assertJsonPath('success', false);

        $abort = collect($this->calls)->firstWhere('name', 'AbortMultipartUpload');
        $this->assertNotNull($abort, 'The upload begun in the bucket was left there.');
        $this->assertSame($this->uploadId, $abort['args']['UploadId']);
        $media = MeetMedia::sole();
        $this->assertSame('failed', $media->status);
        $this->assertSame('deleted', $media->delete_status);
    }

    /** The media disk becomes an S3 bucket whose client answers like R2 and notes every call. */
    private function useFakeBucket(): void
    {
        $stored = [];
        $client = new S3Client([
            'region' => 'auto',
            'version' => 'latest',
            'endpoint' => 'https://bucket.example.test',
            'use_path_style_endpoint' => true,
            'credentials' => ['key' => 'test', 'secret' => 'test'],
            'handler' => function (CommandInterface $command, RequestInterface $request) use (&$stored) {
                $name = $command->getName();
                $args = $command->toArray();
                $this->calls[] = ['name' => $name, 'args' => $args];
                if ($name === 'UploadPart') {
                    $stored[$args['PartNumber']] = strlen((string) $args['Body']);
                }

                return Create::promiseFor(new Result(match ($name) {
                    'CreateMultipartUpload' => ['UploadId' => $this->uploadId],
                    'UploadPart' => ['ETag' => '"part-'.$args['PartNumber'].'"'],
                    'HeadObject' => ['ContentLength' => array_sum($stored), 'ContentType' => 'image/png'],
                    default => [],
                }));
            },
        ]);
        $config = ['driver' => 's3', 'bucket' => 'meetly-test', 'region' => 'auto'];
        config(['filesystems.disks.bucket' => $config, 'meetly.media.disk' => 'bucket']);
        $adapter = new FlysystemS3Adapter($client, 'meetly-test');
        Storage::set('bucket', new AwsS3V3Adapter(new Filesystem($adapter), $adapter, $config, $client));
    }

    private function startUpload(User $owner, int $size): TestResponse
    {
        return $this->actingAs($owner)->postJson(route('media.upload.start'), [
            'kind' => 'image', 'name' => 'logo.png', 'mime' => 'image/png', 'size' => $size, 'source' => 'brand',
        ]);
    }

    private function sendChunk(User $owner, string $key, int $index, string $bytes): TestResponse
    {
        return $this->actingAs($owner)->call('POST', route('media.upload.chunk', ['key' => $key, 'index' => $index]), [], [], [], [
            'CONTENT_TYPE' => 'application/octet-stream',
            'HTTP_ACCEPT' => 'application/json',
        ], $bytes);
    }
}
