<?php

namespace Tests\Feature\Meet;

use App\Models\MeetParticipant;
use App\Models\MeetRoom;
use App\Models\User;
use App\Services\Meet\MeetRooms;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * What the host lets guests do (settings.guestsUnmute, guestsCamera,
 * guestsHand, guestsReact, guestsRename, guestsPrivate, guestsControl): on for a new room,
 * switched in the room by hosts and in the meeting form by the owner, and
 * checked by the server where a guest's page asks it (renaming, raised
 * hands, a webinar audience's reactions).
 */
class GuestControlsTest extends TestCase
{
    use MakesMeetings;
    use RefreshDatabase;

    private const CONTROLS = ['guestsUnmute', 'guestsCamera', 'guestsHand', 'guestsReact', 'guestsRename', 'guestsPrivate', 'guestsControl'];

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        MeetRooms::flush();
        $this->freezeSecond();
    }

    public function test_guests_may_do_everything_until_a_host_switches_it_off(): void
    {
        $room = $this->meetRoom(User::factory()->create());
        $host = $this->joinAsHost($room);
        $ana = $this->joinAsGuest($room, 'Ana');

        $settings = $this->poll($ana)->assertOk()->json('data.room.settings');
        foreach (self::CONTROLS as $key) {
            $this->assertTrue($settings[$key], $key.' is on for a new room.');
        }

        $this->hostAction($ana, ['action' => 'settings', 'settings' => ['guestsUnmute' => false]])->assertForbidden();
        $this->hostAction($host, ['action' => 'settings', 'settings' => ['guestsUnmute' => false, 'guestsCamera' => '0', 'guestsReact' => 'false']])->assertOk();

        $settings = $this->poll($ana)->json('data.room.settings');
        $this->assertSame([false, false, false, true], [$settings['guestsUnmute'], $settings['guestsCamera'], $settings['guestsReact'], $settings['guestsHand']]);
    }

    public function test_a_host_can_stop_guests_asking_to_control_a_shared_screen(): void
    {
        $room = $this->meetRoom(User::factory()->create());
        $host = $this->joinAsHost($room);
        $ana = $this->joinAsGuest($room, 'Ana');

        $this->hostAction($ana, ['action' => 'settings', 'settings' => ['guestsControl' => false]])->assertForbidden();
        $this->assertTrue($this->poll($ana)->json('data.room.settings.guestsControl'));

        $this->hostAction($host, ['action' => 'settings', 'settings' => ['guestsControl' => false]])->assertOk();
        $this->assertFalse($this->poll($ana)->json('data.room.settings.guestsControl'));
        $this->assertFalse($room->fresh()->settings['guestsControl']);

        $this->hostAction($host, ['action' => 'settings', 'settings' => ['guestsControl' => true]])->assertOk();
        $this->assertTrue($this->poll($ana)->json('data.room.settings.guestsControl'));
    }

    public function test_guests_keep_their_name_while_renaming_is_off(): void
    {
        $room = $this->meetRoom(User::factory()->create(), ['settings' => ['guestsRename' => false]]);
        $host = $this->joinAsHost($room);
        $ana = $this->joinAsGuest($room, 'Ana');

        $this->postJson(route('meet-api.profile'), ['name' => 'Totally the host'], $this->peerHeaders($ana))->assertForbidden()
            ->assertJsonPath('message', 'The host turned off name changes for guests.');
        // the same name with a new title is fine
        $this->postJson(route('meet-api.profile'), ['name' => 'Ana', 'headline' => 'Designer'], $this->peerHeaders($ana))->assertOk();
        $this->assertSame(['Ana', 'Designer'], [MeetParticipant::where('peerId', $ana['peerId'])->value('name'), MeetParticipant::where('peerId', $ana['peerId'])->value('headline')]);

        // hosts rename themselves and others
        $this->postJson(route('meet-api.profile'), ['name' => 'Maria (host)'], $this->peerHeaders($host))->assertOk();
        $this->hostAction($host, ['action' => 'renamePerson', 'peerId' => $ana['peerId'], 'name' => 'Ana Reyes'])->assertOk();
        $this->assertSame('Ana Reyes', MeetParticipant::where('peerId', $ana['peerId'])->value('name'));
    }

    public function test_a_raised_hand_stays_down_while_hands_are_off(): void
    {
        $room = $this->meetRoom(User::factory()->create(), ['settings' => ['guestsHand' => false]]);
        $host = $this->joinAsHost($room);
        $ana = $this->joinAsGuest($room, 'Ana');

        $this->poll($ana, ['meta' => ['mic' => true, 'hand' => true]])->assertOk();
        $this->assertSame(['mic' => true, 'hand' => false], MeetParticipant::where('peerId', $ana['peerId'])->first()->meta);

        // a host's own wave is theirs to make
        $this->poll($host, ['meta' => ['hand' => true]])->assertOk();
        $this->assertTrue(MeetParticipant::where('peerId', $host['peerId'])->first()->meta['hand']);

        // a webinar's audience: the host's list of hands is closed too
        $webinar = $this->meetRoom(User::factory()->onPlan('starter')->create(), ['mode' => 'webinar', 'settings' => ['guestsHand' => false]]);
        $this->joinAsHost($webinar);
        $ben = $this->joinAsGuest($webinar, 'Ben');
        $this->postJson(route('meet-api.stage'), ['action' => 'hand'], $this->peerHeaders($ben))->assertForbidden()
            ->assertJsonPath('message', 'The host turned off raised hands.');
        $this->assertNull(MeetParticipant::where('peerId', $ben['peerId'])->value('handAt'));
    }

    public function test_a_webinars_audience_sends_no_reactions_while_they_are_off(): void
    {
        $room = $this->meetRoom(User::factory()->onPlan('starter')->create(), ['mode' => 'webinar', 'settings' => ['guestsReact' => false]]);
        $host = $this->joinAsHost($room);
        $ana = $this->joinAsGuest($room, 'Ana');
        $cheer = ['signals' => [['to' => null, 'kind' => 'event', 'data' => ['type' => 'react', 'name' => 'Ana', 'list' => ['👏']]]]];

        $this->postJson(route('meet-api.signal'), $cheer, $this->peerHeaders($ana))->assertForbidden()
            ->assertJsonPath('message', 'The host turned off reactions.');
        $this->postJson(route('meet-api.signal'), $cheer, $this->peerHeaders($host))->assertOk();

        $this->hostAction($host, ['action' => 'settings', 'settings' => ['guestsReact' => true]])->assertOk();
        $this->postJson(route('meet-api.signal'), $cheer, $this->peerHeaders($ana))->assertOk();
    }

    public function test_the_meeting_form_keeps_the_guest_controls_and_leaves_alone_what_it_did_not_send(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->post(route('meetings.store'), [
            'title' => 'Town hall',
            'guestsUnmute' => '0',
            'guestsCamera' => '1',
            'guestsHand' => '1',
            'guestsReact' => '0',
            'guestsRename' => '0',
            'guestsPrivate' => '0',
            'guestsControl' => '0',
        ])->assertRedirect(route('room', MeetRoom::query()->latest('id')->value('code')))->assertSessionHasNoErrors();

        $settings = MeetRoom::where('usersId', $user->id)->sole()->settingsArray();
        $this->assertSame([false, true, true, false, false, false, false], array_map(fn ($k) => $settings[$k], self::CONTROLS));

        // a form without them (an older page) changes none of them
        $room = MeetRoom::where('usersId', $user->id)->sole();
        $this->actingAs($user)->put(route('meetings.update', $room->id), ['title' => 'Town hall (moved)'])->assertRedirect(route('meetings.index'));
        $this->assertFalse($room->fresh()->settingsArray()['guestsUnmute']);
        $this->assertTrue($room->fresh()->settingsArray()['guestsCamera']);

        // and the edit form shows them as they are
        $this->actingAs($user)->get(route('meetings.index'))->assertOk()->assertSee('More guest controls')->assertSee('Guests may write privately to each other')->assertSee('Guests may ask to control a shared screen');
    }
}
