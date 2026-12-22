<?php

namespace Tests\Feature\Meet;

use App\Models\MeetMessage;
use App\Models\Product;
use App\Models\ProductEvent;
use App\Models\User;
use App\Services\Meet\MeetRooms;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Private messages in a room's chat: only the sender and the one person they
 * wrote to get them (not the other guests, not the other hosts, not the
 * webinar's feed); guests write privately to the hosts, and to each other
 * in a meeting while the host allows it; a webinar's audience only to hosts.
 */
class PrivateChatTest extends TestCase
{
    use MakesMeetings;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        MeetRooms::flush();
        $this->freezeSecond();
    }

    /**
     * @param  array<string, mixed>  $from  a join answer
     * @param  array<string, mixed>  $body  {body, to?, uid?}
     */
    private function say(array $from, array $body): TestResponse
    {
        return $this->postJson(route('meet-api.chat'), $body, $this->peerHeaders($from));
    }

    /**
     * The chat bodies $who's first poll brings.
     *
     * @param  array<string, mixed>  $who
     * @return list<string>
     */
    private function chatSeenBy(array $who): array
    {
        return array_column($this->poll($who)->assertOk()->json('data.chat'), 'body');
    }

    public function test_a_private_message_reaches_only_its_sender_and_the_one_it_went_to(): void
    {
        $room = $this->meetRoom(User::factory()->onPlan('starter')->create());
        $host = $this->joinAsHost($room);
        $ana = $this->joinAsGuest($room, 'Ana');
        $ben = $this->joinAsGuest($room, 'Ben');
        $cora = $this->joinAsGuest($room, 'Cora');

        $this->say($ana, ['body' => 'Hello everyone'])->assertOk();
        $this->say($ana, ['body' => 'Ben, a secret', 'to' => $ben['peerId']])->assertOk()
            ->assertJsonPath('data.message.to', $ben['peerId'])
            ->assertJsonPath('data.message.toName', 'Ben')
            ->assertJsonMissingPath('data.product');

        $this->assertSame(['Hello everyone', 'Ben, a secret'], array_values(array_diff($this->chatSeenBy($ana), $this->systemLines())));
        $this->assertContains('Ben, a secret', $this->chatSeenBy($ben));
        $this->assertNotContains('Ben, a secret', $this->chatSeenBy($cora), 'Another guest never gets it.');
        $this->assertNotContains('Ben, a secret', $this->chatSeenBy($host), 'The host does not read other people’s private messages.');
        $this->assertContains('Hello everyone', $this->chatSeenBy($cora));

        // Ben's later polls: the private one once, with who it came from
        $line = collect($this->poll($ben)->json('data.chat'))->firstWhere('body', 'Ben, a secret');
        $this->assertSame([$ana['peerId'], 'Ana', $ben['peerId']], [$line['peerId'], $line['name'], $line['to']]);
    }

    public function test_guests_always_write_privately_to_hosts_and_to_each_other_only_while_allowed(): void
    {
        $room = $this->meetRoom(User::factory()->onPlan('starter')->create(), ['settings' => ['guestsPrivate' => false]]);
        $host = $this->joinAsHost($room);
        $ana = $this->joinAsGuest($room, 'Ana');
        $ben = $this->joinAsGuest($room, 'Ben');

        $this->say($ana, ['body' => 'Hi Ben', 'to' => $ben['peerId']])->assertForbidden()
            ->assertJsonPath('message', 'The host turned off private messages between guests. You can still write to the hosts.');
        $this->say($ana, ['body' => 'A question for the host', 'to' => $host['peerId']])->assertOk();
        $this->say($host, ['body' => 'Sure, Ana', 'to' => $ana['peerId']])->assertOk();
        $this->assertContains('A question for the host', $this->chatSeenBy($host));
        $this->assertContains('Sure, Ana', $this->chatSeenBy($ana));

        $this->hostAction($host, ['action' => 'settings', 'settings' => ['guestsPrivate' => true]])->assertOk();
        $this->say($ana, ['body' => 'Hi Ben', 'to' => $ben['peerId']])->assertOk();
        $this->assertSame(0, MeetMessage::where('body', 'Hi Ben')->whereNull('toPeerId')->count());
    }

    public function test_a_private_message_goes_only_to_someone_who_is_here(): void
    {
        $room = $this->meetRoom(User::factory()->onPlan('starter')->create());
        $host = $this->joinAsHost($room);
        $ana = $this->joinAsGuest($room, 'Ana');
        $other = $this->joinAsGuest($this->meetRoom(User::factory()->create()), 'Elsewhere');

        $this->say($host, ['body' => 'Hello?', 'to' => 'not-a-peer'])->assertNotFound();
        $this->say($host, ['body' => 'Hello?', 'to' => $other['peerId']])->assertNotFound();
        $this->say($ana, ['body' => 'Note to self', 'to' => $ana['peerId']])->assertNotFound();

        $this->postJson(route('meet-api.leave'), [], $this->peerHeaders($ana))->assertOk();
        $this->say($host, ['body' => 'Still there?', 'to' => $ana['peerId']])->assertNotFound()
            ->assertJsonPath('message', 'That person is not here any more, so the message was not sent.');
        $this->assertSame(0, MeetMessage::whereNotNull('toPeerId')->count());
    }

    public function test_a_webinars_audience_writes_privately_to_hosts_only_and_gets_their_answers(): void
    {
        $room = $this->meetRoom(User::factory()->onPlan('starter')->create(), ['mode' => 'webinar']);
        $host = $this->joinAsHost($room);
        $ana = $this->joinAsGuest($room, 'Ana');
        $ben = $this->joinAsGuest($room, 'Ben');
        $this->assertSame('watch', $ana['room']['engine']);

        $this->say($ana, ['body' => 'Psst, Ben', 'to' => $ben['peerId']])->assertForbidden()
            ->assertJsonPath('message', 'In a webinar you can write privately to the hosts only.');
        $this->say($ana, ['body' => 'Can I ask privately?', 'to' => $host['peerId']])->assertOk();
        $this->say($host, ['body' => 'Of course, Ana', 'to' => $ana['peerId']])->assertOk();

        // the audience's short answer (no feed here) carries the chat each one may read
        $this->assertContains('Of course, Ana', $this->chatSeenBy($ana));
        $this->assertNotContains('Of course, Ana', $this->chatSeenBy($ben));
        $this->assertContains('Can I ask privately?', $this->chatSeenBy($host));
    }

    public function test_a_product_code_in_a_private_message_brings_no_link(): void
    {
        $owner = User::factory()->onPlan('starter')->create();
        $room = $this->meetRoom($owner);
        Product::factory()->for($owner)->create(['code' => 'SHOES1', 'name' => 'Running shoes']);
        $host = $this->joinAsHost($room);
        $bea = $this->joinAsGuest($room, 'Bea');

        $this->say($bea, ['body' => 'Is SHOES1 still on sale?', 'to' => $host['peerId']])->assertOk()->assertJsonMissingPath('data.product');
        $this->assertSame(0, ProductEvent::count());
    }

    public function test_a_retried_private_message_is_kept_once(): void
    {
        $room = $this->meetRoom(User::factory()->onPlan('starter')->create());
        $host = $this->joinAsHost($room);
        $ana = $this->joinAsGuest($room, 'Ana');

        $first = $this->say($ana, ['body' => 'Once', 'to' => $host['peerId'], 'uid' => 'c-123'])->assertOk()->json('data.message.id');
        $this->say($ana, ['body' => 'Once', 'to' => $host['peerId'], 'uid' => 'c-123'])->assertOk()->assertJsonPath('data.message.id', $first);
        $this->assertSame(1, MeetMessage::where('body', 'Once')->count());
    }

    /** The "Ana joined" lines of the room's chat. @return list<string> */
    private function systemLines(): array
    {
        return MeetMessage::where('kind', 'system')->pluck('body')->all();
    }
}
