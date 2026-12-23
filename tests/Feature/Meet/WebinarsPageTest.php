<?php

namespace Tests\Feature\Meet;

use App\Models\MeetRoom;
use App\Models\User;
use App\Services\Meet\MeetRooms;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The Webinars page: the balance of webinar time, making and changing a
 * webinar on any plan, and what it says when there is not enough time yet
 * (saving is fine, it can be bought any time before the start).
 */
class WebinarsPageTest extends TestCase
{
    use MakesMeetings;
    use RefreshDatabase;

    private const FORM = ['title' => 'Product launch', 'maxPeople' => 200, 'duration' => 90, 'autoStage' => '1', 'date' => '2027-03-01', 'time' => '19:00'];

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        MeetRooms::flush();
    }

    public function test_guests_are_sent_to_log_in(): void
    {
        $this->get(route('webinars.index'))->assertRedirect(route('login'));
        $this->post(route('webinars.store'), self::FORM)->assertRedirect(route('login'));
        $this->assertSame(0, MeetRoom::count());
    }

    public function test_a_free_account_makes_a_webinar_before_buying_time(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)->get(route('webinars.index'))->assertOk()
            ->assertSee('None yet')
            ->assertSee('₱150 for 2 hours, for up to 200 people.')
            ->assertSee('Without it, a webinar holds 2 people.')
            ->assertSee('Buy webinar time');

        $this->actingAs($user)->post(route('webinars.store'), self::FORM)->assertSessionHasNoErrors()->assertRedirect(route('meetings.show', MeetRoom::query()->latest('id')->value('id')).'#form');

        $room = MeetRoom::where('usersId', $user->id)->sole();
        $this->assertSame(['webinar', 90], [$room->mode, (int) $room->durationMinutes]);
        $this->assertSame([200, true], [$room->settingsArray()['maxPeople'], $room->settingsArray()['autoStage']]);
        $this->assertSame(2, MeetRooms::maxPeople($room));
        $this->actingAs($user)->get(route('webinars.index'))->assertOk()
            ->assertSee('Up to 200 people')
            ->assertSee('It may need 1 hr 30 min more webinar time than you have. Without it, only 2 people can come in.')
            ->assertSee(route('billing.index').'?packs=1#webinar-time', false);
    }

    public function test_with_enough_time_the_webinar_is_ready_for_its_audience(): void
    {
        $user = User::factory()->create();
        $room = $this->webinarRoom($user, ['durationMinutes' => 90], minutes: 90);

        $this->actingAs($user)->get(route('webinars.index'))->assertOk()
            ->assertSee('1 hr 30 min')
            ->assertDontSee('data-needs-time', false);
        $this->assertSame(200, MeetRooms::maxPeople($room));
    }

    public function test_a_webinar_the_plan_holds_needs_no_time(): void
    {
        $user = User::factory()->onPlan('starter')->create();
        $room = $this->webinarRoom($user, ['durationMinutes' => 90], maxPeople: 10, minutes: 0);

        $this->actingAs($user)->get(route('webinars.index'))->assertOk()->assertDontSee('data-needs-time', false);
        $this->assertSame(10, MeetRooms::maxPeople($room));
    }

    /** @return array<string, array{string, int, string}> */
    public static function refused(): array
    {
        return [
            'not in half hours' => ['duration', 45, 'Pick the length in steps of 30 minutes.'],
            'too long' => ['duration', 510, 'A webinar can run up to 8 hours.'],
            'too many people' => ['maxPeople', 201, 'A webinar holds 10 to 200 people.'],
            'too few people' => ['maxPeople', 5, 'A webinar holds 10 to 200 people.'],
        ];
    }

    #[DataProvider('refused')]
    public function test_the_length_and_the_number_of_people_have_limits(string $field, int $value, string $message): void
    {
        $this->actingAs(User::factory()->create())->from(route('webinars.index'))->post(route('webinars.store'), [$field => $value] + self::FORM)
            ->assertRedirect(route('webinars.index'))
            ->assertSessionHasErrors([$field => $message])
            ->assertSessionHas('form', 'new');
        $this->assertSame(0, MeetRoom::count());
    }

    public function test_a_webinar_is_changed_and_deleted_only_by_its_owner(): void
    {
        $user = User::factory()->create();
        $room = $this->webinarRoom($user, ['title' => 'Old name']);
        $meeting = $this->meetRoom($user);
        $intruder = User::factory()->create();

        $this->actingAs($intruder)->put(route('webinars.update', $room->id), self::FORM)->assertNotFound();
        $this->actingAs($intruder)->delete(route('webinars.destroy', $room->id))->assertNotFound();
        $this->actingAs($user)->put(route('webinars.update', $meeting->id), self::FORM)->assertNotFound();
        $this->assertSame('meeting', $meeting->fresh()->mode);

        $this->actingAs($user)->put(route('webinars.update', $room->id), ['title' => 'New name', 'maxPeople' => 50] + self::FORM)->assertRedirect(route('webinars.index'));
        $this->assertSame(['New name', 50], [$room->fresh()->title, $room->fresh()->settingsArray()['maxPeople']]);
        $this->actingAs($user)->delete(route('webinars.destroy', $room->id))->assertRedirect(route('webinars.index'));
        $this->assertSame('deleted', $room->fresh()->delete_status);
    }

    public function test_a_suspended_account_cant_make_one(): void
    {
        $this->actingAs(User::factory()->suspended()->create())->post(route('webinars.store'), self::FORM)->assertSessionHas('error');
        $this->assertSame(0, MeetRoom::count());
    }

    public function test_both_pages_are_in_the_menu(): void
    {
        $user = User::factory()->create();
        foreach (['meetings.index', 'webinars.index'] as $page) {
            $html = $this->actingAs($user)->get(route($page))->assertOk()->assertSee(route('meetings.index'), false)->assertSee(route('webinars.index'), false)->getContent();
            $this->assertMatchesRegularExpression('#href="'.preg_quote(route($page), '#').'"[^>]*aria-current="page"#', $html);
        }
    }
}
