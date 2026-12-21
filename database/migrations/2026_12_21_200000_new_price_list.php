<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The December 2026 price list: Free with 600 minutes a month, Starter at
 * PHP 199, webinar time instead of credits, storage packs in pesos, and no
 * more LiveKit.
 *
 *   meet_sessions    what a run used: countedSeconds (free minutes), webinarSeconds and chargedMinutes
 *                    (webinar time), meteredAt (counted up to here)
 *   payments         storage_pack, storage_mb
 *   storage_boosts   payment_token (one pack per payment); the renewing from credits goes
 *   hour_credits     from person-minutes of credits to minutes of webinar time of the same value
 *   meet_rooms       back on peer-to-peer; webinars that did not use credits hold 10 people
 *
 * users.usage_settled_at and meet_participants.livekitSeconds are no longer
 * used; they stay, because the release before this one still reads them while
 * this one goes live.
 */
return new class extends Migration
{
    /** 60 credit-minutes (1 credit, PHP 10) are worth 8 minutes of webinar time (PHP 75 an hour). */
    private const CREDIT_MINUTE = 8 / 60;

    /** The credits a month of the old plans was worth: 6,000 and 18,000 person-minutes. */
    private const OLD_PLAN_MINUTES = ['pro' => 6000, 'business' => 18000];

    public function up(): void
    {
        Schema::table('meet_sessions', function (Blueprint $table) {
            $table->unsignedInteger('countedSeconds')->default(0)->after('attendeeSeconds');
            $table->unsignedInteger('webinarSeconds')->default(0)->after('countedSeconds');
            $table->unsignedInteger('chargedMinutes')->default(0)->after('webinarSeconds');
            $table->dateTime('meteredAt')->nullable()->after('chargedMinutes');
        });
        Schema::table('payments', function (Blueprint $table) {
            $table->string('storage_pack', 20)->nullable()->after('credits');
            $table->unsignedInteger('storage_mb')->nullable()->after('storage_pack');
        });
        Schema::table('storage_boosts', function (Blueprint $table) {
            $table->dropColumn(['minutes', 'auto_renew', 'renewed_at']);
        });
        Schema::table('storage_boosts', function (Blueprint $table) {
            $table->string('payment_token', 64)->nullable()->unique()->after('expires_at');
        });

        $this->creditsToWebinarTime();
        $this->oldPlansToWebinarTime();
        $this->rooms();

        Cache::forget('meetly.mother.site');
    }

    public function down(): void
    {
        Schema::table('meet_sessions', function (Blueprint $table) {
            $table->dropColumn(['countedSeconds', 'webinarSeconds', 'chargedMinutes', 'meteredAt']);
        });
        Schema::table('payments', function (Blueprint $table) {
            $table->dropColumn(['storage_pack', 'storage_mb']);
        });
        Schema::table('storage_boosts', function (Blueprint $table) {
            $table->dropUnique(['payment_token']);
        });
        Schema::table('storage_boosts', function (Blueprint $table) {
            $table->dropColumn('payment_token');
            $table->unsignedInteger('minutes')->default(0);
            $table->boolean('auto_renew')->default(false);
            $table->timestamp('renewed_at')->nullable();
        });
    }

    /** Every lot that still has credits: what is left of it now (this month's use taken off) as webinar minutes. */
    private function creditsToWebinarTime(): void
    {
        $lots = DB::table('hour_credits')->where('expires_at', '>', now())->whereColumn('used_minutes', '<', 'minutes')
            ->orderBy('expires_at')->orderBy('id')->get()->groupBy('user_id');

        foreach ($lots as $userId => $mine) {
            $since = DB::table('users')->where('id', $userId)->value('usage_settled_at') ?? $mine->min('created_at');
            $unsettled = (int) ceil((int) DB::table('meet_participants')
                ->join('meet_rooms', 'meet_rooms.id', '=', 'meet_participants.roomId')
                ->where('meet_rooms.usersId', $userId)->where('meet_participants.joinedAt', '>=', $since)
                ->sum('meet_participants.livekitSeconds') / 60);

            foreach ($mine as $lot) {
                $left = $lot->minutes - $lot->used_minutes;
                $used = min($left, $unsettled);
                $unsettled -= $used;
                DB::table('hour_credits')->where('id', $lot->id)->update([
                    'minutes' => (int) ceil(($left - $used) * self::CREDIT_MINUTE),
                    'used_minutes' => 0,
                    'expires_at' => $lot->expires_at, // said out loud: older MySQL moves an unmentioned first timestamp to now
                    'note' => mb_substr(trim($lot->note.' (now webinar time)'), 0, 250),
                    'updated_at' => now(),
                ]);
            }
        }
    }

    /** Pro and Business came with time for large rooms every month: what the months left are worth, as webinar time. */
    private function oldPlansToWebinarTime(): void
    {
        $users = DB::table('users')->whereIn('plan', array_keys(self::OLD_PLAN_MINUTES))->where('plan_ends_at', '>', now())->get(['id', 'plan', 'plan_ends_at']);
        foreach ($users as $user) {
            $ends = Carbon::parse($user->plan_ends_at);
            $months = max(1, (int) ceil(now()->diffInDays($ends, true) / 30));
            DB::table('hour_credits')->insert([
                'user_id' => $user->id,
                'minutes' => (int) ceil(self::OLD_PLAN_MINUTES[$user->plan] * $months * self::CREDIT_MINUTE),
                'used_minutes' => 0,
                'expires_at' => $ends->copy()->addMonths(3),
                'source' => 'admin',
                'note' => 'Webinar time from your '.ucfirst($user->plan).' plan',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    private function rooms(): void
    {
        DB::table('meet_rooms')->where('engine', '!=', 'p2p')->update(['engine' => 'p2p', 'smallSince' => null]);

        DB::table('meet_rooms')->where('mode', 'webinar')->orderBy('id')->each(function (object $room): void {
            $settings = (array) json_decode((string) $room->settings, true);
            if (($settings['useCredits'] ?? true) === false) {
                $settings['maxPeople'] = 10;
            } elseif (! isset($settings['maxPeople']) || (int) $settings['maxPeople'] <= 10) {
                $settings['maxPeople'] = 200;
            }
            unset($settings['useCredits']);
            DB::table('meet_rooms')->where('id', $room->id)->update(['settings' => json_encode($settings, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
        });
    }
};
