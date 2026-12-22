<?php

namespace Tests\Feature\Meet;

use App\Models\MeetRegistration;
use App\Models\MeetRoom;
use App\Models\User;
use App\Services\Meet\MeetJoinForms;
use App\Services\Meet\MeetRooms;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * The join form builder: every kind of question (and headings / text
 * blocks) is saved cleaned, up to 25; guests see each one with the right
 * input, and their answers are checked by type (an e-mail, a web address, a
 * number, a date, one of the choices) and kept as before (several ticks as
 * "A, B"). The CSV has every question but no headings, and saving the form
 * keeps the reminders set on the E-mails tab.
 */
class JoinFormBuilderTest extends TestCase
{
    use MakesMeetings;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        Mail::fake();
        MeetRooms::flush();
        $this->withoutDefer();
    }

    /** @return list<array<string, mixed>> one block of every kind */
    private function everyKind(): array
    {
        return [
            ['id' => 'intro', 'label' => 'About you', 'type' => 'heading', 'help' => 'A few quick questions', 'required' => true],
            ['id' => 'note', 'label' => '', 'type' => 'info', 'help' => "Bring a notebook.\nWe start on time."],
            ['id' => 'company', 'label' => 'Company', 'type' => 'text', 'required' => true, 'placeholder' => 'Acme Inc.', 'help' => 'Where you work'],
            ['id' => 'goals', 'label' => 'Your goals', 'type' => 'textarea'],
            ['id' => 'work', 'label' => 'Work e-mail', 'type' => 'email'],
            ['id' => 'mobile', 'label' => 'Office phone', 'type' => 'phone'],
            ['id' => 'size', 'label' => 'Team size', 'type' => 'number'],
            ['id' => 'site', 'label' => 'Website', 'type' => 'url'],
            ['id' => 'birthday', 'label' => 'Start date', 'type' => 'date', 'placeholder' => 'not for dates'],
            ['id' => 'role', 'label' => 'Your role', 'type' => 'select', 'options' => "Owner\nStaff"],
            ['id' => 'level', 'label' => 'Level', 'type' => 'radio', 'options' => "Beginner\nExpert", 'required' => true],
            ['id' => 'topics', 'label' => 'Topics', 'type' => 'checkboxes', 'options' => "Sales\nMarketing\nHiring"],
            ['id' => 'consent', 'label' => 'I agree to be contacted', 'type' => 'checkbox', 'required' => true],
        ];
    }

    private function roomWithEveryKind(array $attributes = []): MeetRoom
    {
        return $this->meetRoom(User::factory()->onPlan('starter')->create(), $attributes + [
            'joinForm' => MeetJoinForms::normalize(['enabled' => true, 'phone' => 'off', 'fields' => $this->everyKind()]),
        ]);
    }

    public function test_the_builder_saves_every_kind_of_block_cleaned(): void
    {
        $owner = User::factory()->onPlan('starter')->create();
        $room = $this->meetRoom($owner, ['scheduledAt' => now()->addDays(2)]);

        $this->actingAs($owner)->put(route('meetings.join-form', $room->id), [
            'enabled' => 1,
            'phone' => 'optional',
            'fields' => $this->everyKind() + [99 => ['id' => 'empty', 'label' => '', 'type' => 'info', 'help' => '  ']],
        ])->assertSessionHasNoErrors()->assertRedirect(route('meetings.show', $room->id).'#form');

        $fields = collect($room->fresh()->joinForm['fields'])->keyBy('id');
        $this->assertSame(array_column($this->everyKind(), 'id'), $fields->keys()->all());
        $this->assertSame('heading', $fields['intro']['type']);
        $this->assertFalse($fields['intro']['required'], 'a heading is never required');
        $this->assertSame("Bring a notebook.\nWe start on time.", $fields['note']['help']);
        $this->assertSame('Acme Inc.', $fields['company']['placeholder']);
        $this->assertSame('Where you work', $fields['company']['help']);
        $this->assertNull($fields['birthday']['placeholder'], 'dates have no example text');
        $this->assertSame(['Beginner', 'Expert'], $fields['level']['options']);
        $this->assertSame(['Sales', 'Marketing', 'Hiring'], $fields['topics']['options']);
        $this->assertTrue($fields['consent']['required']);

        $this->actingAs($owner)->get(route('meetings.show', $room->id))->assertOk()
            ->assertSee('Multiple choice')->assertSee('Checkboxes')->assertSee('What guests see')->assertSee('Team size');
    }

    public function test_choices_without_options_become_a_plain_question(): void
    {
        $form = MeetJoinForms::normalize(['fields' => [
            ['id' => 'a', 'label' => 'Pick one', 'type' => 'radio', 'options' => ''],
            ['id' => 'b', 'label' => 'Pick some', 'type' => 'checkboxes', 'options' => []],
            ['id' => 'c', 'label' => 'Odd', 'type' => 'nonsense'],
        ]]);

        $this->assertSame(['text', 'checkbox', 'text'], array_column($form['fields'], 'type'));
    }

    public function test_a_form_holds_up_to_25_blocks(): void
    {
        $owner = User::factory()->onPlan('starter')->create();
        $room = $this->meetRoom($owner);
        $fields = fn (int $n) => array_map(fn (int $i) => ['id' => 'q'.$i, 'label' => 'Question '.$i, 'type' => 'text'], range(1, $n));

        $this->actingAs($owner)->put(route('meetings.join-form', $room->id), ['phone' => 'off', 'fields' => $fields(26)])
            ->assertSessionHasErrors('fields', null, 'form');
        $this->actingAs($owner)->put(route('meetings.join-form', $room->id), ['phone' => 'off', 'fields' => $fields(25)])
            ->assertSessionHasNoErrors();

        $this->assertCount(25, $room->fresh()->joinForm['fields']);
    }

    public function test_saving_the_form_keeps_the_reminders(): void
    {
        $owner = User::factory()->onPlan('starter')->create();
        $room = $this->meetRoom($owner, ['scheduledAt' => now()->addDays(2), 'reminders' => ['offsets' => [1440, 90], 'host' => true]]);

        $this->actingAs($owner)->put(route('meetings.join-form', $room->id), ['enabled' => 1, 'phone' => 'off'])->assertSessionHasNoErrors();

        $this->assertSame(['offsets' => [1440, 90], 'host' => true], $room->fresh()->reminders);
    }

    public function test_guests_see_every_kind_of_question(): void
    {
        $room = $this->roomWithEveryKind();

        $this->get(route('room.register', $room->code))->assertOk()
            ->assertSee('About you')->assertSee('A few quick questions')
            ->assertSee("Bring a notebook.\nWe start on time.")
            ->assertSee('placeholder="Acme Inc."', false)
            ->assertSee('aria-describedby="rf-company-help"', false)
            ->assertSee('name="answers[work]" type="email"', false)
            ->assertSee('name="answers[mobile]" type="tel"', false)
            ->assertSee('inputmode="decimal"', false)
            ->assertSee('name="answers[site]" type="url"', false)
            ->assertSee('name="answers[birthday]" type="date"', false)
            ->assertSee('<select id="rf-role" name="answers[role]"', false)
            ->assertSee('type="radio" name="answers[level]" value="Expert"', false)
            ->assertSee('role="radiogroup"', false)
            ->assertSee('name="answers[topics][]" value="Hiring"', false)
            ->assertSee('<legend class="field-label">Topics', false)
            ->assertSee('I agree to be contacted');
    }

    public function test_answers_of_every_kind_are_kept(): void
    {
        $room = $this->roomWithEveryKind();

        $this->post(route('room.register.store', $room->code), [
            'name' => 'Ana', 'email' => 'ana@example.com',
            'answers' => [
                'company' => 'Acme', 'goals' => "Grow\nHire", 'work' => 'Ana@Acme.COM', 'mobile' => '+63 917 123 4567',
                'size' => '12', 'site' => 'https://acme.example', 'birthday' => '2027-01-15', 'role' => 'Owner',
                'level' => 'Expert', 'topics' => ['Hiring', 'Sales'], 'consent' => '1', 'intro' => 'ignored', 'note' => 'ignored',
            ],
        ])->assertSessionHasNoErrors();

        $registration = MeetRegistration::sole();
        $this->assertSame([
            'Company' => 'Acme', 'Your goals' => "Grow\nHire", 'Work e-mail' => 'ana@acme.com', 'Office phone' => '+63 917 123 4567',
            'Team size' => '12', 'Website' => 'https://acme.example', 'Start date' => '2027-01-15', 'Your role' => 'Owner',
            'Level' => 'Expert', 'Topics' => 'Sales, Hiring', 'I agree to be contacted' => 'Yes',
        ], $registration->answerList());
        $this->assertArrayNotHasKey('intro', $registration->answers);

        // coming back to the form shows the ticks they made
        $this->withCookie('meetly_reg_'.$room->id, $registration->token);
        $room->forceFill(['scheduledAt' => now()->addDays(3)])->save();
        $page = (string) $this->get(route('room.register', $room->code))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/name="answers\[topics\]\[\]" value="Sales" class="[^"]*"\s+checked/', $page);
        $this->assertMatchesRegularExpression('/name="answers\[level\]" value="Expert" class="[^"]*"\s+checked/', $page);
        $this->assertDoesNotMatchRegularExpression('/name="answers\[topics\]\[\]" value="Marketing" class="[^"]*"\s+checked/', $page);
    }

    public function test_answers_are_checked_by_type(): void
    {
        $room = $this->roomWithEveryKind();

        $this->post(route('room.register.store', $room->code), [
            'name' => 'Ana', 'email' => 'ana@example.com',
            'answers' => [
                'company' => 'Acme', 'work' => 'not-an-email', 'mobile' => 'call me', 'size' => 'twelve', 'site' => 'javascript:alert(1)',
                'birthday' => 'next tuesday', 'role' => 'Hacker', 'level' => 'Wizard', 'topics' => ['Sales', 'Crypto'], 'consent' => '1',
            ],
        ])->assertSessionHasErrors(['answers.work', 'answers.mobile', 'answers.size', 'answers.site', 'answers.birthday', 'answers.role', 'answers.level', 'answers.topics.1']);

        $this->post(route('room.register.store', $room->code), ['name' => 'Ana', 'email' => 'ana@example.com', 'answers' => ['company' => 'Acme']])
            ->assertSessionHasErrors(['answers.level' => 'Please answer “Level”.', 'answers.consent' => 'Tick “I agree to be contacted” to go on.']);

        $this->assertSame(0, MeetRegistration::count());
    }

    public function test_the_csv_has_every_question_but_no_headings(): void
    {
        $room = $this->roomWithEveryKind();
        MeetRegistration::create([
            'roomId' => $room->id, 'token' => MeetRegistration::newToken(), 'name' => 'Ana', 'email' => 'ana@example.com',
            'answers' => ['topics' => ['label' => 'Topics', 'value' => 'Sales, Hiring'], 'birthday' => ['label' => 'Start date', 'value' => '2027-01-15']],
        ]);

        $csv = $this->actingAs($room->owner)->get(route('meetings.export.registrations', $room->id))->assertOk()->streamedContent();

        $header = str_getcsv(strtok(ltrim($csv, "\xEF\xBB\xBF"), "\n"));
        $this->assertSame(['Company', 'Your goals', 'Work e-mail', 'Office phone', 'Team size', 'Website', 'Start date', 'Your role', 'Level', 'Topics', 'I agree to be contacted'], array_slice($header, 7));
        $this->assertStringContainsString('"Sales, Hiring"', $csv);
        $this->assertStringContainsString('2027-01-15', $csv);
    }
}
