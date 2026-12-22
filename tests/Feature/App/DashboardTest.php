<?php

namespace Tests\Feature\App;

use App\Models\LiveStream;
use App\Models\StreamDestination;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Meet\MakesMeetings;
use Tests\Feature\Recordings\MakesRecordings;
use Tests\TestCase;

class DashboardTest extends TestCase
{
    use MakesMeetings;
    use MakesRecordings;
    use RefreshDatabase;

    /** @return array<string, array{string}> */
    public static function plans(): array
    {
        return ['free' => ['free'], 'starter' => ['starter'], 'pro' => ['pro'], 'business' => ['business']];
    }

    #[DataProvider('plans')]
    public function test_the_dashboard_renders_for_every_plan(string $plan): void
    {
        Http::fake();
        $user = User::factory()->onPlan($plan)->create(['name' => 'Bea Reyes']);

        $this->actingAs($user)->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Bea');
    }

    public function test_a_suspended_account_sees_the_notice(): void
    {
        Http::fake();
        $user = User::factory()->suspended()->create();

        $this->actingAs($user)->get(route('dashboard'))->assertOk()->assertSee('on hold', false);
    }

    public function test_a_meeting_live_on_youtube_shows_its_comments_here(): void
    {
        Http::fake();
        $user = User::factory()->onPlan('starter')->create();
        $selling = $this->meetRoom($user, ['title' => 'Shoe sale', 'status' => 'live']);
        $team = $this->meetRoom($user, ['title' => 'Team sync', 'status' => 'live']);
        $channel = StreamDestination::factory()->for($user)->youtubeChannel()->create(['name' => 'My channel']);
        LiveStream::factory()->for($user)->to($channel)->create(['room_id' => $selling->id]);

        // only the one on YouTube reads its comments here and opens them in a window
        $this->actingAs($user)->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Live on YouTube')
            ->assertSee('Read the comments')
            ->assertSee(route('meet.comments.window', $selling->code), false)
            ->assertDontSee(route('meet.comments.window', $team->code), false)
            ->assertViewHas('onAir', fn ($onAir) => $onAir->keys()->all() === [$selling->id]);
    }

    public function test_a_pre_recorded_webinar_that_has_played_is_no_longer_coming_up(): void
    {
        Http::fake();
        $user = User::factory()->onPlan('starter')->create();
        $video = $this->makeMedia($user, ['name' => 'Launch talk.mp4', 'durationMs' => 600_000]);
        $recorded = ['mode' => 'webinar', 'webinarKind' => 'recorded', 'videoMediaId' => $video->id, 'videoSeconds' => 600];
        $this->meetRoom($user, ['title' => 'Played an hour ago', 'scheduledAt' => now()->subHour()] + $recorded);
        $this->meetRoom($user, ['title' => 'Playing tonight', 'scheduledAt' => now()->addHours(3)] + $recorded);

        $this->actingAs($user)->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Playing tonight')
            ->assertDontSee('Played an hour ago');
    }

    public function test_recent_recordings_are_looked_for_on_this_computer(): void
    {
        Http::fake();
        $user = User::factory()->create();
        $startedAtMs = 1_798_000_000_000;
        $rec = $this->makeRecording($user, ['title' => 'Coaching session', 'status' => 'local', 'mediaId' => null, 'startedAtMs' => $startedAtMs, 'durationMs' => 3_725_000]);
        $this->makeRecording(User::factory()->create(), ['title' => 'Someone else', 'status' => 'local', 'mediaId' => null]);

        // the browser finds each file by the name the recorder gave it (its title and the time it started) and by how long it is
        $this->actingAs($user)->get(route('dashboard'))
            ->assertOk()
            ->assertSee('meet-app/js/meet-rec-files.js', false)
            ->assertSee('Find it')
            ->assertViewHas('recordingFiles', [
                ['id' => $rec->id, 'title' => 'Coaching session', 'status' => 'local', 'ts' => intdiv($startedAtMs, 1000), 'durationMs' => 3_725_000],
            ]);
    }

    public function test_the_eight_latest_recordings_are_listed(): void
    {
        Http::fake();
        $user = User::factory()->create();
        $today = now();
        $recordings = collect(range(1, 9))->map(function (int $n) use ($user, $today) {
            $this->travelTo($today->copy()->subDays(10 - $n));

            return $this->makeRecording($user, ['title' => 'Call '.$n, 'status' => 'local', 'mediaId' => null]);
        });
        $this->travelBack();

        $this->actingAs($user)->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Call 9')
            ->assertViewHas('recordingFiles', fn (array $rows) => array_column($rows, 'id') === $recordings->reverse()->take(8)->pluck('id')->all());
    }

    public function test_an_expired_paid_plan_falls_back_to_free(): void
    {
        $user = User::factory()->create(['plan' => 'pro', 'plan_started_at' => now()->subMonths(2), 'plan_ends_at' => now()->subDay()]);

        $this->assertSame('free', $user->planKey());
        $this->assertSame(2, $user->currentPlan()['maxParticipants']);
    }
}
