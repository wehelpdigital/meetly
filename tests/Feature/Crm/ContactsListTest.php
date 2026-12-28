<?php

namespace Tests\Feature\Crm;

use App\Models\CrmActivity;
use App\Models\CrmContact;
use App\Models\CrmField;
use App\Models\CrmTag;
use App\Models\MeetRoom;
use App\Models\User;
use App\Services\Meet\MeetRooms;
use App\Support\LiveList;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Meet\MakesMeetings;
use Tests\TestCase;

/**
 * The Contacts list: only the owner's people, searched and filtered by tag, meeting, where they came from and what
 * they did, in the order asked; add one by hand (an e-mail already there is merged); tick some, or all that match,
 * to tag, untag or delete them; and the spreadsheet of what the list shows.
 */
class ContactsListTest extends TestCase
{
    use MakesMeetings;
    use RefreshDatabase;

    private User $owner;

    private MeetRoom $webinar;

    private MeetRoom $meeting;

    protected function setUp(): void
    {
        parent::setUp();
        MeetRooms::flush();
        $this->owner = User::factory()->create();
        $this->webinar = $this->meetRoom($this->owner, ['title' => 'Vlogging webinar', 'mode' => 'webinar']);
        $this->meeting = $this->meetRoom($this->owner, ['title' => 'Coaching call']);
    }

    private function contact(string $email, array $attributes = []): CrmContact
    {
        return CrmContact::factory()->create(['user_id' => $this->owner->id, 'email' => $email] + $attributes);
    }

    private function did(CrmContact $contact, string $kind, MeetRoom $room, array $attributes = []): CrmActivity
    {
        return CrmActivity::factory()->create(['contact_id' => $contact->id, 'user_id' => $contact->user_id, 'room_id' => $room->id, 'kind' => $kind] + $attributes);
    }

    /** @return list<int> the contacts the list shows, in order */
    private function listed(array $query = []): array
    {
        $html = $this->actingAs($this->owner)->get(route('contacts.index', $query))->assertOk()->getContent();
        preg_match_all('/data-contact="(\d+)"/', $html, $m);

        return array_map('intval', $m[1]);
    }

    public function test_a_new_account_is_told_how_its_contacts_fill_in(): void
    {
        $this->actingAs($this->owner)->get(route('contacts.index'))
            ->assertOk()
            ->assertSee('data-contacts-empty', false)
            ->assertSee('Your contacts fill in by themselves')
            ->assertSee('Guests who only type a name can’t be saved');
    }

    public function test_the_side_menu_has_contacts(): void
    {
        $this->actingAs($this->owner)->get(route('dashboard'))
            ->assertOk()
            ->assertSee(route('contacts.index'), false);
    }

    public function test_it_shows_only_the_owners_contacts_and_searches_name_email_and_phone(): void
    {
        $ana = $this->contact('ana@example.com', ['name' => 'Ana Santos', 'phone' => '0917 555 1234']);
        $ben = $this->contact('ben@shop.ph', ['name' => 'Ben Cruz']);
        $other = CrmContact::factory()->create(['email' => 'eve@example.com']);

        $this->assertEqualsCanonicalizing([$ana->id, $ben->id], $this->listed());
        $this->assertSame([$ana->id], $this->listed(['q' => 'santos']));
        $this->assertSame([$ben->id], $this->listed(['q' => 'SHOP.PH']));
        $this->assertSame([$ana->id], $this->listed(['q' => '555']));
        $this->assertSame([], $this->listed(['q' => 'eve']));
        $this->assertSame([], $this->listed(['q' => '%']));

        $this->actingAs($this->owner)->get(route('contacts.show', $other->id))->assertNotFound();
        $this->actingAs($this->owner)->put(route('contacts.update', $other->id), ['email' => 'x@example.com'])->assertNotFound();
        $this->actingAs($this->owner)->delete(route('contacts.destroy', $other->id))->assertNotFound();
        $this->assertModelExists($other);
    }

