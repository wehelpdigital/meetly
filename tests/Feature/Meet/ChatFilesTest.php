<?php

namespace Tests\Feature\Meet;

use App\Models\MeetMedia;
use App\Models\MeetMessage;
use App\Models\MeetRoom;
use App\Models\User;
use App\Services\Media\MediaStorage;
use App\Services\Meet\MeetRooms;
use App\Services\Usage\UsageMeter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Files in a meeting's chat (POST /api/meet/v1/file, MeetCollabController):
 * kept as the room owner's library file (counted in their storage, kept out
 * of the Studio's pickers), posted as a "file" message with a signed download
 * link, refused when guests may not share files, the type is unsafe, it is
 * too big, or the host's storage is full.
 */
class ChatFilesTest extends TestCase
{
    use MakesMeetings;
    use RefreshDatabase;

    private User $owner;

    private MeetRoom $room;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        Storage::fake(MediaStorage::diskName());
        MeetRooms::flush();
        $this->freezeSecond();
        $this->owner = User::factory()->onPlan('starter')->create();
        $this->room = $this->meetRoom($this->owner);
    }

    /** @param  array<string, mixed>  $joined */
    private function share(array $joined, UploadedFile $file, array $extra = []): TestResponse
    {
        return $this->post(route('meet-api.file-upload'), array_merge(['file' => $file], $extra), $this->peerHeaders($joined) + ['Accept' => 'application/json']);
    }

    public function test_a_guest_shares_a_file_that_everyone_sees_in_the_chat(): void
    {
        $this->joinAsHost($this->room);
        $guest = $this->joinAsGuest($this->room, 'Ana');

        $message = $this->share($guest, UploadedFile::fake()->create('Q4 plan.pdf', 120, 'application/pdf'), ['uid' => 'f1'])
            ->assertOk()->json('data.message');

        $this->assertSame('file', $message['kind']);
        $this->assertSame('Q4 plan.pdf', $message['body']);
        $this->assertSame('Q4 plan.pdf', $message['file']['name']);
        $this->assertSame(120 * 1024, $message['file']['size']);
        $this->assertStringContainsString('signature=', $message['file']['url']);

        $media = MeetMedia::sole();
        $this->assertSame($this->owner->id, $media->usersId);
        $this->assertSame(['file', 'chat', 'ready'], [$media->kind, $media->source, $media->status]);
        $this->assertSame($this->room->id, $media->meta['roomId']);
        Storage::disk(MediaStorage::diskName())->assertExists($media->path);
        $this->assertSame(120 * 1024, app(UsageMeter::class)->storageUsedBytes($this->owner));

        $chat = collect($this->poll($guest)->assertOk()->json('data.chat'))->firstWhere('kind', 'file');
        $this->assertSame('f1', $chat['uid']);
        $this->assertSame('Q4 plan.pdf', $chat['file']['name']);

        // a retry of the same upload adds nothing
        $this->share($guest, UploadedFile::fake()->create('Q4 plan.pdf', 120, 'application/pdf'), ['uid' => 'f1'])->assertOk();
        $this->assertSame(1, MeetMedia::count());
        $this->assertSame(1, MeetMessage::where('kind', 'file')->count());
    }

    public function test_the_link_downloads_the_file_and_only_with_its_signature(): void
    {
        $host = $this->joinAsHost($this->room);
        $url = $this->share($host, UploadedFile::fake()->createWithContent('notes.txt', '<script>alert(1)</script>'))->assertOk()->json('data.message.file.url');

        $response = $this->get($url)->assertOk();
        $this->assertStringContainsString('attachment', (string) $response->headers->get('Content-Disposition'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));

        $this->get(preg_replace('/signature=[^&]+/', 'signature=nope', $url))->assertForbidden();
    }

    public function test_programs_and_web_pages_cant_be_shared(): void
    {
        $guest = $this->joinAsGuest($this->room);

        foreach (['setup.exe', 'page.html', 'run.sh', 'logo.svg', 'x.PHP'] as $name) {
            $this->share($guest, UploadedFile::fake()->create($name, 4))->assertStatus(415);
        }
        $this->assertSame(0, MeetMedia::count());
    }

    public function test_files_bigger_than_25_mb_are_refused(): void
    {
        $guest = $this->joinAsGuest($this->room);

        $this->share($guest, UploadedFile::fake()->create('video.zip', 25 * 1024 + 1))->assertStatus(413);
        $this->assertSame(0, MeetMedia::count());
    }

    public function test_guests_share_files_only_while_the_host_allows_it(): void
    {
        $host = $this->joinAsHost($this->room);
        $guest = $this->joinAsGuest($this->room);
        $this->room->forceFill(['settings' => MeetRooms::cleanSettings(['guestsFiles' => false], $this->room->settingsArray())])->save();

        $this->share($guest, UploadedFile::fake()->create('a.pdf', 4))->assertForbidden();
        $this->share($host, UploadedFile::fake()->create('b.pdf', 4))->assertOk();

        $this->room->forceFill(['settings' => MeetRooms::cleanSettings(['guestsFiles' => true, 'guestsChat' => false], $this->room->settingsArray())])->save();
        $this->share($guest, UploadedFile::fake()->create('c.pdf', 4))->assertForbidden();
    }

    public function test_a_full_library_refuses_new_files(): void
    {
        $guest = $this->joinAsGuest($this->room);
        MeetMedia::create([
            'usersId' => $this->owner->id, 'kind' => 'video', 'source' => 'record', 'name' => 'Old.mp4',
            'sizeBytes' => app(UsageMeter::class)->storageCapBytes($this->owner), 'status' => 'ready', 'delete_status' => 'active',
        ]);

        $this->share($guest, UploadedFile::fake()->create('a.pdf', 4))
            ->assertStatus(413)->assertJsonPath('message', 'The host’s storage is full, so files can’t be shared in this meeting right now.');
    }

    public function test_shared_files_stay_out_of_the_studios_library_pickers(): void
    {
        $host = $this->joinAsHost($this->room);
        $this->share($host, UploadedFile::fake()->image('photo.png'))->assertOk();
        MeetMedia::create([
            'usersId' => $this->owner->id, 'kind' => 'image', 'source' => 'upload', 'name' => 'Logo.png',
            'path' => 'media/x.png', 'sizeBytes' => 10, 'status' => 'ready', 'delete_status' => 'active',
        ]);

        $names = collect($this->actingAs($this->owner)->getJson(route('meet.library'))->assertOk()->json('data'))->pluck('name')->all();
        $this->assertSame(['Logo.png'], $names);
    }

    public function test_a_removed_file_reads_as_no_longer_available(): void
    {
        $host = $this->joinAsHost($this->room);
        $this->share($host, UploadedFile::fake()->create('a.pdf', 4))->assertOk();
        MeetMedia::sole()->removeFromLibrary();

        $chat = collect($this->poll($host)->assertOk()->json('data.chat'))->firstWhere('kind', 'file');
        $this->assertTrue($chat['file']['removed']);
        $this->assertArrayNotHasKey('url', $chat['file']);
    }
}
