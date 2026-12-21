<?php

namespace Tests\Feature\Billing;

use App\Models\HourCredit;
use App\Models\MeetRoom;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use ReflectionMethod;
use Tests\Feature\Meet\MakesMeetings;
use Tests\TestCase;

/**
 * The December 2026 price list's migration (2026_12_21_200000_new_price_list)
 * moves what accounts already had onto the new terms: unused credits and the
 * months left on Pro and Business become webinar time of the same value, and
 * every room is back on peer-to-peer with a size it can hold. Each step is run
 * on rows in their old shape.
 */
class NewPriceListMigrationTest extends TestCase
{
    use MakesMeetings, RefreshDatabase;

    public function test_unused_credits_become_webinar_time_of_the_same_value(): void
    {
        $user = User::factory()->create(['usage_settled_at' => now()->subDays(3)]);
        $endsFirst = $this->oldLot($user, minutes: 120, used: 60, expiresAt: now()->addMonth());
        $endsLater = $this->oldLot($user, minutes: 600, used: 0, expiresAt: now()->addMonths(6), note: 'Bought 10 credits');
        $expired = $this->oldLot($user, minutes: 600, used: 0, expiresAt: now()->subDay());
        $usedUp = $this->oldLot($user, minutes: 300, used: 300, expiresAt: now()->addMonth());
        $room = $this->meetRoom($user);
        $this->oldParticipant($room, joinedAt: now()->subDay(), livekitSeconds: 90 * 60);
        $this->oldParticipant($room, joinedAt: now()->subDays(5), livekitSeconds: 500 * 60); // settled before

        $this->runStep('creditsToWebinarTime');

        $this->assertSame([0, 0], [$endsFirst->fresh()->minutes, $endsFirst->fresh()->used_minutes], 'The 90 unsettled minutes use up the lot that ends first.');
        $this->assertSame(76, $endsLater->fresh()->minutes, '570 credit-minutes left × 8/60.');
        $this->assertSame(0, $endsLater->fresh()->used_minutes);
        $this->assertSame('Bought 10 credits (now webinar time)', $endsLater->fresh()->note);
        $this->assertSame([600, 0], [$expired->fresh()->minutes, $expired->fresh()->used_minutes], 'Expired credits are left alone.');
        $this->assertSame([300, 300], [$usedUp->fresh()->minutes, $usedUp->fresh()->used_minutes], 'Used-up credits are left alone.');
    }

    public function test_months_left_on_pro_and_business_become_webinar_time(): void
    {
        $this->freezeSecond();
        $pro = User::factory()->create(['plan' => 'pro', 'plan_ends_at' => now()->addDays(45)]);
        $business = User::factory()->create(['plan' => 'business', 'plan_ends_at' => now()->addDays(10)]);
        $ended = User::factory()->create(['plan' => 'pro', 'plan_ends_at' => now()->subDay()]);
        $starter = User::factory()->onPlan('starter')->create();

        $this->runStep('oldPlansToWebinarTime');

        $lot = HourCredit::where('user_id', $pro->id)->sole();
        $this->assertSame(1600, $lot->minutes, 'Two months begun: 2 × 6,000 credit-minutes × 8/60.');
        $this->assertSame(0, $lot->used_minutes);
        $this->assertTrue($lot->expires_at->eq(now()->addDays(45)->addMonths(3)), 'It lasts three months past the plan.');
        $this->assertSame('Webinar time from your Pro plan', $lot->note);
        $this->assertSame(2400, HourCredit::where('user_id', $business->id)->sole()->minutes, 'One month begun: 18,000 × 8/60.');
        $this->assertFalse(HourCredit::whereIn('user_id', [$ended->id, $starter->id])->exists());
    }

    public function test_rooms_go_back_to_peer_to_peer_and_webinars_keep_a_size(): void
    {
        $owner = User::factory()->create();
        $onLiveKit = $this->meetRoom($owner, ['engine' => 'livekit', 'smallSince' => now()]);
        $withoutCredits = $this->oldWebinar($owner, ['useCredits' => false, 'maxPeople' => 150]);
        $withCredits = $this->oldWebinar($owner, ['useCredits' => true]);
        $small = $this->oldWebinar($owner, ['maxPeople' => 8]);
        $big = $this->oldWebinar($owner, ['maxPeople' => 150, 'title' => 'Kept']);

        $this->runStep('rooms');

        $this->assertSame(['p2p', null], [$onLiveKit->fresh()->engine, $onLiveKit->fresh()->smallSince]);
        $this->assertSame(10, $withoutCredits->fresh()->settings['maxPeople'], 'A webinar that never used credits stays as big as a meeting.');
        $this->assertSame(200, $withCredits->fresh()->settings['maxPeople']);
        $this->assertSame(200, $small->fresh()->settings['maxPeople']);
        $this->assertSame(150, $big->fresh()->settings['maxPeople']);
        $this->assertSame('Kept', $big->fresh()->settings['title']);
        foreach ([$withoutCredits, $withCredits, $small, $big] as $room) {
            $this->assertArrayNotHasKey('useCredits', $room->fresh()->settings);
        }
    }

    private function runStep(string $step): void
    {
        $migration = require database_path('migrations/2026_12_21_200000_new_price_list.php');
        (new ReflectionMethod($migration, $step))->invoke($migration);
    }

    /** A lot of credits as they were kept before: person-minutes, with what was used. */
    private function oldLot(User $user, int $minutes, int $used, mixed $expiresAt, string $note = 'Credits'): HourCredit
    {
        return HourCredit::create([
            'user_id' => $user->id,
            'minutes' => $minutes,
            'used_minutes' => $used,
            'expires_at' => $expiresAt,
            'source' => 'payment',
            'note' => $note,
        ]);
    }

    private function oldParticipant(MeetRoom $room, mixed $joinedAt, int $livekitSeconds): void
    {
        DB::table('meet_participants')->insert([
            'roomId' => $room->id,
            'peerId' => (string) Str::uuid(),
            'secretHash' => hash('sha256', 'secret'),
            'name' => 'Ana',
            'status' => 'left',
            'joinedAt' => $joinedAt,
            'livekitSeconds' => $livekitSeconds,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** @param  array<string, mixed>  $settings  stored as they are, old keys included */
    private function oldWebinar(User $owner, array $settings): MeetRoom
    {
        $room = $this->meetRoom($owner, ['mode' => 'webinar']);
        DB::table('meet_rooms')->where('id', $room->id)->update(['settings' => json_encode($settings)]);

        return $room;
    }
}