    public function test_it_filters_by_tag_meeting_source_and_what_they_did(): void
    {
        $vip = CrmTag::factory()->create(['user_id' => $this->owner->id, 'name' => 'VIP']);
        $ana = $this->contact('ana@example.com', ['source' => 'webinar']);
        $ben = $this->contact('ben@example.com', ['source' => 'webinar']);
        $cara = $this->contact('cara@example.com', ['source' => 'booking']);
        $dan = $this->contact('dan@example.com', ['source' => 'import']);
        $ana->tags()->attach($vip->id, ['auto' => false, 'created_at' => now()]);

        $this->did($ana, 'registered', $this->webinar);
        $this->did($ana, 'joined', $this->webinar, ['seconds' => 1800]);
        $this->did($ana, 'clicked_product', $this->webinar, ['data' => ['product' => 'Vlog Camera Kit']]);
        $this->did($ben, 'registered', $this->webinar);
        $this->did($ben, 'joined', $this->meeting);
        $this->did($cara, 'booked', $this->meeting);
        $this->did($cara, 'typed_code', $this->meeting, ['data' => ['code' => 'CAM']]);

        $this->assertSame([$ana->id], $this->listed(['tag' => $vip->id]));
        $this->assertEqualsCanonicalizing([$ana->id, $ben->id], $this->listed(['meeting' => $this->webinar->id]));
        $this->assertEqualsCanonicalizing([$ben->id, $cara->id], $this->listed(['meeting' => $this->meeting->id]));
        $this->assertSame([$cara->id], $this->listed(['source' => 'booking']));
        $this->assertEqualsCanonicalizing([$ana->id, $ben->id], $this->listed(['did' => 'came']));
        // came in to another meeting, not to the webinar they registered for
        $this->assertSame([$ben->id], $this->listed(['did' => 'noshow', 'meeting' => $this->webinar->id]));
        $this->assertSame([$cara->id], $this->listed(['did' => 'noshow']));
        $this->assertSame([$ana->id], $this->listed(['did' => 'clicked']));
        $this->assertSame([$cara->id], $this->listed(['did' => 'code']));
        $this->assertSame([$cara->id], $this->listed(['did' => 'booked']));
        $this->assertSame([$dan->id], $this->listed(['source' => 'import']));

        // the meeting filter offers the meetings that have contacts, as a window (a select meet-choices.js opens)
        $this->actingAs($this->owner)->get(route('contacts.index'))
            ->assertSee('Vlogging webinar')
            ->assertSee('<select id="ct-meeting" name="meeting" class="field">', false);
    }

    public function test_another_accounts_tag_or_meeting_matches_nobody(): void
    {
        $this->contact('ana@example.com');
        $theirs = CrmTag::factory()->create(['name' => 'VIP']);

        $this->assertSame([], $this->listed(['tag' => $theirs->id]));
    }

    public function test_it_sorts_by_last_seen_newest_name_and_email(): void
    {
        $zed = $this->contact('a-zed@example.com', ['name' => 'Zed', 'last_seen_at' => now()->subDays(5), 'created_at' => now()->subDay()]);
        $amy = $this->contact('z-amy@example.com', ['name' => 'Amy', 'last_seen_at' => now()->subHour(), 'created_at' => now()->subDays(9)]);
        $noName = $this->contact('mark@example.com', ['name' => null, 'last_seen_at' => now()->subDays(2), 'created_at' => now()->subDays(3)]);

        $this->assertSame([$amy->id, $noName->id, $zed->id], $this->listed());
        $this->assertSame([$zed->id, $noName->id, $amy->id], $this->listed(['sort' => 'newest']));
        $this->assertSame([$amy->id, $noName->id, $zed->id], $this->listed(['sort' => 'name']));
        $this->assertSame([$zed->id, $noName->id, $amy->id], $this->listed(['sort' => 'email']));
    }

    public function test_it_shows_fifty_a_page(): void
    {
        CrmContact::factory()->count(52)->create(['user_id' => $this->owner->id]);

        $this->assertCount(50, $this->listed());
        $this->assertCount(2, $this->listed(['page' => 2]));
        $this->actingAs($this->owner)->get(route('contacts.index'))->assertSee('52 contacts')->assertSee('Tick all 52')
            ->assertSee('1–50 of 52 contacts')
            ->assertSee(e(route('contacts.index', ['page' => 2])), false);
    }

    public function test_the_page_s_script_gets_only_the_list_as_it_is_searched_and_filtered(): void
    {
        $vip = CrmTag::factory()->create(['user_id' => $this->owner->id, 'name' => 'VIP']);
        $this->contact('ana@example.com', ['name' => 'Ana Reyes'])->tags()->attach($vip);
        $this->contact('anabel@example.com', ['name' => 'Anabel Cruz']);
        $this->contact('ben@example.com', ['name' => 'Ben Santos']);

        $response = $this->actingAs($this->owner)->get(route('contacts.index', ['q' => 'ana', 'tag' => $vip->id]), [LiveList::HEADER => 'contacts'])
            ->assertOk()
            ->assertHeader(LiveList::HEADER, 'contacts')
            ->assertSee('Ana Reyes')
            ->assertDontSee('Anabel Cruz')
            ->assertDontSee('Ben Santos')
            ->assertSee('1 contact');
        $this->assertStringNotContainsString('<html', $response->getContent());
        // the bulk actions still act on what the list shows
        $this->assertStringContainsString('name="tag" value="'.$vip->id.'"', $response->getContent());

        // the whole page: the spreadsheet link follows the list's search as it changes
        $this->get(route('contacts.index'))->assertOk()->assertSee('data-keeps-query', false)->assertSee('data-live-form', false);
    }

