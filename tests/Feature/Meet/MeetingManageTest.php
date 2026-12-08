<?php

namespace Tests\Feature\Meet;

use App\Models\MeetMedia;
use App\Models\MeetRegistration;
use App\Models\User;
use App\Services\Meet\MeetRooms;
use App\Support\PublicUrl;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * A meeting's own page: Free accounts see the paid parts locked; a paid owner
 * saves the join form (questions cleaned, reminders, thank-you link), exports
 * registrations and attendance as CSV (formulas neutralised), saves a public
 * https webhook with a fresh secret and sends a test. Every owner sees the
 * files shared in the meeting's chat and can delete them. Only the owner gets in.
 */
class MeetingManageTest extends TestCase
{
    use MakesMeetings;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake(['hooks.example.com/*' => Http::response('ok', 200), '*' => Http::response('', 200)]);
        MeetRooms::flush();
        $this->withoutLiveKit();
        PublicUrl::resolveUsing(fn (string $host) => $host === 'intranet.example.com' ? ['192.168.1.10'] : ['93.184.216.34']);
    }

    protected function tearDown(): void
    {
        PublicUrl::resolveUsing(null);
        parent::tearDown();
    }

    public function test_free_accounts_see_the_paid_parts_locked(): void
    {
        $owner = User::factory()->create();
        $room = $this->meetRoom($owner);

        $this->actingAs($owner)->get(route('meetings.show', $room->id))->assertOk()->assertSee('Upgrade to Starter');
        $this->actingAs($owner)->put(route('meetings.join-form', $room->id), ['enabled' => 1, 'phone' => 'off'])->assertSessionHas('error');
        $this->actingAs($owner)->get(route('meetings.export.registrations', $room->id))->assertRedirect();
        $this->assertNull($room->fresh()->joinForm);
    }

    public function test_only_the_owner_opens_it(): void
    {
        $room = $this->meetRoom(User::factory()->onPlan('starter')->create());

        $this->actingAs(User::factory()->onPlan('starter')->create())->get(route('meetings.show', $room->id))->assertNotFound();
    }

    public function test_a_paid_owner_saves_the_join_form_and_reminders(): void
    {
        $owner = User::factory()->onPlan('starter')->create();
        $room = $this->meetRoom($owner, ['scheduledAt' => now()->addDays(2)]);

        $this->actingAs($owner)->put(route('meetings.join-form', $room->id), [
            'enabled' => 1,
            'intro' => 'Tell us about you',
            'phone' => 'required',
            'fields' => [
                ['id' => 'company', 'label' => 'Company <b>name</b>', 'type' => 'text', 'required' => 1],
                ['id' => 'size', 'label' => 'Team size', 'type' => 'select', 'options' => "1-5\n6-20\n6-20"],
                ['id' => 'blank', 'label' => '   ', 'type' => 'text'],
            ],
            'redirectUrl' => 'https://example.com/thanks',
            'reminders' => [1440, 60],
        ])->assertRedirect(route('meetings.show', $room->id).'#form');

        $room->refresh();
        $this->assertTrue($room->joinForm['enabled']);
        $this->assertSame('required', $room->joinForm['phone']);
        $this->assertSame(['Company name', 'Team size'], array_column($room->joinForm['fields'], 'label'));
        $this->assertSame(['1-5', '6-20'], $room->joinForm['fields'][1]['options']);
        $this->assertSame('https://example.com/thanks', $room->joinForm['redirectUrl']);
        $this->assertSame([1440, 60], $room->reminders['offsets']);

        $this->actingAs($owner)->get(route('meetings.show', $room->id))->assertOk()->assertSee('Company name')->assertSee('Preview the form');
    }

    public function test_csv_exports_have_the_answers_and_no_formulas(): void
    {
        $owner = User::factory()->onPlan('starter')->create();
        $room = $this->meetRoom($owner, ['joinForm' => ['enabled' => true, 'fields' => [['id' => 'company', 'label' => 'Company', 'type' => 'text']]]]);
        $registration = MeetRegistration::create([
            'roomId' => $room->id, 'token' => MeetRegistration::newToken(), 'name' => '=HYPERLINK("evil")', 'email' => 'ana@example.com',
            'answers' => ['company' => ['label' => 'Company', 'value' => 'Acme']],
        ]);
        $joined = $this->joinAsGuest($room, 'Ana', ['registration' => $registration->token]);
        $this->assertNotEmpty($joined['peerId']);

        $csv = $this->actingAs($owner)->get(route('meetings.export.registrations', $room->id))->assertOk()->streamedContent();
        $this->assertStringContainsString('Name,E-mail,Phone', $csv);
        $this->assertStringContainsString('Company', $csv);
        $this->assertStringContainsString("'=HYPERLINK", $csv);
        $this->assertStringContainsString('Acme', $csv);

        $attendance = $this->actingAs($owner)->get(route('meetings.export.attendance', $room->id))->assertOk()->streamedContent();
        $this->assertStringContainsString('Ana,ana@example.com', $attendance);
    }

    public function test_webhooks_must_be_public_and_can_be_tested(): void
    {
        $owner = User::factory()->onPlan('starter')->create();
        $room = $this->meetRoom($owner);

        $this->actingAs($owner)->put(route('meetings.webhook', $room->id), ['webhookUrl' => 'https://intranet.example.com/hook'])
            ->assertSessionHasErrors('webhookUrl', null, 'webhook');
        $this->assertNull($room->fresh()->webhookUrl);

        $this->actingAs($owner)->put(route('meetings.webhook', $room->id), ['webhookUrl' => 'https://hooks.example.com/meetly'])->assertSessionHas('success');
        $secret = $room->fresh()->webhookSecret;
        $this->assertSame(40, strlen((string) $secret));

        $this->actingAs($owner)->post(route('meetings.webhook.test', $room->id))->assertSessionHas('success');
        Http::assertSent(fn ($r) => $r->url() === 'https://hooks.example.com/meetly' && $r->header('X-Meetly-Event')[0] === 'test');

        $this->actingAs($owner)->put(route('meetings.webhook', $room->id), ['webhookUrl' => '']);
        $this->assertNull($room->fresh()->webhookSecret);
    }

    public function test_the_owner_can_take_someone_off_the_list(): void
    {
        $owner = User::factory()->onPlan('starter')->create();
        $room = $this->meetRoom($owner, ['joinForm' => ['enabled' => true]]);
        $registration = MeetRegistration::create(['roomId' => $room->id, 'token' => MeetRegistration::newToken(), 'name' => 'Ana', 'email' => 'ana@example.com']);

        $this->actingAs($owner)->delete(route('meetings.registrations.cancel', [$room->id, $registration->id]))->assertSessionHas('success');

        $this->assertNotNull($registration->fresh()->cancelledAt);
        auth()->logout();
        $this->join($room, 'Ana', ['registration' => $registration->token])->assertForbidden();
    }

    public function test_the_owner_lists_and_deletes_files_shared_in_the_chat(): void
    {
        $owner = User::factory()->create();
        $room = $this->meetRoom($owner);
        $other = $this->meetRoom($owner);
        $file = $this->sharedFile($owner, $room->id, 'agenda.pdf');
        $elsewhere = $this->sharedFile($owner, $other->id, 'other-meeting.pdf');

        $this->actingAs($owner)->get(route('meetings.show', $room->id))->assertOk()
            ->assertSee('Shared files')->assertSee('agenda.pdf')->assertDontSee('other-meeting.pdf');

        $this->actingAs(User::factory()->create())
            ->delete(route('meetings.files.destroy', [$room->id, $file->id]))->assertNotFound();
        $this->actingAs($owner)->delete(route('meetings.files.destroy', [$room->id, $elsewhere->id]))->assertNotFound();

        $this->actingAs($owner)->delete(route('meetings.files.destroy', [$room->id, $file->id]))
            ->assertRedirect(route('meetings.show', $room->id).'#files');
        $this->assertSame('deleted', $file->fresh()->delete_status);
        $this->assertSame('active', $elsewhere->fresh()->delete_status);
    }

    private function sharedFile(User $owner, int $roomId, string $name): MeetMedia
    {
        return MeetMedia::create([
            'usersId' => $owner->id, 'kind' => 'file', 'source' => 'chat', 'name' => $name, 'path' => 'media/'.$owner->id.'/chat/'.$name,
            'mime' => 'application/pdf', 'sizeBytes' => 2048, 'status' => 'ready', 'meta' => ['roomId' => $roomId, 'by' => 'Ana'], 'delete_status' => 'active',
        ]);
    }
}
