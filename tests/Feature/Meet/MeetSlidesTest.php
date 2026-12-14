<?php

namespace Tests\Feature\Meet;

use App\Models\MeetMedia;
use App\Models\User;
use App\Services\Media\MediaStorage;
use App\Services\Meet\MeetSlides;
use App\Services\Usage\UsageMeter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Presentations for the room's stage (MeetSlides, MeetSlidesController): a
 * Google Slides link shared "Anyone with the link" comes into the owner's
 * library as a PDF (kind document) that the room's pickers list and link;
 * private, missing and oversized decks, a full library and links that are not
 * Google Slides are refused with a message that says what to do. PDFs exported
 * from PowerPoint or Keynote are uploaded as kind document.
 */
class MeetSlidesTest extends TestCase
{
    use RefreshDatabase;

    private const DECK_ID = '1AbCdEfGhIjKlMnOpQrStUvWxYz0123456789_-abcde';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(MediaStorage::diskName());
    }

    private function exportUrl(): string
    {
        return sprintf(MeetSlides::EXPORT_URL, self::DECK_ID);
    }

    /** @param  array<string, string>  $headers */
    private function fakeGoogle(string $body, int $status = 200, array $headers = []): void
    {
        Http::fake(['docs.google.com/*' => Http::response($body, $status, $headers)]);
    }

    public function test_importing_needs_a_login(): void
    {
        $this->postJson(route('meet.slides.google'), ['link' => 'https://docs.google.com/presentation/d/'.self::DECK_ID.'/edit'])->assertUnauthorized();
    }

    public function test_a_shared_google_slides_deck_comes_into_the_library_as_a_pdf(): void
    {
        $owner = User::factory()->create();
        $pdf = "%PDF-1.7\n1 0 obj << /Type /Catalog >> endobj\n%%EOF";
        $this->fakeGoogle($pdf, 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => "attachment; filename=\"Q4 Review.pdf\"; filename*=UTF-8''Q4%20Review%20%E2%80%93%20final.pdf"]);

        $row = $this->actingAs($owner)->postJson(route('meet.slides.google'), ['link' => 'https://docs.google.com/presentation/d/'.self::DECK_ID.'/edit#slide=id.p1'])
            ->assertOk()->json('data');

        $this->assertSame('document', $row['kind']);
        $this->assertSame('google', $row['source']);
        $this->assertSame('Q4 Review – final.pdf', $row['name']);
        Http::assertSent(fn (HttpRequest $request) => $request->url() === $this->exportUrl());

        $media = MeetMedia::sole();
        $this->assertSame([$owner->id, 'ready', 'application/pdf', strlen($pdf)], [$media->usersId, $media->status, $media->mime, $media->sizeBytes]);
        $this->assertSame(self::DECK_ID, $media->meta['googleId']);
        $this->assertSame($pdf, MediaStorage::disk()->get($media->path));
        $this->assertSame(strlen($pdf), app(UsageMeter::class)->storageUsedBytes($owner));

        // the room's picker lists it, and everyone in the meeting gets a link to it
        $rows = $this->actingAs($owner)->getJson(route('meet.library', ['kind' => 'document']))->assertOk()->json('data');
        $this->assertSame([$media->id], array_column($rows, 'id'));
        $link = $this->actingAs($owner)->getJson(route('meet.media-link', ['id' => $media->id]))->assertOk()->json('data');
        $this->assertSame('document', $link['kind']);
        $this->assertStringContainsString('signature=', $link['url']);
        $this->assertStringContainsString('.pdf', $link['url']);
    }

    public function test_a_private_deck_says_how_to_share_it(): void
    {
        $owner = User::factory()->create();
        // Google answers a deck that isn't shared with its sign-in page
        $this->fakeGoogle('<!doctype html><html><title>Sign in - Google Accounts</title></html>', 200, ['Content-Type' => 'text/html; charset=utf-8']);

        $this->actingAs($owner)->postJson(route('meet.slides.google'), ['link' => 'docs.google.com/presentation/u/1/d/'.self::DECK_ID.'/present'])
            ->assertForbidden()->assertJsonPath('success', false)
            ->assertJsonPath('message', fn (string $message) => str_contains($message, 'Anyone with the link'));

        $this->assertSame(0, MeetMedia::count());
        $this->assertSame([], MediaStorage::disk()->allFiles());
    }

    public function test_a_deck_google_doesnt_have_is_not_found(): void
    {
        $this->fakeGoogle('Not Found', 404, ['Content-Type' => 'text/html']);

        $this->actingAs(User::factory()->create())->postJson(route('meet.slides.google'), ['link' => self::DECK_ID])
            ->assertNotFound()->assertJsonPath('message', fn (string $message) => str_contains($message, 'couldn’t find that presentation'));
        $this->assertSame(0, MeetMedia::count());
    }

    public function test_a_link_that_isnt_google_slides_is_refused_without_fetching_it(): void
    {
        Http::fake();
        $owner = User::factory()->create();

        foreach (['https://example.com/presentation/d/'.self::DECK_ID.'/edit', 'https://docs.google.com/document/d/'.self::DECK_ID.'/edit', 'not a link', ''] as $link) {
            $this->actingAs($owner)->postJson(route('meet.slides.google'), ['link' => $link])->assertStatus(422);
        }
        Http::assertNothingSent();
    }

    public function test_a_deck_too_big_is_refused(): void
    {
        $this->fakeGoogle('%PDF-1.7 big', 200, ['Content-Type' => 'application/pdf', 'Content-Length' => (string) (MeetSlides::MAX_BYTES + 1)]);

        $this->actingAs(User::factory()->create())->postJson(route('meet.slides.google'), ['link' => self::DECK_ID])
            ->assertStatus(413)->assertJsonPath('message', fn (string $message) => str_contains($message, 'too big'));
        $this->assertSame(0, MeetMedia::count());
        $this->assertSame([], MediaStorage::disk()->allFiles());
    }

    public function test_a_full_library_refuses_the_deck(): void
    {
        $owner = User::factory()->create();
        $link = 'https://docs.google.com/presentation/d/'.self::DECK_ID.'/edit';
        $this->fakeGoogle('%PDF-1.7 small deck', 200, ['Content-Type' => 'application/pdf']);
        MeetMedia::create([
            'usersId' => $owner->id, 'kind' => 'video', 'source' => 'record', 'name' => 'Old.mp4',
            'sizeBytes' => app(UsageMeter::class)->storageCapBytes($owner), 'status' => 'ready', 'delete_status' => 'active',
        ]);
        $this->actingAs($owner)->postJson(route('meet.slides.google'), ['link' => $link])
            ->assertStatus(413)->assertJsonPath('message', fn (string $message) => str_contains($message, 'Your library is full'));

        $this->assertSame(['Old.mp4'], MeetMedia::pluck('name')->all());
    }

    public function test_a_suspended_account_cant_import(): void
    {
        Http::fake();

        $this->actingAs(User::factory()->suspended()->create())
            ->postJson(route('meet.slides.google'), ['link' => self::DECK_ID])->assertForbidden();
        Http::assertNothingSent();
    }

    /** @return array<string, array{0: string, 1: ?string}> */
    public static function links(): array
    {
        $id = self::DECK_ID;

        return [
            'edit link' => ["https://docs.google.com/presentation/d/{$id}/edit?usp=sharing", $id],
            'another account' => ["https://docs.google.com/presentation/u/2/d/{$id}/edit#slide=id.p", $id],
            'present link' => ["docs.google.com/presentation/d/{$id}/present", $id],
            'just the id' => [$id, $id],
            'open by id' => ["https://docs.google.com/presentation/open?id={$id}", $id],
            'published to the web' => ['https://docs.google.com/presentation/d/e/2PACX-1vQabcdefghijklmnopqrstuvwxyz0123456789/pub', null],
            'a drive file' => ["https://drive.google.com/file/d/{$id}/view", null],
            'a google doc' => ["https://docs.google.com/document/d/{$id}/edit", null],
            'another site' => ["https://docs.google.com.example.org/presentation/d/{$id}/edit", null],
            'too short' => ['https://docs.google.com/presentation/d/abc/edit', null],
        ];
    }

    #[DataProvider('links')]
    public function test_the_presentation_id_is_read_from_the_usual_links(string $link, ?string $id): void
    {
        $this->assertSame($id, MeetSlides::presentationId($link));
    }

    public function test_a_pdf_uploads_as_a_presentation_and_other_files_dont(): void
    {
        $owner = User::factory()->create();
        $start = fn (array $body) => $this->actingAs($owner)->postJson(route('media.upload.start'), array_merge(['kind' => 'document', 'name' => 'Pitch.pdf', 'mime' => 'application/pdf', 'size' => 2048, 'source' => 'upload'], $body));

        $start([])->assertOk()->assertJsonStructure(['data' => ['uploadKey', 'chunkSize', 'media' => ['id']]]);
        $this->assertSame(['document', 'application/pdf', 'uploading'], [MeetMedia::sole()->kind, MeetMedia::sole()->mime, MeetMedia::sole()->status]);
        $this->assertStringEndsWith('.pdf', MeetMedia::sole()->path);

        $start(['name' => 'Pitch.pptx', 'mime' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation'])
            ->assertStatus(422)->assertJsonPath('message', fn (string $message) => str_contains($message, 'File › Export › PDF'));
        $start(['size' => MeetSlides::MAX_BYTES + 1])
            ->assertStatus(422)->assertJsonPath('message', fn (string $message) => str_contains($message, 'the most a presentation can be'));
        $this->assertSame(1, MeetMedia::count());
    }
}