    public function test_one_added_by_hand_gets_its_tags_and_an_existing_email_is_merged(): void
    {
        $vip = CrmTag::factory()->create(['user_id' => $this->owner->id, 'name' => 'VIP']);

        $this->actingAs($this->owner)->post(route('contacts.store'), [
            'email' => ' Ana@Example.com ', 'name' => 'Ana Santos', 'notes' => 'Met at the expo',
            'tags' => [$vip->id], 'newTags' => ['Expo 2026'],
        ])->assertRedirect()->assertSessionHas('success', 'Contact added.');

        $ana = CrmContact::where('email', 'ana@example.com')->firstOrFail();
        $this->assertSame($this->owner->id, (int) $ana->user_id);
        $this->assertSame('manual', $ana->source);
        $this->assertSame('Met at the expo', $ana->notes);
        $this->assertEqualsCanonicalizing(['VIP', 'Expo 2026'], $ana->tags->pluck('name')->all());

        $this->actingAs($this->owner)->post(route('contacts.store'), ['email' => 'ana@example.com', 'name' => 'Someone else', 'phone' => '0917', 'notes' => 'Other'])
            ->assertRedirect(route('contacts.show', $ana->id))
            ->assertSessionHas('success', 'They were already in your contacts: what was new is added.');
        $ana->refresh();
        $this->assertSame('Ana Santos', $ana->name);
        $this->assertSame('0917', $ana->phone);
        $this->assertSame('Met at the expo', $ana->notes);
        $this->assertSame(1, CrmContact::count());
    }

    public function test_adding_one_needs_an_email(): void
    {
        $this->actingAs($this->owner)->from(route('contacts.index'))->post(route('contacts.store'), ['name' => 'No mail'])
            ->assertRedirect(route('contacts.index'))
            ->assertSessionHasErrorsIn('contact', ['email']);
        $this->assertSame(0, CrmContact::count());
    }

    public function test_the_ticked_ones_get_tags_lose_one_or_are_deleted(): void
    {
        $vip = CrmTag::factory()->create(['user_id' => $this->owner->id, 'name' => 'VIP']);
        $theirs = CrmTag::factory()->create(['name' => 'Not mine']);
        $ana = $this->contact('ana@example.com');
        $ben = $this->contact('ben@example.com');
        $cara = $this->contact('cara@example.com');
        $ana->tags()->attach($vip->id, ['auto' => true, 'room_id' => $this->webinar->id, 'created_at' => now()]);
        $other = CrmContact::factory()->create();

        $this->actingAs($this->owner)->post(route('contacts.bulk'), ['action' => 'tag', 'ids' => [$ana->id, $ben->id, $other->id], 'tags' => [$vip->id, $theirs->id], 'newTags' => ['Hot lead']])
            ->assertRedirect()->assertSessionHas('success', 'Tagged 2 contacts.');
        $this->assertEqualsCanonicalizing(['VIP', 'Hot lead'], $ben->tags()->pluck('name')->all());
        $this->assertEqualsCanonicalizing(['VIP', 'Hot lead'], $ana->tags()->pluck('name')->all());
        $this->assertTrue((bool) $ana->tags()->where('crm_tags.id', $vip->id)->first()->pivot->auto, 'a tag it had stays as it was');
        $this->assertSame(0, $other->tags()->count());
        $this->assertSame(0, $cara->tags()->count());

        $this->actingAs($this->owner)->post(route('contacts.bulk'), ['action' => 'untag', 'ids' => [$ana->id], 'untag' => $vip->id])
            ->assertSessionHas('success', '“VIP” taken off 1 contact.');
        $this->assertSame(['Hot lead'], $ana->tags()->pluck('name')->all());
        $this->assertSame(2, $ben->tags()->count());

        $this->did($ana, 'joined', $this->webinar);
        $this->actingAs($this->owner)->post(route('contacts.bulk'), ['action' => 'delete', 'ids' => [$ana->id, $other->id]])
            ->assertSessionHas('success', 'Deleted 1 contact and what they did.');
        $this->assertModelMissing($ana);
        $this->assertModelExists($other);
        $this->assertSame(0, CrmActivity::where('contact_id', $ana->id)->count());
        $this->assertSame(0, DB::table('crm_contact_tag')->where('contact_id', $ana->id)->count());

        $this->actingAs($this->owner)->post(route('contacts.bulk'), ['action' => 'tag', 'ids' => []])->assertSessionHas('error', 'Tick the contacts first.');
        $this->actingAs($this->owner)->post(route('contacts.bulk'), ['action' => 'tag', 'ids' => [$ben->id]])->assertSessionHas('error', 'Pick or make the tags to add.');
    }

