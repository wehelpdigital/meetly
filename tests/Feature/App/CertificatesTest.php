<?php

namespace Tests\Feature\App;

use App\Models\Certificate;
use App\Models\CertificateDesign;
use App\Models\MeetRoom;
use App\Models\User;
use App\Services\Certificates\Certificates;
use App\Support\LiveList;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Certificates of attendance, the account's side (every plan): designs made
 * from a ready-made one on any paper (or a custom size in mm or inches),
 * the builder saving a design made safe, pictures in the owner's own media,
 * copies, deleting (not while a meeting uses it), the preview to print, and
 * a certificate's own page by its code (genuine, taken back, not found).
 */
class CertificatesTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_page_shows_the_ready_made_designs_and_is_on_every_plan(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get(route('certificates.index'))
            ->assertOk()
            ->assertSee('Free on every plan')
            ->assertSee('Classic gold')
            ->assertSee('Training badge')
            ->assertSee('data-template="art-deco"', false)
            ->assertSee(route('certificates.index'), false)
            ->assertSee('No designs yet');
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: float, 2: float, 3: string}>
     */
    public static function papers(): array
    {
        return [
            'A4 lying down' => [['paper' => 'a4', 'orientation' => 'landscape'], 297, 210, 'landscape'],
            'Letter standing up' => [['paper' => 'letter', 'orientation' => 'portrait'], 215.9, 279.4, 'portrait'],
            'Long bond' => [['paper' => 'long', 'orientation' => 'landscape'], 330.2, 215.9, 'landscape'],
            'A3' => [['paper' => 'a3', 'orientation' => 'landscape'], 420, 297, 'landscape'],
            'Half letter' => [['paper' => 'halfletter', 'orientation' => 'portrait'], 139.7, 215.9, 'portrait'],
            'Custom in mm' => [['paper' => 'custom', 'orientation' => 'landscape', 'unit' => 'mm', 'width' => 200, 'height' => 150], 200, 150, 'landscape'],
            'Custom in inches' => [['paper' => 'custom', 'orientation' => 'landscape', 'unit' => 'in', 'width' => 8, 'height' => 10], 203.2, 254, 'portrait'],
        ];
    }

    /** @param  array<string, mixed>  $paper */
    #[DataProvider('papers')]
    public function test_a_design_is_made_from_a_ready_made_one_on_any_paper(array $paper, float $width, float $height, string $orientation): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->post(route('certificates.designs.store'), ['template' => 'classic-gold'] + $paper);

        $design = CertificateDesign::where('user_id', $user->id)->sole();
        $response->assertRedirect(route('certificates.designs.edit', $design->id));
        $this->assertSame('Classic gold', $design->name);
        $this->assertEqualsWithDelta($width, $design->width_mm, 0.05);
        $this->assertEqualsWithDelta($height, $design->height_mm, 0.05);
        $this->assertSame($orientation, $design->orientation);

        // the words are sized for the paper: on A4 the name is 46 pt
        $name = collect($design->design['elements'])->firstWhere('tx', '{name}');
        $this->assertEqualsWithDelta(46 * min($width, $height) / 210, $name['size'], 0.1);
    }

    public function test_a_custom_size_too_small_or_too_big_is_refused(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->from(route('certificates.index'))->post(route('certificates.designs.store'), [
            'template' => 'minimal', 'paper' => 'custom', 'orientation' => 'landscape', 'unit' => 'mm', 'width' => 30, 'height' => 150,
        ])->assertRedirect(route('certificates.index'))->assertSessionHasErrorsIn('design', ['width']);

        $this->actingAs($user)->post(route('certificates.designs.store'), [
            'template' => 'minimal', 'paper' => 'custom', 'orientation' => 'landscape', 'unit' => 'in', 'width' => 8, 'height' => 30,
        ])->assertSessionHasErrorsIn('design', ['height']);

        $this->assertSame(0, CertificateDesign::count());
    }

    public function test_the_builder_is_only_for_the_owner(): void
    {
        $design = CertificateDesign::factory()->create();
        $other = User::factory()->create();

        $this->actingAs($design->user)->get(route('certificates.designs.edit', $design->id))
            ->assertOk()
            ->assertSee('data-builder', false)
            ->assertSee('certBuilder(', false);

        $this->actingAs($other)->get(route('certificates.designs.edit', $design->id))->assertNotFound();
        $this->actingAs($other)->putJson(route('certificates.designs.update', $design->id), ['name' => 'Mine', 'paper' => 'a4', 'orientation' => 'landscape', 'w' => 297, 'h' => 210, 'page' => ['elements' => []]])->assertNotFound();
        $this->actingAs($other)->delete(route('certificates.designs.destroy', $design->id))->assertNotFound();
        $this->actingAs($other)->get(route('certificates.designs.preview', $design->id))->assertNotFound();
        $this->assertSame('Classic gold', $design->fresh()->name);
    }

    public function test_saving_a_design_makes_it_safe(): void
    {
        $design = CertificateDesign::factory()->create();
        $owner = $design->user;
        $own = 'media/'.$owner->id.'/certificates/2026/12/abcdefghijklmnop.png';

        $this->actingAs($owner)->putJson(route('certificates.designs.update', $design->id), [
            'name' => '  School recognition ',
            'paper' => 'a5',
            'orientation' => 'portrait',
            'w' => 100,
            'h' => 100,
            'page' => [
                'bg' => 'red; background:url(x)',
                'bgImage' => 'media/999/certificates/someone-else.png',
                'frame' => 'stars',
                'c1' => '#123ABC',
                'font' => 'comic-sans',
                'elements' => [
                    ['id' => 'name', 't' => 'text', 'tx' => '<b>{name}</b>', 'x' => 0.1, 'y' => 0.4, 'w' => 0.8, 'h' => 0.1, 'size' => 999, 'color' => 'javascript:alert(1)'],
                    ['t' => 'image', 'src' => $own, 'x' => 0.4, 'y' => 0.1, 'w' => 0.2, 'h' => 0.1],
                    ['t' => 'signature', 'src' => '../../../.env', 'name' => '{host}', 'role' => 'Principal'],
                    ['t' => 'iframe', 'src' => 'https://evil.example'],
                ],
            ],
        ])->assertOk()->assertJsonPath('message', 'Saved.');

        $design->refresh();
        $page = $design->design;
        $this->assertSame('School recognition', $design->name);
        $this->assertSame('a5', $design->paper);
        $this->assertSame([148.0, 210.0], [$design->width_mm, $design->height_mm]);
        $this->assertSame('#ffffff', $page['bg']);
        $this->assertNull($page['bgImage']);
        $this->assertSame('stars', $page['frame']);
        $this->assertSame('#123abc', $page['c1']);
        $this->assertSame('jakarta', $page['font']);
        $this->assertCount(3, $page['elements']);
        [$text, $image, $signature] = $page['elements'];
        $this->assertSame('name', $text['id']);
        $this->assertEquals(160, $text['size']);
        $this->assertSame('#111827', $text['color']);
        $this->assertSame($own, $image['src']);
        $this->assertNull($signature['src']);
        $this->assertSame('Principal', $signature['role']);

        // the words are shown as words, never as HTML
        $this->actingAs($owner)->get(route('certificates.designs.preview', $design->id))
            ->assertOk()
            ->assertSee('&lt;b&gt;Juan Dela Cruz&lt;/b&gt;', false)
            ->assertDontSee('<b>Juan', false);
    }

    public function test_a_custom_size_from_the_builder_is_kept_in_range(): void
    {
        $design = CertificateDesign::factory()->create();

        $this->actingAs($design->user)->putJson(route('certificates.designs.update', $design->id), [
            'name' => 'Card', 'paper' => 'custom', 'orientation' => 'landscape', 'w' => 20, 'h' => 100, 'page' => ['elements' => []],
        ])->assertUnprocessable()->assertJsonValidationErrors(['w']);

        $this->actingAs($design->user)->putJson(route('certificates.designs.update', $design->id), [
            'name' => 'Card', 'paper' => 'custom', 'orientation' => 'landscape', 'w' => 100, 'h' => 150.06, 'page' => ['elements' => []],
        ])->assertOk();
        $this->assertSame([100.0, 150.1, 'portrait'], [$design->fresh()->width_mm, $design->fresh()->height_mm, $design->fresh()->orientation]);
    }

    public function test_a_picture_goes_into_the_owners_own_media(): void
    {
        Storage::fake(config('filesystems.default'));
        $user = User::factory()->create();

        $path = $this->actingAs($user)->post(route('certificates.pictures'), ['picture' => UploadedFile::fake()->image('signature.png', 600, 200)], ['Accept' => 'application/json'])
            ->assertOk()
            ->json('path');

        $this->assertStringStartsWith('media/'.$user->id.'/certificates/', $path);
        Storage::disk(config('filesystems.default'))->assertExists($path);

        $this->actingAs($user)->post(route('certificates.pictures'), ['picture' => UploadedFile::fake()->create('notes.pdf', 10, 'application/pdf')], ['Accept' => 'application/json'])
            ->assertUnprocessable();
    }

    public function test_a_design_can_be_copied_and_deleted_but_not_while_a_meeting_uses_it(): void
    {
        $design = CertificateDesign::factory()->create(['name' => 'Seminar']);
        $owner = $design->user;
        $room = MeetRoom::create([
            'usersId' => $owner->id, 'code' => MeetRoom::newCode(), 'title' => 'Online Selling 101', 'mode' => 'meeting', 'engine' => 'p2p',
            'status' => 'idle', 'delete_status' => 'active', 'certificates' => ['on' => true, 'designId' => $design->id],
        ]);

        $this->actingAs($owner)->post(route('certificates.designs.copy', $design->id))->assertRedirect();
        $this->assertSame(['Seminar', 'Seminar (copy)'], CertificateDesign::where('user_id', $owner->id)->orderBy('id')->pluck('name')->all());

        $this->actingAs($owner)->from(route('certificates.index'))->delete(route('certificates.designs.destroy', $design->id))
            ->assertRedirect(route('certificates.index'))
            ->assertSessionHas('error', fn (string $m) => str_contains($m, 'Online Selling 101'));
        $this->assertNotSoftDeleted($design);

        $room->forceFill(['certificates' => ['on' => false, 'designId' => $design->id]])->save();
        $this->actingAs($owner)->delete(route('certificates.designs.destroy', $design->id))->assertRedirect(route('certificates.index'));
        $this->assertSoftDeleted($design);
    }

    public function test_the_preview_is_sized_to_the_paper_and_never_in_search(): void
    {
        $design = CertificateDesign::factory()->paper('letter', 'portrait')->create();

        $this->actingAs($design->user)->get(route('certificates.designs.preview', $design->id))
            ->assertOk()
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
            ->assertSee('@page { size: 215.9mm 279.4mm; margin: 0; }', false)
            ->assertSee('Juan Dela Cruz')
            ->assertSee('Print or save as PDF');
    }

    public function test_certificates_given_come_ten_a_page_and_are_searched_by_name_meeting_or_code(): void
    {
        $design = CertificateDesign::factory()->create();
        $owner = User::findOrFail($design->user_id);
        Certificate::factory()->count(11)->for($design, 'design')->sequence(fn ($s) => ['name' => 'Student '.($s->index + 1)])->create();
        $maria = Certificate::factory()->for($design, 'design')->create(['name' => 'Maria Santos', 'event' => 'Basic Bookkeeping']);
        Certificate::factory()->create(['name' => 'Someone else’s student', 'event' => 'Basic Bookkeeping']);

        $this->actingAs($owner)->get(route('certificates.index'))
            ->assertOk()
            ->assertSee('Certificates given')
            ->assertSee('Maria Santos')
            ->assertSee('1–10 of 12 certificates')
            ->assertDontSee('Student 1<', false);
        $this->get(route('certificates.index', ['page' => 2]))->assertOk()->assertSee('Student 1<', false)->assertSee('Student 2<', false);

        $this->get(route('certificates.index', ['q' => 'bookkeeping']), [LiveList::HEADER => 'given'])
            ->assertOk()
            ->assertHeader(LiveList::HEADER, 'given')
            ->assertSee('Maria Santos')
            ->assertDontSee('Student 3')
            ->assertDontSee('Someone else’s student');
        $this->get(route('certificates.index', ['q' => $maria->code]))->assertOk()->assertSee('Maria Santos')->assertDontSee('Student 4');
        $this->get(route('certificates.index', ['q' => 'piano']))->assertOk()->assertSee('No certificates match “piano”');
    }

    public function test_a_certificate_page_shows_it_is_genuine(): void
    {
        $certificate = Certificate::factory()->create(['name' => 'Maria Santos', 'event' => 'Basic Bookkeeping']);

        $this->get(route('certificates.show', strtolower($certificate->code)))
            ->assertOk()
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
            ->assertSee('This certificate is genuine')
            ->assertSee('Maria Santos')
            ->assertSee('Basic Bookkeeping')
            ->assertSee($certificate->code)
            ->assertSee('data-cert-sheet', false)
            ->assertSee($certificate->printUrl(), false);

        $this->get(route('certificates.print', $certificate->code))
            ->assertOk()
            ->assertSee('@page { size: 297mm 210mm; margin: 0; }', false)
            ->assertSee('Maria Santos');

        $this->get(route('certificates.find', ['code' => strtolower(str_replace('-', ' ', $certificate->code))]))
            ->assertRedirect(route('certificates.show', $certificate->code));
    }

    public function test_a_certificate_taken_back_or_not_found_says_so(): void
    {
        $certificate = Certificate::factory()->revoked()->create(['name' => 'Maria Santos']);

        $this->get(route('certificates.show', $certificate->code))
            ->assertOk()
            ->assertSee('This certificate was taken back')
            ->assertSee('Maria Santos')
            ->assertDontSee('data-cert-sheet', false);
        $this->get(route('certificates.print', $certificate->code))->assertNotFound();

        $this->get(route('certificates.show', 'AAAA-BBBB-CCCC'))
            ->assertNotFound()
            ->assertSee('find this certificate')
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        $this->get(route('certificates.find', ['code' => 'nope']))->assertNotFound();
    }

    public function test_a_certificate_keeps_the_design_it_was_given_with(): void
    {
        $certificate = Certificate::factory()->create();
        $design = $certificate->design;

        $design->forceFill(['design' => ['frame' => 'none'] + $design->design, 'width_mm' => 148, 'height_mm' => 210])->save();
        $design->delete();

        $this->get(route('certificates.print', $certificate->code))
            ->assertOk()
            ->assertSee('@page { size: 297mm 210mm; margin: 0; }', false);
        $this->assertSame('gold', $certificate->fresh()->snapshot['frame']);
        $this->assertSame(Certificates::normalizeCode(strtolower($certificate->code)), $certificate->code);
    }
}
