<?php

namespace Tests\Feature\App;

use App\Models\Deck;
use App\Models\MeetMedia;
use App\Models\User;
use App\Services\Account\AccountDeletion;
use App\Services\Decks\DeckDocument;
use App\Services\Media\MediaStorage;
use App\Services\Usage\UsageMeter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Meet\MakesMeetings;
use Tests\TestCase;

/**
 * Presentation decks (DecksController): the Decks page and its JSON, a new
 * deck in a quick or custom size, saves checked against the version they
 * started from, documents made safe (pictures only from the account's own
 * library, icons only plain drawings), pictures counted as storage and
 * removed with the last deck that shows them, the room's public play link,
 * and every deck only its owner's.
 */
class DecksTest extends TestCase
{
    use MakesMeetings, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(MediaStorage::diskName());
    }

    public function test_the_decks_pages_need_a_login(): void
    {
        $deck = Deck::factory()->create();

        $this->get(route('decks.index'))->assertRedirect(route('login'));
        $this->get(route('decks.edit', $deck->id))->assertRedirect(route('login'));
        $this->getJson(route('decks.list'))->assertUnauthorized();
        $this->postJson(route('decks.store'), ['size' => 'desktop'])->assertUnauthorized();
        $this->putJson(route('decks.update', $deck->id), ['name' => 'Mine now'])->assertUnauthorized();
        $this->assertSame(1, $deck->fresh()->version);
    }

    public function test_the_decks_page_shows_only_the_owners_decks(): void
    {
        $owner = User::factory()->create();
        Deck::factory()->for($owner)->create(['name' => 'Product launch']);
        Deck::factory()->create(['name' => 'Someone else’s deck']);

        $this->actingAs($owner)->get(route('decks.index'))
            ->assertOk()->assertSee('Product launch')->assertDontSee('Someone else’s deck')->assertSee('deck-render.js');

        $list = $this->actingAs($owner)->getJson(route('decks.list'))->assertOk()->json('data.decks');
        $this->assertCount(1, $list);
        $this->assertSame(['Product launch', 'Desktop', 2, 'Welcome'], [$list[0]['name'], $list[0]['size'], $list[0]['slides'], $list[0]['first']['els'][0]['tx']]);
        $this->assertStringContainsString('/deck/', $list[0]['playUrl']);
    }

    /** @return array<string, array{string, int, int}> */
    public static function quickSizes(): array
    {
        return [
            'desktop' => ['desktop', 1920, 1080],
            'mobile' => ['mobile', 1080, 1920],
            'square' => ['square', 1080, 1080],
            'portrait' => ['portrait', 1080, 1350],
            'classic' => ['classic', 1440, 1080],
        ];
    }

    #[DataProvider('quickSizes')]
    public function test_a_new_deck_takes_a_quick_size(string $size, int $width, int $height): void
    {
        $owner = User::factory()->create();

        $data = $this->actingAs($owner)->postJson(route('decks.store'), ['size' => $size])->assertOk()->json('data');

        $this->assertSame([$width, $height, 1, 'Untitled deck', DeckDocument::SIZES[$size]['label']], [$data['width'], $data['height'], $data['slides'], $data['name'], $data['size']]);
        $deck = Deck::sole();
        $this->assertSame([$owner->id, 40], [$deck->user_id, strlen($deck->play_token)]);
        $this->assertSame('#ffffff', $deck->doc['slides'][0]['bg']['c']);
    }

    public function test_a_custom_size_must_be_within_the_limits(): void
    {
        $owner = User::factory()->create();

        $this->actingAs($owner)->postJson(route('decks.store'), ['size' => 'custom', 'width' => 100, 'height' => 800])
            ->assertStatus(422)->assertJsonPath('message', fn (string $m) => str_contains($m, '320 to 3840'));
        $this->actingAs($owner)->postJson(route('decks.store'), ['size' => 'custom', 'width' => 1200])->assertStatus(422);
        $this->actingAs($owner)->postJson(route('decks.store'), ['size' => 'billboard'])->assertStatus(422);
        $this->assertSame(0, Deck::count());

        $data = $this->actingAs($owner)->postJson(route('decks.store'), ['size' => 'custom', 'width' => 1600, 'height' => 900, 'name' => '  Wide one  '])
            ->assertOk()->json('data');
        $this->assertSame([1600, 900, '1600 × 900', 'Wide one'], [$data['width'], $data['height'], $data['size'], $data['name']]);
    }

    public function test_a_document_keeps_only_the_accounts_own_pictures_and_plain_icons(): void
    {
        $owner = User::factory()->create();
        $own = '/media/asset?p=media/'.$owner->id.'/decks/2026/12/'.str_repeat('a', 32).'.png';
        $theirs = '/media/asset?p=media/'.($owner->id + 1).'/decks/2026/12/'.str_repeat('b', 32).'.png';
        $doc = ['v' => 1, 'slides' => [[
            'id' => 'x', 'bg' => ['t' => 'img', 'src' => 'https://evil.example/bg.png'],
            'els' => [
                ['id' => 'a', 't' => 'img', 'x' => 0, 'y' => 0, 'w' => 100, 'h' => 100, 'src' => $own],
                ['id' => 'b', 't' => 'img', 'x' => 0, 'y' => 0, 'w' => 100, 'h' => 100, 'src' => $theirs],
                ['id' => 'c', 't' => 'icon', 'x' => 0, 'y' => 0, 'w' => 80, 'h' => 80, 'svg' => '<path d="M0 0h24v24"/><script>alert(1)</script>'],
                ['id' => 'd', 't' => 'icon', 'x' => 0, 'y' => 0, 'w' => 80, 'h' => 80, 'svg' => '<circle cx="12" cy="12" r="10"/>'],
                ['id' => 'e', 't' => 'iframe', 'x' => 0, 'y' => 0, 'w' => 80, 'h' => 80],
                ['id' => 'f', 't' => 'text', 'x' => 0, 'y' => 0, 'w' => 80, 'h' => 80, 'tx' => 'Hello', 'fs' => 1e12, 'bad key!' => 1],
            ],
        ]]];

        $this->actingAs($owner)->postJson(route('decks.store'), ['size' => 'desktop', 'doc' => $doc])->assertOk();

        $slide = Deck::sole()->doc['slides'][0];
        $this->assertArrayNotHasKey('src', $slide['bg']);
        $this->assertSame(['img', 'img', 'icon', 'icon', 'text'], array_column($slide['els'], 't'));
        $this->assertSame($own, $slide['els'][0]['src']);
        $this->assertArrayNotHasKey('src', $slide['els'][1]);
        $this->assertArrayNotHasKey('svg', $slide['els'][2]);
        $this->assertSame('<circle cx="12" cy="12" r="10"/>', $slide['els'][3]['svg']);
        $this->assertArrayNotHasKey('bad key!', $slide['els'][4]);
        $this->assertLessThanOrEqual(1e6, $slide['els'][4]['fs']);
    }

    public function test_a_facet_keeps_its_corners_and_only_the_renderer_knows_the_shape(): void
    {
        $owner = User::factory()->create();
        $corners = [[0, 0], [1, 0.4], [0.2, 1]];
        $doc = ['v' => 1, 'slides' => [['id' => 'x', 'els' => [
            ['id' => 'a', 't' => 'shape', 'sh' => 'poly', 'x' => 0, 'y' => 0, 'w' => 300, 'h' => 200, 'pts' => $corners, 'c' => '#ffe066', 'c2' => '#e2a400', 'gang' => 135, 'lock' => 1],
        ]]]];

        $this->actingAs($owner)->postJson(route('decks.store'), ['size' => 'desktop', 'doc' => $doc])->assertOk();

        $this->assertSame($corners, Deck::sole()->doc['slides'][0]['els'][0]['pts']);
        $renderer = (string) file_get_contents(public_path('deck-app/js/deck-render.js'));
        $this->assertStringContainsString("poly: { label: 'Facet', hidden: true,", $renderer, 'The renderer draws a facet from its corners, and the pickers leave it out.');
    }

    public function test_an_account_keeps_at_most_the_most_decks(): void
    {
        $owner = User::factory()->create();
        Deck::factory()->for($owner)->count(Deck::MAX_PER_ACCOUNT)->create();
        $one = Deck::where('user_id', $owner->id)->first();

        $this->actingAs($owner)->postJson(route('decks.store'), ['size' => 'desktop'])->assertStatus(409);
        $this->actingAs($owner)->postJson(route('decks.duplicate', $one->id))->assertStatus(409);
        $this->assertSame(Deck::MAX_PER_ACCOUNT, Deck::count());
    }

    public function test_another_accounts_deck_is_not_found(): void
    {
        $deck = Deck::factory()->create(['name' => 'Private']);
        $intruder = User::factory()->create();

        $this->actingAs($intruder)->get(route('decks.edit', $deck->id))->assertNotFound();
        $this->actingAs($intruder)->getJson(route('decks.show', $deck->id))->assertNotFound();
        $this->actingAs($intruder)->putJson(route('decks.update', $deck->id), ['name' => 'Mine'])->assertNotFound();
        $this->actingAs($intruder)->postJson(route('decks.duplicate', $deck->id))->assertNotFound();
        $this->actingAs($intruder)->deleteJson(route('decks.destroy', $deck->id))->assertNotFound();
        $this->actingAs($intruder)->post(route('decks.images', $deck->id), ['file' => UploadedFile::fake()->image('a.png')], ['Accept' => 'application/json'])->assertNotFound();

        $this->assertSame(['Private', 1], [$deck->fresh()->name, Deck::count()]);
        $this->assertSame(0, MeetMedia::count());
    }

    public function test_the_editor_opens_with_the_deck(): void
    {
        $owner = User::factory()->create();
        $deck = Deck::factory()->for($owner)->mobile()->create(['name' => 'Reel deck']);

        $this->actingAs($owner)->get(route('decks.edit', [$deck->id, 'frame' => 1]))
            ->assertOk()->assertSee('Reel deck')->assertSee('window.DECK_EDITOR', false)->assertSee('deck-editor.js');

        $json = $this->actingAs($owner)->getJson(route('decks.show', $deck->id))->assertOk()->json('data');
        $this->assertSame([1080, 1920, 'Mobile', 2], [$json['deck']['width'], $json['deck']['height'], $json['deck']['size'], count($json['doc']['slides'])]);
    }

    public function test_the_editor_opens_inside_the_apps_page_and_presenting_carries_into_it(): void
    {
        $owner = User::factory()->create();
        $deck = Deck::factory()->for($owner)->create(['name' => 'Launch deck']);

        $this->actingAs($owner)->get(route('decks.edit', [$deck->id, 'present' => 1]))->assertOk()
            ->assertViewIs('app.editor-frame')
            ->assertSee('Launch deck')
            ->assertSee('New meeting')
            ->assertSee('src="'.e(route('decks.edit', [$deck->id, 'present' => 1, 'frame' => 1])).'"', false)
            ->assertDontSee('window.DECK_EDITOR', false)
            ->assertHeader('X-Frame-Options', 'SAMEORIGIN');
    }

    public function test_a_save_is_refused_when_another_window_saved_first(): void
    {
        $owner = User::factory()->create();
        $deck = Deck::factory()->for($owner)->create();
        $doc = ['v' => 1, 'slides' => [['id' => 'a', 'bg' => ['t' => 'color', 'c' => '#000000'], 'els' => []], ['id' => 'b', 'els' => []], ['id' => 'c', 'els' => []]]];

        $saved = $this->actingAs($owner)->putJson(route('decks.update', $deck->id), ['doc' => $doc, 'version' => 1])->assertOk()->json('data');
        $this->assertSame([2, 3], [$saved['version'], $saved['slides']]);

        $this->actingAs($owner)->putJson(route('decks.update', $deck->id), ['doc' => ['v' => 1, 'slides' => []], 'version' => 1])
            ->assertStatus(409)->assertJsonPath('version', 2)->assertJsonPath('success', false);
        $this->actingAs($owner)->putJson(route('decks.update', $deck->id), ['doc' => $doc])->assertStatus(422);

        $fresh = $deck->fresh();
        $this->assertSame([2, 3, '#000000'], [$fresh->version, $fresh->slide_count, $fresh->doc['slides'][0]['bg']['c']]);
    }

    public function test_a_deck_can_be_renamed_without_its_slides(): void
    {
        $owner = User::factory()->create();
        $deck = Deck::factory()->for($owner)->create();

        $this->actingAs($owner)->putJson(route('decks.update', $deck->id), ['name' => '<b>Sales</b> pitch'])->assertOk()->assertJsonPath('data.name', 'Sales pitch');
        $this->actingAs($owner)->putJson(route('decks.update', $deck->id), ['name' => '   '])->assertStatus(422)->assertJsonPath('message', 'Nothing to save.');

        $this->assertSame(['Sales pitch', 2], [$deck->fresh()->name, $deck->fresh()->slide_count]);
    }

    public function test_a_copy_has_its_own_play_link(): void
    {
        $owner = User::factory()->create();
        $deck = Deck::factory()->for($owner)->create(['name' => 'Webinar slides', 'version' => 7]);

        $copy = $this->actingAs($owner)->postJson(route('decks.duplicate', $deck->id))->assertOk()->json('data');

        $this->assertSame(['Webinar slides (copy)', 1, 2], [$copy['name'], $copy['version'], $copy['slides']]);
        $row = Deck::findOrFail($copy['id']);
        $this->assertNotSame($deck->play_token, $row->play_token);
        $this->assertSame($deck->doc, $row->doc);
    }

    public function test_a_picture_goes_into_the_library_and_counts_as_storage(): void
    {
        $owner = User::factory()->create();
        $deck = Deck::factory()->for($owner)->create();

        $data = $this->actingAs($owner)->post(route('decks.images', $deck->id), ['file' => UploadedFile::fake()->image('Team photo.png', 64, 48)], ['Accept' => 'application/json'])
            ->assertOk()->json('data');

        $this->assertStringStartsWith('/media/asset?p=media/'.$owner->id.'/decks/', $data['src']);
        $this->assertSame([64, 48, false], [$data['width'], $data['height'], $data['gif']]);
        $media = MeetMedia::sole();
        $this->assertSame(['image', 'deck', 'Team photo.png', $deck->id], [$media->kind, $media->source, $media->name, $media->meta['deckId']]);
        Storage::disk(MediaStorage::diskName())->assertExists($media->path);
        $this->assertSame($media->sizeBytes, app(UsageMeter::class)->storageUsedBytes($owner));
        $this->assertTrue(DeckDocument::ownPicture($data['src'], $owner->id));
    }

    public function test_only_pictures_are_taken_and_not_into_a_full_library(): void
    {
        $owner = User::factory()->create();
        $deck = Deck::factory()->for($owner)->create();

        $this->actingAs($owner)->post(route('decks.images', $deck->id), ['file' => UploadedFile::fake()->create('notes.pdf', 20, 'application/pdf')], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonPath('message', 'Use a JPG, PNG, WebP or GIF picture.');
        $this->actingAs($owner)->post(route('decks.images', $deck->id), [], ['Accept' => 'application/json'])->assertStatus(422);

        MeetMedia::create([
            'usersId' => $owner->id, 'kind' => 'video', 'source' => 'record', 'name' => 'Old.mp4',
            'sizeBytes' => app(UsageMeter::class)->storageCapBytes($owner), 'status' => 'ready', 'delete_status' => 'active',
        ]);
        $this->actingAs($owner)->post(route('decks.images', $deck->id), ['file' => UploadedFile::fake()->image('a.png')], ['Accept' => 'application/json'])
            ->assertStatus(413)->assertJsonPath('message', fn (string $m) => str_contains($m, 'Your library is full'));

        $this->assertSame(['Old.mp4'], MeetMedia::pluck('name')->all());
        $this->assertSame([], Storage::disk(MediaStorage::diskName())->allFiles());
    }

    public function test_deleting_a_deck_removes_the_pictures_no_other_deck_shows(): void
    {
        $owner = User::factory()->create();
        $disk = Storage::disk(MediaStorage::diskName());
        $paths = [];
        foreach (['only', 'shared'] as $name) {
            $paths[$name] = 'media/'.$owner->id.'/decks/2026/12/'.str_pad($name, 32, 'x').'.png';
            $disk->put($paths[$name], 'png');
            MeetMedia::create(['usersId' => $owner->id, 'kind' => 'image', 'source' => 'deck', 'name' => $name.'.png', 'path' => $paths[$name], 'sizeBytes' => 3, 'status' => 'ready', 'delete_status' => 'active']);
        }
        $slide = fn (array $srcs) => ['v' => 1, 'slides' => [['id' => 's', 'els' => array_map(fn (string $p) => ['id' => uniqid(), 't' => 'img', 'x' => 0, 'y' => 0, 'w' => 10, 'h' => 10, 'src' => '/media/asset?p='.$p], $srcs)]]];
        $leaving = Deck::factory()->for($owner)->create(['doc' => $slide([$paths['only'], $paths['shared']])]);
        $staying = Deck::factory()->for($owner)->create(['doc' => $slide([$paths['shared']])]);

        $this->actingAs($owner)->deleteJson(route('decks.destroy', $leaving->id))->assertOk();

        $this->assertSame([$staying->id], Deck::pluck('id')->all());
        $disk->assertMissing($paths['only']);
        $disk->assertExists($paths['shared']);
        $this->assertSame(['only.png' => 'deleted', 'shared.png' => 'active'], MeetMedia::pluck('delete_status', 'name')->all());
    }

    public function test_the_play_link_needs_no_login(): void
    {
        $deck = Deck::factory()->mobile()->create(['name' => 'On stage', 'version' => 4]);

        $this->getJson(route('decks.play', ['token' => $deck->play_token, 'v' => 4]))->assertOk()
            ->assertJsonPath('name', 'On stage')->assertJsonPath('w', 1080)->assertJsonPath('h', 1920)->assertJsonPath('version', 4)
            ->assertJsonPath('doc.slides.1.els.0.tx', 'Thank you')
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        $this->getJson('/deck/'.str_repeat('z', 40))->assertNotFound();
        $this->assertStringContainsString('v=4', $deck->playUrl());
    }

    public function test_the_icons_are_plain_drawings(): void
    {
        $icons = $this->actingAs(User::factory()->create())->getJson(route('decks.icons'))->assertOk()->json('data');

        $this->assertGreaterThan(1000, count($icons));
        $this->assertArrayHasKey('heart', $icons);
        foreach (['heart', 'star', 'rocket'] as $name) {
            $this->assertTrue(DeckDocument::plainSvg($icons[$name]), $name);
        }
    }

    public function test_every_font_the_deck_editor_offers_also_shows_on_the_stage(): void
    {
        $owner = User::factory()->create();
        $fonts = $this->actingAs($owner)->get(route('decks.edit', [Deck::factory()->for($owner)->create()->id, 'frame' => 1]))->assertOk()->viewData('config')['fonts'];
        preg_match('/D\.FONTS = \(window\.MEETLY_DECK_FONTS \|\| \[(.*?)\]\)/s', (string) file_get_contents(public_path('deck-app/js/deck-render.js')), $found);
        $drawn = array_map(fn (string $font) => trim($font, " '\n\r"), explode(',', $found[1] ?? ''));

        $this->assertContains('Instrument Sans', $fonts);
        $this->assertSame([], array_values(array_diff($fonts, $drawn)), 'The room and the player draw only the fonts in deck-render.js.');
    }

    public function test_the_meeting_room_and_the_video_editor_offer_the_decks_on_the_free_plan(): void
    {
        $owner = User::factory()->create();
        $room = $this->meetRoom($owner);

        $html = $this->actingAs($owner)->get(route('room', $room->code))->assertOk()
            ->assertSee('deck-app/js/deck-render.js', false)
            ->assertSee('meet-app/js/meet-decks.js', false)
            ->getContent();
        $this->assertSame(1, preg_match('#<script>window\.MEET = (.+?);</script>#s', $html, $m));
        $config = json_decode($m[1], true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(['list' => route('decks.list'), 'page' => route('decks.index')], $config['decks']);

        $this->app['auth']->forgetGuards();
        $guestHtml = $this->actingAs(User::factory()->create())->get(route('room', $room->code))->assertOk()->getContent();
        $this->assertSame(1, preg_match('#<script>window\.MEET = (.+?);</script>#s', $guestHtml, $g));
        $this->assertArrayNotHasKey('decks', json_decode($g[1], true, 512, JSON_THROW_ON_ERROR));

        $this->app['auth']->forgetGuards();
        $editor = $this->actingAs($owner)->get(route('editor', ['frame' => 1]))->assertOk()
            ->assertSee('deck-app/js/deck-render.js', false)
            ->assertSee('studio-app/js/studio-decks.js', false)
            ->assertSee('studio-app/css/studio-decks.css', false);
        $this->assertSame(['list' => route('decks.list'), 'page' => route('decks.index')], $editor->viewData('config')['decks']);
        $this->assertArrayHasKey('gallery-horizontal-end', $editor->viewData('icons'));
    }

    public function test_deleting_the_account_deletes_its_decks(): void
    {
        Queue::fake();
        $owner = User::factory()->create();
        Deck::factory()->for($owner)->count(2)->create();
        $other = Deck::factory()->create();

        app(AccountDeletion::class)->delete($owner, 'Asked to');

        $this->assertSame([$other->id], Deck::pluck('id')->all());
    }
}
