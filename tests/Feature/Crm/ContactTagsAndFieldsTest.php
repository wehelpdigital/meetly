<?php

namespace Tests\Feature\Crm;

use App\Models\BookingPage;
use App\Models\CrmContact;
use App\Models\CrmField;
use App\Models\CrmTag;
use App\Models\User;
use App\Services\Meet\MeetRooms;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Meet\MakesMeetings;
use Tests\TestCase;

/**
 * The Tags and Fields pages: make, rename and recolour tags, merge one into another and delete them (their people
 * stay; meetings that put them on stop or use the merged one); add fields, change them and delete them (their
 * values go, and meetings that kept answers in them stop).
 */
class ContactTagsAndFieldsTest extends TestCase
{
    use MakesMeetings;
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        MeetRooms::flush();
        $this->owner = User::factory()->create();
    }

    private function tag(string $name): CrmTag
    {
        return CrmTag::factory()->create(['user_id' => $this->owner->id, 'name' => $name, 'color' => 'lemon']);
    }

    private function tagged(CrmTag $tag, CrmContact ...$contacts): void
    {
        foreach ($contacts as $contact) {
            $contact->tags()->attach($tag->id, ['auto' => false, 'created_at' => now()]);
        }
    }

    public function test_the_tags_page_lists_the_owners_tags_with_how_many_people_have_them(): void
    {
        $vip = $this->tag('VIP');
        $this->tagged($vip, ...CrmContact::factory()->count(3)->create(['user_id' => $this->owner->id]));
        CrmTag::factory()->create(['name' => 'Someone else’s']);

        $this->actingAs($this->owner)->get(route('contacts.tags.index'))
            ->assertOk()
            ->assertSee('VIP')
            ->assertSee('3 contacts')
            ->assertDontSee('Someone else’s');
    }

    public function test_a_tag_can_be_made_renamed_and_recoloured(): void
    {
        $this->actingAs($this->owner)->post(route('contacts.tags.store'), ['name' => '  Hot   lead ', 'color' => 'rose'])
            ->assertSessionHas('success', 'Tag “Hot lead” made.');
        $tag = CrmTag::where('user_id', $this->owner->id)->sole();
        $this->assertSame('Hot lead', $tag->name);
        $this->assertSame('rose', $tag->color);

        $this->actingAs($this->owner)->post(route('contacts.tags.store'), ['name' => 'Hot lead', 'color' => 'rose'])
            ->assertSessionHasErrorsIn('tag', ['name' => 'You already have a tag with that name.']);
        $this->actingAs($this->owner)->post(route('contacts.tags.store'), ['name' => 'Odd', 'color' => 'neon'])
            ->assertSessionHasErrorsIn('tag', ['color']);

        $this->actingAs($this->owner)->put(route('contacts.tags.update', $tag->id), ['name' => 'Warm lead', 'color' => 'teal'])
            ->assertSessionHas('success', 'Tag saved.');
        $this->assertSame(['Warm lead', 'teal'], [$tag->fresh()->name, $tag->fresh()->color]);

        $theirs = CrmTag::factory()->create();
        $this->actingAs($this->owner)->put(route('contacts.tags.update', $theirs->id), ['name' => 'Mine', 'color' => 'teal'])->assertNotFound();
        $this->actingAs($this->owner)->delete(route('contacts.tags.destroy', $theirs->id))->assertNotFound();
    }

    public function test_merging_moves_its_people_and_meetings_to_the_other_tag(): void
    {
        $leads = $this->tag('Leads');
        $prospects = $this->tag('Prospects');
        [$ana, $ben, $cara] = CrmContact::factory()->count(3)->create(['user_id' => $this->owner->id])->all();
        $this->tagged($leads, $ana, $ben);
        $this->tagged($prospects, $ben, $cara);
        $room = $this->meetRoom($this->owner, ['crm' => ['on' => true, 'tagRoom' => true, 'tags' => [$leads->id], 'saveAnswers' => true, 'map' => []]]);
        $both = $this->meetRoom($this->owner, ['crm' => ['on' => true, 'tagRoom' => false, 'tags' => [$leads->id, $prospects->id], 'saveAnswers' => true, 'map' => []]]);
        $page = BookingPage::factory()->create(['usersId' => $this->owner->id, 'crm' => ['on' => true, 'tagRoom' => true, 'tags' => [$leads->id], 'saveAnswers' => true, 'map' => []]]);

        $this->actingAs($this->owner)->post(route('contacts.tags.merge', $leads->id), ['into' => $prospects->id])
            ->assertRedirect(route('contacts.tags.index'))
            ->assertSessionHas('success', '“Leads” is merged into “Prospects”.');

        $this->assertModelMissing($leads);
        $this->assertEqualsCanonicalizing([$ana->id, $ben->id, $cara->id], DB::table('crm_contact_tag')->where('tag_id', $prospects->id)->pluck('contact_id')->map(fn ($id) => (int) $id)->all());
        $this->assertSame(3, DB::table('crm_contact_tag')->count());
        $this->assertSame([$prospects->id], $room->fresh()->crm['tags']);
        $this->assertSame([$prospects->id], $both->fresh()->crm['tags']);
        $this->assertSame([$prospects->id], $page->fresh()->crm['tags']);
        $this->assertTrue($room->fresh()->crm['tagRoom']);

        $this->actingAs($this->owner)->post(route('contacts.tags.merge', $prospects->id), ['into' => $prospects->id])->assertSessionHasErrors('into');
        $this->actingAs($this->owner)->post(route('contacts.tags.merge', $prospects->id), ['into' => CrmTag::factory()->create()->id])->assertNotFound();
    }

    public function test_deleting_a_tag_keeps_its_people_and_takes_it_off_meetings(): void
    {
        $vip = $this->tag('VIP');
        $ana = CrmContact::factory()->create(['user_id' => $this->owner->id]);
        $this->tagged($vip, $ana);
        $room = $this->meetRoom($this->owner, ['crm' => ['on' => true, 'tagRoom' => true, 'tags' => [$vip->id], 'saveAnswers' => true, 'map' => []]]);

        $this->actingAs($this->owner)->delete(route('contacts.tags.destroy', $vip->id))
            ->assertSessionHas('success', 'Tag “VIP” deleted. Its people stay in your contacts.');

        $this->assertModelMissing($vip);
        $this->assertModelExists($ana);
        $this->assertSame(0, DB::table('crm_contact_tag')->count());
        $this->assertSame([], $room->fresh()->crm['tags']);
    }

    public function test_the_fields_page_lists_fields_and_how_many_contacts_filled_them(): void
    {
        CrmField::factory()->create(['user_id' => $this->owner->id, 'label' => 'Company', 'key' => 'company']);
        CrmContact::factory()->create(['user_id' => $this->owner->id, 'fields' => ['company' => 'Acme']]);
        CrmContact::factory()->create(['user_id' => $this->owner->id, 'fields' => ['other' => 'x']]);
        CrmField::factory()->create(['label' => 'Their field']);

        $this->actingAs($this->owner)->get(route('contacts.fields.index'))
            ->assertOk()
            ->assertSee('Company')
            ->assertSee('filled in for 1')
            ->assertDontSee('Their field');
    }

    public function test_a_field_can_be_added_and_changed_and_keeps_its_key(): void
    {
        $this->actingAs($this->owner)->post(route('contacts.fields.store'), ['label' => 'Shirt size', 'type' => 'choice', 'options' => "S\nM, L\nM"])
            ->assertSessionHas('success', 'Field “Shirt size” added.');
        $field = CrmField::where('user_id', $this->owner->id)->sole();
        $this->assertSame('shirt_size', $field->key);
        $this->assertSame(['S', 'M', 'L'], $field->options);

        $this->actingAs($this->owner)->post(route('contacts.fields.store'), ['label' => 'Shirt Size', 'type' => 'text'])
            ->assertSessionHasErrorsIn('field', ['label' => 'You already have a field with that name.']);
        $this->actingAs($this->owner)->post(route('contacts.fields.store'), ['label' => 'Odd', 'type' => 'colour'])
            ->assertSessionHasErrorsIn('field', ['type']);

        $this->actingAs($this->owner)->put(route('contacts.fields.update', $field->id), ['label' => 'T-shirt', 'type' => 'text'])
            ->assertSessionHas('success', 'Field saved. Its key stays “shirt_size”, so nothing kept in it moves.');
        $field->refresh();
        $this->assertSame(['T-shirt', 'text', 'shirt_size', null], [$field->label, $field->type, $field->key, $field->options]);

        $this->actingAs($this->owner)->put(route('contacts.fields.update', CrmField::factory()->create()->id), ['label' => 'Mine', 'type' => 'text'])->assertNotFound();
    }

    public function test_deleting_a_field_takes_its_values_off_contacts_and_meetings(): void
    {
        $company = CrmField::factory()->create(['user_id' => $this->owner->id, 'label' => 'Company', 'key' => 'company']);
        $ana = CrmContact::factory()->create(['user_id' => $this->owner->id, 'fields' => ['company' => 'Acme', 'city' => 'Cebu']]);
        $ben = CrmContact::factory()->create(['user_id' => $this->owner->id, 'fields' => ['company' => 'Beta']]);
        $eve = CrmContact::factory()->create(['fields' => ['company' => 'Not mine']]);
        $room = $this->meetRoom($this->owner, ['crm' => ['on' => true, 'tagRoom' => true, 'tags' => [], 'saveAnswers' => true, 'map' => ['q1' => 'company', 'q2' => 'city']]]);

        $this->actingAs($this->owner)->delete(route('contacts.fields.destroy', $company->id))
            ->assertSessionHas('success', 'Field “Company” deleted, with what it held.');

        $this->assertModelMissing($company);
        $this->assertSame(['city' => 'Cebu'], $ana->fresh()->fields);
        $this->assertNull($ben->fresh()->fields);
        $this->assertSame(['company' => 'Not mine'], $eve->fresh()->fields);
        $this->assertSame(['q2' => 'city'], $room->fresh()->crm['map']);
    }
}
