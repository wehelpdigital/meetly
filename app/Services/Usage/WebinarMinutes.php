<?php

namespace App\Services\Usage;

use App\Models\HourCredit;
use App\Models\User;
use App\Support\WebinarTime;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * A user's balance of webinar time, in minutes. Every purchase (or gift from
 * support) is a lot in hour_credits with its own end date; time is taken off
 * the lot that ends first. MeetMeter spends it while an audience watches.
 */
final class WebinarMinutes
{
    /** How long a balance read by a running webinar is reused (seconds); spending and buying refresh it. */
    private const CACHE = 20;

    /** Minutes left now. */
    public static function left(User $user): int
    {
        return (int) self::open($user)->sum(DB::raw('minutes - used_minutes'));
    }

    /** Minutes left, reused for a few seconds: every poll of a running webinar asks. */
    public static function leftCached(User $user): int
    {
        return (int) Cache::remember(self::key($user), self::CACHE, fn () => self::left($user));
    }

    public static function forget(User $user): void
    {
        Cache::forget(self::key($user));
    }

    /**
     * The lots that still have time, the one that ends first first.
     *
     * @return Collection<int, HourCredit>
     */
    public static function lots(User $user): Collection
    {
        return self::open($user)->orderBy('expires_at')->orderBy('id')->get();
    }

    /** Adds $minutes that last $validDays days. A payment's time is added once, however often it is applied. */
    public static function add(User $user, int $minutes, int $validDays, string $source, ?string $note = null, ?string $paymentToken = null): void
    {
        if ($minutes <= 0) {
            return;
        }
        $fields = [
            'user_id' => $user->id,
            'minutes' => $minutes,
            'expires_at' => now()->addDays(max(1, $validDays)),
            'source' => $source,
            'note' => $note !== null ? mb_substr($note, 0, 250) : null,
        ];
        $paymentToken !== null
            ? HourCredit::firstOrCreate(['payment_token' => $paymentToken], $fields)
            : HourCredit::create($fields);
        self::forget($user);
    }

    /** Spends up to $minutes. Returns how many there were to spend. */
    public static function spend(User $user, int $minutes): int
    {
        return self::take($user, $minutes, fn (HourCredit $lot, int $take) => $lot->increment('used_minutes', $take));
    }

    /** Support takes up to $minutes of unused time away. Returns how many it took. */
    public static function remove(User $user, int $minutes): int
    {
        return self::take($user, $minutes, fn (HourCredit $lot, int $take) => $lot->decrement('minutes', $take));
    }

    /** Minutes spent by webinars that started in the running cycle. */
    public static function spentThisCycle(User $user): int
    {
        [$start, $end] = app(UsageMeter::class)->cycle($user);

        return (int) DB::table('meet_sessions')->where('usersId', $user->id)
            ->where('startedAt', '>=', $start)->where('startedAt', '<', $end)->sum('chargedMinutes');
    }

    /** May this user buy webinar time (it is on sale; any plan)? */
    public static function canBuy(User $user): bool
    {
        return WebinarTime::pricing()['enabled'] && ! $user->isSuspended();
    }

    /** @param  callable(HourCredit, int): mixed  $apply */
    private static function take(User $user, int $minutes, callable $apply): int
    {
        if ($minutes <= 0) {
            return 0;
        }
        $taken = DB::transaction(function () use ($user, $minutes, $apply): int {
            $taken = 0;
            foreach (self::open($user)->orderBy('expires_at')->orderBy('id')->lockForUpdate()->get() as $lot) {
                $take = min($lot->minutes - $lot->used_minutes, $minutes - $taken);
                $apply($lot, $take);
                $taken += $take;
                if ($taken >= $minutes) {
                    break;
                }
            }

            return $taken;
        });
        self::forget($user);

        return $taken;
    }

    /** @return Builder<HourCredit> */
    private static function open(User $user): Builder
    {
        return HourCredit::query()->where('user_id', $user->id)->where('expires_at', '>', now())->whereColumn('used_minutes', '<', 'minutes');
    }

    private static function key(User $user): string
    {
        return 'webinar-time:'.$user->id;
    }
}