    public function test_all_that_match_follows_the_lists_filters(): void
    {
        $vip = CrmTag::factory()->create(['user_id' => $this->owner->id, 'name' => 'VIP']);
        $came = CrmTag::factory()->create(['user_id' => $this->owner->id, 'name' => 'Came']);
        $ana = $this->contact('ana@example.com');
        $ben = $this->contact('ben@example.com');
        $cara = $this->contact('cara@example.com');
        $ana->tags()->attach($vip->id, ['auto' => false, 'created_at' => now()]);
        $ben->tags()->attach($vip->id, ['auto' => false, 'created_at' => now()]);
        $this->did($ana, 'joined', $this->webinar);
        $this->did($cara, 'joined', $this->webinar);

        // the list is filtered to VIPs who came: only Ana
        $this->actingAs($this->owner)->post(route('contacts.bulk'), ['action' => 'tag', 'all' => 1, 'tag' => $vip->id, 'did' => 'came', 'tags' => [$came->id]])
            ->assertRedirect(route('contacts.index', ['tag' => $vip->id, 'did' => 'came']))
            ->assertSessionHas('success', 'Tagged 1 contact.');
        $this->assertSame([$ana->id], DB::table('crm_contact_tag')->where('tag_id', $came->id)->pluck('contact_id')->map(fn ($id) => (int) $id)->all());

        $this->actingAs($this->owner)->post(route('contacts.bulk'), ['action' => 'untag', 'all' => 1, 'tag' => $vip->id, 'untag' => $vip->id])
            ->assertSessionHas('success', '“VIP” taken off 2 contacts.');
        $this->assertSame(0, DB::table('crm_contact_tag')->where('tag_id', $vip->id)->count());

        $this->actingAs($this->owner)->post(route('contacts.bulk'), ['action' => 'delete', 'all' => 1, 'q' => 'cara'])
            ->assertSessionHas('success', 'Deleted 1 contact and what they did.');
        $this->assertModelMissing($cara);
        $this->assertSame(2, CrmContact::count());
    }

    public function test_the_spreadsheet_is_the_filtered_list_with_fields_and_no_formulas(): void
    {
        CrmField::factory()->create(['user_id' => $this->owner->id, 'label' => 'Company', 'key' => 'company', 'position' => 0]);
        $vip = CrmTag::factory()->create(['user_id' => $this->owner->id, 'name' => 'VIP']);
        $ana = $this->contact('ana@example.com', ['name' => 'Ana Muñoz', 'fields' => ['company' => '=HYPERLINK("http://x")'], 'source' => 'webinar']);
        $ana->tags()->attach($vip->id, ['auto' => false, 'created_at' => now()]);
        $this->contact('ben@example.com', ['name' => 'Ben']);
        CrmContact::factory()->create(['email' => 'eve@example.com']);

        $response = $this->actingAs($this->owner)->get(route('contacts.export', ['tag' => $vip->id]))->assertOk();
        $this->assertStringContainsString('text/csv', $response->headers->get('Content-Type'));
        $this->assertStringContainsString('contacts-', $response->headers->get('Content-Disposition'));
        $csv = $response->streamedContent();

        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $rows = array_map('str_getcsv', array_values(array_filter(explode("\n", substr($csv, 3)))));
        $this->assertSame(['E-mail', 'Name', 'Phone', 'Tags', 'Came from', 'First seen', 'Last seen', 'Notes', 'Company'], $rows[0]);
        $this->assertCount(2, $rows);
        $this->assertSame(['ana@example.com', 'Ana Muñoz', '', 'VIP', 'Webinar join form'], array_slice($rows[1], 0, 5));
        $this->assertSame('\'=HYPERLINK("http://x")', $rows[1][8]);

        $everyone = $this->actingAs($this->owner)->get(route('contacts.export'))->streamedContent();
        $this->assertStringContainsString('ben@example.com', $everyone);
        $this->assertStringNotContainsString('eve@example.com', $everyone);
    }
}
