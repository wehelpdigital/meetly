<?php

namespace Tests\Feature\Meet;

use App\Models\User;
use App\Services\Meet\MeetRooms;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Controlling a screen someone shares (meet-remote.js): the person sharing
 * runs LemonJuice Remote Control, a Windows app that the room page offers
 * to download. Every room page, a guest's too, knows where the app is and
 * which version it is, and the page loads the script.
 */
class RemoteControlTest extends TestCase
{
    use MakesMeetings;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        MeetRooms::flush();
    }

    public function test_every_room_page_offers_the_app_to_whoever_shares(): void
    {
        $owner = User::factory()->create();
        $room = $this->meetRoom($owner);
        config(['meetly.remote.app_version' => '1.2.3']);
        $download = asset('downloads/windows/LemonJuiceRemote.exe').'?v=1.2.3';

        $this->get(route('room', $room->code))->assertOk()
            ->assertViewHas('config', fn (array $c) => $c['remote'] === ['download' => $download, 'version' => '1.2.3'])
            ->assertSee('meet-remote.js', false);

        $this->actingAs($owner)->get(route('room', $room->code))->assertOk()
            ->assertViewHas('config', fn (array $c) => $c['remote']['download'] === $download);
    }

    public function test_the_app_the_page_offers_is_there_to_download(): void
    {
        $this->assertFileExists(public_path((string) config('meetly.remote.app_file')));
    }
}
