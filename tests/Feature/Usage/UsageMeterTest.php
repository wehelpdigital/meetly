<?php

namespace Tests\Feature\Usage;

use App\Models\HourCredit;
use App\Models\MeetSession;
use App\Models\User;
use App\Services\Usage\UsageMeter;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * What a user has used this month: the meeting minutes of a plan with a
 * monthly limit, the webinar time and storage shown on the dashboard.
 */
class UsageMeterTest extends TestCase
{
    use RefreshDatabase;

    private UsageMeter $meter;

    protected function setUp(): void
    {
        parent::setUp();
        $this->meter = app(UsageMeter::class);
    }

    public function test_cycles_run_monthly_from_the_plan_start(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-03-20 10:00'));
        $user = User::factory()->create(['plan' => 'pro', 'plan_started_at' => '2026-01-05 09:00', 'plan_ends_at' => '2026-12-05 09:00']);

        [$start, $end] = $this->meter->cycle($user);

        $this->assertSame('2026-03-05', $start->toDateString());
        $this->assertSame('2026-04-05', $end->toDateString());
    }

    public function test_a_free_account_has_600_minutes_that_start_again_every_month(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-03-20 10:00'));
        $user = User::factory()->create(['created_at' => '2026-01-05 09:00']);
        $this->liveRun($user, '2026-03-10 10:00', 40 * 60 + 59);
        $this->liveRun($user, '2026-03-18 10:00', 30);
        $this->liveRun($user, '2026-02-25 10:00', 300 * 60);      // last month
        $this->liveRun(User::factory()->create(), '2026-03-10 10:00', 90 * 60);

        $minutes = $this->meter->meetingMinutes($user);

        $this->assertSame([41, 600, 559, 7], [$minutes['used'], $minutes['cap'], $minutes['left'], $minutes['percent']]);
        $this->assertSame('2026-04-05', $minutes['periodEnd']->toDateString());

        $this->liveRun($user, '2026-03-19 10:00', 700 * 60);
        $this->assertSame(0, $this->meter->meetingMinutes($user)['left'], 'Never below zero: the last meeting could finish.');

        $this->travelTo(CarbonImmutable::parse('2026-04-06 10:00'));
        $this->assertSame(600, $this->meter->meetingMinutes($user)['left']);
    }

    public function test_starter_has_no_monthly_limit(): void
    {
        $user = User::factory()->onPlan('starter')->create();

        $minutes = $this->meter->meetingMinutes($user);

        $this->assertNull($minutes['cap']);
        $this->assertNull($minutes['left']);
        $this->assertSame(0, $minutes['percent']);
    }

    public function test_the_summary_lists_the_webinar_time_left_and_what_the_month_used(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-06-10 10:00'));
        $user = User::factory()->create(['created_at' => '2026-06-01 00:00']);
        $this->lot($user, 120, '2027-06-01', 30);
        $this->lot($user, 60, '2026-06-05');                   // ended: not listed, not counted
        $this->liveRun($user, '2026-06-09 10:00', 0, 30);

        $webinar = $this->meter->summary($user)['webinar'];

        $this->assertTrue($webinar['enabled']);
        $this->assertSame([90, 30], [$webinar['left'], $webinar['used']]);
        $this->assertCount(1, $webinar['lots']);
        $this->assertSame([120, 90], [$webinar['lots'][0]['minutes'], $webinar['lots'][0]['left']]);
        $this->assertSame('2027-06-01', $webinar['lots'][0]['expiresAt']->toDateString());
    }

    public function test_storage_quota_counts_live_files(): void
    {
        $user = User::factory()->create();
        $cap = $this->meter->storageCapBytes($user);

        DB::table('meet_media')->insert($this->media($user, 1024 * 1024));
        DB::table('meet_media')->insert($this->media($user, 5 * 1024 * 1024, 'deleted'));

        $this->assertSame(1024 * 1024, $this->meter->storageUsedBytes($user));
        $this->assertTrue($this->meter->canStore($user, $cap - 1024 * 1024));
        $this->assertFalse($this->meter->canStore($user, $cap));
    }

    /** A live run in one of $user's rooms: the seconds two or more people were in, and the webinar minutes it used. */
    private function liveRun(User $user, string $startedAt, int $countedSeconds, int $chargedMinutes = 0): void
    {
        MeetSession::create([
            'roomId' => 1, 'usersId' => $user->id, 'engine' => 'p2p', 'startedAt' => $startedAt, 'endedAt' => $startedAt,
            'endReason' => 'empty', 'countedSeconds' => $countedSeconds, 'chargedMinutes' => $chargedMinutes,
        ]);
    }

    private function lot(User $user, int $minutes, string $expiresAt, int $used = 0): HourCredit
    {
        return HourCredit::create(['user_id' => $user->id, 'minutes' => $minutes, 'used_minutes' => $used, 'expires_at' => $expiresAt, 'source' => 'payment', 'note' => 'Webinar time']);
    }

    /** @return array<string, mixed> */
    private function media(User $user, int $bytes, string $deleteStatus = 'active'): array
    {
        $columns = DB::getSchemaBuilder()->getColumnListing('meet_media');
        $row = [
            'usersId' => $user->id, 'kind' => 'video', 'source' => 'record', 'name' => 'Clip', 'path' => 'media/'.$user->id.'/x.webm',
            'mime' => 'video/webm', 'sizeBytes' => $bytes, 'status' => 'ready', 'delete_status' => $deleteStatus,
            'created_at' => now(), 'updated_at' => now(),
        ];

        return array_intersect_key($row, array_flip($columns));
    }
}
