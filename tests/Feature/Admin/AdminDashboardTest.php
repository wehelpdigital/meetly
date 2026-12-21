<?php

namespace Tests\Feature\Admin;

use App\Models\MeetSession;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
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

    public function test_the_webinar_time_sold_used_and_left_this_month(): void
    {
        $this->linkAxis();
        $this->fakeAxisAdmin();
        $client = User::factory()->create();
        $this->giveWebinarTime($client, 240)->forceFill(['used_minutes' => 60])->save();
        $this->giveWebinarTime($client, 120)->forceFill(['source' => 'admin'])->save();
        MeetSession::create(['roomId' => 1, 'usersId' => $client->id, 'engine' => 'watch', 'startedAt' => now(), 'chargedMinutes' => 60]);

        $stats = $this->actingAs(User::factory()->admin()->create())->get(route('admin.dashboard'))->assertOk()->viewData('stats');

        $this->assertSame([240, 60, 300], [$stats['minutesSold'], $stats['minutesUsed'], $stats['minutesLeft']]);
    }
}
