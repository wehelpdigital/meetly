<?php

namespace Tests\Feature\Crm;

use App\Models\CrmContact;
use App\Models\CrmField;
use App\Models\CrmTag;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

/**
 * Importing a spreadsheet: each column is what the owner said (e-mail, name, phone, notes, tags, an existing
 * field, a new field named after the column, or skipped); people are merged by e-mail without anything wiped;
 * rows without an e-mail are skipped and counted; comma or semicolon files, with or without a heading row.
 */
class ContactImportTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->create();
    }

    private function csv(string $text): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('contacts.csv', $text);
    }

    public function test_it_imports_the_columns_as_mapped_and_merges_by_email(): void
    {
        $company = CrmField::factory()->create(['user_id' => $this->owner->id, 'label' => 'Company', 'key' => 'company']);
        $vip = CrmTag::factory()->create(['user_id' => $this->owner->id, 'name' => 'VIP']);
        $ana = CrmContact::factory()->create(['user_id' => $this->owner->id, 'email' => 'ana@example.com', 'name' => 'Ana Santos', 'phone' => null, 'notes' => 'Already here', 'fields' => ['company' => 'Old Co', 'city' => 'Cebu'], 'source' => 'webinar']);

        $file = $this->csv("\xEF\xBB\xBFEmail,Full name,Mobile,Company,Shirt size,Labels,Remarks,Ignore me\n"
            ."ANA@example.com,Someone Else,0917 111,New Co,M,\"Buyer, Expo\",Should not replace,x\n"
            ."ben@example.com,Ben Cruz,,Beta,,Expo,First note,y\n"
            ."not-an-email,Nobody,,,,,,\n"
            .",Blank,,,,,,\n");

        $this->actingAs($this->owner)->post(route('contacts.import'), [
            'file' => $file, 'header' => 1,
            'map' => ['email', 'name', 'phone', 'field:company', 'new', 'tags', 'notes', 'skip'],
            'tags' => [$vip->id], 'newTags' => ['Imported Dec'],
        ])->assertRedirect(route('contacts.index'))
            ->assertSessionHas('success', 'Imported: 1 new, 1 already there and brought up to date, 2 skipped (no e-mail).');

        $this->assertSame(2, CrmContact::where('user_id', $this->owner->id)->count());
        $ana->refresh();
        $this->assertSame('Ana Santos', $ana->name, 'a name already there stays');
        $this->assertSame('0917 111', $ana->phone, 'a blank phone is filled in');
        $this->assertSame('Already here', $ana->notes);
        $this->assertSame('webinar', $ana->source);
        $this->assertSame(['company' => 'New Co', 'city' => 'Cebu', 'shirt_size' => 'M'], $ana->fields);
        $this->assertEqualsCanonicalizing(['VIP', 'Imported Dec', 'Buyer', 'Expo'], $ana->tags()->pluck('name')->all());

        $ben = CrmContact::where('email', 'ben@example.com')->sole();
        $this->assertSame(['Ben Cruz', null, 'import', 'First note'], [$ben->name, $ben->phone, $ben->source, $ben->notes]);
        $this->assertSame(['company' => 'Beta'], $ben->fields);
        $this->assertEqualsCanonicalizing(['VIP', 'Imported Dec', 'Expo'], $ben->tags()->pluck('name')->all());

        $shirt = CrmField::where('user_id', $this->owner->id)->where('key', 'shirt_size')->sole();
        $this->assertSame('Shirt size', $shirt->label);
        $this->assertModelExists($company);
    }

    public function test_a_semicolon_file_without_a_heading_row(): void
    {
        $file = $this->csv("cara@example.com;Cara Diaz\ndan@example.com;Dan\n");

        $this->actingAs($this->owner)->post(route('contacts.import'), ['file' => $file, 'header' => 0, 'map' => ['email', 'name']])
            ->assertSessionHas('success', 'Imported: 2 new, 0 already there and brought up to date.');

        $this->assertSame(['Cara Diaz', 'Dan'], CrmContact::where('user_id', $this->owner->id)->orderBy('email')->pluck('name')->all());
    }

    public function test_it_needs_a_csv_and_an_email_column(): void
    {
        $this->actingAs($this->owner)->post(route('contacts.import'), ['file' => $this->csv("a,b\n"), 'map' => ['name', 'phone']])
            ->assertSessionHasErrorsIn('import', ['map']);
        $this->actingAs($this->owner)->post(route('contacts.import'), ['file' => UploadedFile::fake()->create('list.xlsx', 10, 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'), 'map' => ['email']])
            ->assertSessionHasErrorsIn('import', ['file']);
        $this->assertSame(0, CrmContact::count());
    }

    public function test_a_field_of_another_account_is_not_written(): void
    {
        CrmField::factory()->create(['label' => 'Secret', 'key' => 'secret']);

        $this->actingAs($this->owner)->post(route('contacts.import'), ['file' => $this->csv("Email,Secret\nana@example.com,x\n"), 'header' => 1, 'map' => ['email', 'field:secret']])
            ->assertSessionHas('success');

        $this->assertNull(CrmContact::where('user_id', $this->owner->id)->sole()->fields);
    }

    public function test_another_accounts_tags_are_not_put_on(): void
    {
        $theirs = CrmTag::factory()->create(['name' => 'Theirs']);

        $this->actingAs($this->owner)->post(route('contacts.import'), ['file' => $this->csv("Email\nana@example.com\n"), 'header' => 1, 'map' => ['email'], 'tags' => [$theirs->id]])
            ->assertSessionHas('success');

        $this->assertSame(0, CrmContact::where('user_id', $this->owner->id)->sole()->tags()->count());
    }
}
