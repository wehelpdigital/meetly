<?php

namespace Tests\Feature\Crm;

use App\Models\CrmActivity;
use App\Models\CrmContact;
use App\Models\CrmField;
use App\Models\CrmTag;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The contacts' tables: one contact per account and e-mail, tags with how they were put on, fields per account
 * and activities that belong to a contact.
 */
class CrmSchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_account_has_one_contact_per_email_but_another_account_may_have_the_same_person(): void
    {
        $owner = User::factory()->create();
        CrmContact::factory()->for($owner, 'owner')->create(['email' => 'ana@example.com']);

        CrmContact::factory()->create(['email' => 'ana@example.com']);
        $this->assertSame(2, CrmContact::where('email', 'ana@example.com')->count());

        $this->expectException(QueryException::class);
        CrmContact::factory()->for($owner, 'owner')->create(['email' => 'ana@example.com']);
    }

    public function test_a_tag_remembers_whether_a_meeting_put_it_on(): void
    {
        $contact = CrmContact::factory()->create();
        $tag = CrmTag::factory()->create(['user_id' => $contact->user_id, 'name' => 'Launch webinar']);

        $contact->tags()->attach($tag->id, ['auto' => true, 'room_id' => 12, 'created_at' => now()]);

        $kept = $contact->tags()->first();
        $this->assertSame('Launch webinar', $kept->name);
        $this->assertTrue((bool) $kept->pivot->auto);
        $this->assertSame(12, (int) $kept->pivot->room_id);
        $this->assertSame(['id' => $tag->id, 'name' => 'Launch webinar', 'color' => $tag->color], $tag->toClient());
    }

    public function test_activities_and_fields_belong_to_the_contacts_account(): void
    {
        $activity = CrmActivity::factory()->create(['kind' => 'joined', 'seconds' => 600, 'data' => ['minute' => 2]]);
        $field = CrmField::factory()->create(['user_id' => $activity->user_id, 'label' => 'What do you sell?']);

        $this->assertSame($activity->contact->user_id, $activity->user_id);
        $this->assertSame(['minute' => 2], $activity->fresh()->data);
        $this->assertSame('what_do_you_sell', $field->key);
        $this->assertSame(1, $activity->contact->activities()->count());
    }

    public function test_a_contact_without_a_name_shows_the_start_of_its_email(): void
    {
        $contact = CrmContact::factory()->make(['name' => null, 'email' => 'maria.santos@example.com']);

        $this->assertSame('maria.santos', $contact->displayName());
        $this->assertSame('M', $contact->initials());
        $this->assertSame('AS', CrmContact::factory()->make(['name' => 'Ana Santos'])->initials());
    }
}
