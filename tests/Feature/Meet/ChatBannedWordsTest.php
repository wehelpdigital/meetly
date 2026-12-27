<?php

namespace Tests\Feature\Meet;

use App\Models\MeetMessage;
use App\Models\User;
use App\Services\Meet\MeetRooms;
use App\Support\BannedWords;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The owner's banned words (Settings > Chat): Meetly's starter list until
 * they change it, covered with asterisks in every room's chat (whole words,
 * whatever their capitals), with the room's own list (Comments > Banned
 * words) added; and the page that keeps the list.
 */
class ChatBannedWordsTest extends TestCase
{
    use MakesMeetings;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        MeetRooms::flush();
    }

    /** What the chat kept of $body, sent by a guest of $owner's room. */
    private function chatKeeps(User $owner, string $body, array $roomWords = []): string
    {
        $room = $this->meetRoom($owner);
        if ($roomWords) {
            $room->forceFill(['scene' => json_encode(['layout' => 'auto', 'social' => ['banned' => $roomWords]])])->save();
        }
        $guest = $this->joinAsGuest($room, 'Ana');

        return $this->postJson(route('meet-api.chat'), ['body' => $body], $this->peerHeaders($guest))->assertOk()->json('data.message.body');
    }

    public function test_the_starter_list_covers_swearing_and_scams_until_the_owner_changes_it(): void
    {
        $owner = User::factory()->create();
        $this->assertNull($owner->chat_banned_words);

        $this->assertSame('What the **** is this, ********* talaga', $this->chatKeeps($owner, 'What the FUCK is this, putangina talaga'));
        $this->assertSame('Join now and ***************** today', $this->chatKeeps($owner, 'Join now and Double your money today'));
        // whole words only
        $this->assertSame('My reputation is fine, Scunthorpe too', $this->chatKeeps($owner, 'My reputation is fine, Scunthorpe too'));
        $this->assertSame(1, MeetMessage::where('body', 'like', '%****%')->where('body', 'like', '%talaga%')->count());
    }

    public function test_the_owners_own_list_replaces_the_starter_list_and_the_rooms_adds_to_it(): void
    {
        $owner = User::factory()->create(['chat_banned_words' => ['pineapple pizza']]);

        $this->assertSame('I love *************** and gago', $this->chatKeeps($owner, 'I love Pineapple Pizza and gago'));
        $this->assertSame('No *************** but no ****** either', $this->chatKeeps($owner, 'No pineapple pizza but no durian either', ['Durian']));

        $owner->forceFill(['chat_banned_words' => []])->save();
        $this->assertSame('Anything goes: putangina', $this->chatKeeps($owner->fresh(), 'Anything goes: putangina'));
    }

    public function test_the_list_is_kept_in_settings_and_goes_back_to_the_starter_list(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get(route('settings.index'))->assertOk()
            ->assertSee('id="chat"', false)
            ->assertSee('LemonJuice’s starter list')
            ->assertSee('putangina');

        $this->actingAs($user)->put(route('settings.chat'), ['banned_words' => "Spam Link, buy now\nbuy now\n".str_repeat('x', 41)])
            ->assertRedirect(route('settings.index').'#chat')
            ->assertSessionHas('success', 'Banned words saved (2). 1 left out: longer than '.BannedWords::LENGTH.' letters, or over '.BannedWords::MAX.' in all.');
        $this->assertSame(['spam link', 'buy now'], $user->fresh()->chat_banned_words);
        $this->actingAs($user)->get(route('settings.index'))->assertOk()->assertDontSee('LemonJuice’s starter list')->assertSee('Reset to the starter list');

        $this->actingAs($user)->put(route('settings.chat'), ['banned_words' => ''])->assertSessionHas('success', 'No banned words now: the chat shows everything.');
        $this->assertSame([], $user->fresh()->chat_banned_words);

        $this->actingAs($user)->put(route('settings.chat'), ['reset' => '1'])->assertSessionHas('success');
        $this->assertNull($user->fresh()->chat_banned_words);
        $this->assertSame(BannedWords::STARTER, BannedWords::forUser($user->fresh()));
    }

    public function test_the_room_page_carries_the_owners_list_for_the_chat(): void
    {
        $owner = User::factory()->create(['chat_banned_words' => ['pineapple pizza']]);
        $room = $this->meetRoom($owner);

        $this->get(route('room', $room->code))->assertOk()->assertSee('"bannedWords":["pineapple pizza"]', false);
    }
}
