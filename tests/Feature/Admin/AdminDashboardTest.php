<?php

namespace Tests\Feature\Admin;

use App\Http\Controllers\Admin\DashboardController;
use App\Models\MeetParticipant;
use App\Models\MeetRoom;
use App\Models\MeetSession;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Concerns\FakesAxisAdmin;
use Tests\Concerns\InteractsWithAxis;
use Tests\Feature\Meet\MakesMeetings;
use Tests\TestCase;

class AdminDashboardTest extends TestCase
{
    use FakesAxisAdmin;
    use InteractsWithAxis;
    use MakesMeetings;
    use RefreshDatabase;

    public function test_a_webinars_viewers_count_as_credits_but_not_as_livekit_minutes(): void
    {
        $this->linkAxis();
        $this->fakeAxisAdmin();
        $room = $this->meetRoom(User::factory()->create());
        $this->attend($room, 'livekit', minutes: 120);
        $this->attend($room, 'watch', minutes: 60);

        $stats = $this->actingAs(User::factory()->admin()->create())
            ->get(route('admin.dashboard'))
            ->assertOk()
            ->viewData('stats');

        $this->assertEquals(3, $stats['creditsUsed']);
        $this->assertSame(120, $stats['livekitMinutes']);
        $this->assertEqualsWithDelta(
            (DashboardController::LIVEKIT_MONTHLY_USD + 120 * DashboardController::LIVEKIT_USD_PER_MINUTE) * DashboardController::USD_TO_PHP,
            $stats['livekitCost'],
            0.01,
        );
    }

    public function test_livekit_figures_show_only_while_it_is_on_or_was_used_this_month(): void
    {
        $this->linkAxis();
        $this->fakeAxisAdmin();
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->get(route('admin.dashboard'))->assertOk()->assertDontSee('Estimated LiveKit cost');

        $this->attend($this->meetRoom(User::factory()->create()), 'livekit', minutes: 5);
        $this->actingAs($admin)->get(route('admin.dashboard'))->assertOk()->assertSee('Estimated LiveKit cost');
    }

    /** Someone who used up credit minutes in a run of this engine (livekit: a big meeting, watch: a webinar). */
    private function attend(MeetRoom $room, string $engine, int $minutes): void
    {
        $session = MeetSession::create(['roomId' => $room->id, 'usersId' => $room->usersId, 'engine' => $engine, 'startedAt' => now(), 'endedAt' => now()]);

        MeetParticipant::create([
            'roomId' => $room->id, 'sessionId' => $session->id, 'engine' => $engine, 'peerId' => (string) Str::uuid(), 'secretHash' => hash('sha256', Str::random(40)),
            'name' => 'Guest', 'status' => 'left', 'joinedAt' => now(), 'lastSeenAt' => now(), 'livekitSeconds' => $minutes * 60,
        ]);
    }
}
