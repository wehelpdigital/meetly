<?php

namespace App\Services\Usage;

use App\Models\StorageBoost;
use App\Models\User;
use App\Support\Credits;
use App\Support\PaidFeatures;
use App\Support\Plans;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * More storage, paid with credits (paid plans; config plans.storage_packs):
 * a pack adds its space for 30 days, at once, and renews itself from the
 * credit balance when it ends unless auto-renew is off (storage:renew). A
 * pack keeps counting until it ends even if the plan ends first (it was paid
 * for). When space runs out nothing is deleted: new recordings and files
 * just can't be saved until there is room again.
 */
class StorageBoosts
{
    public function __construct(private UsageMeter $usage) {}

    /**
     * The packs on sale: key => {key, mb, credits, label, days}.
     *
     * @return array<string, array{key: string, mb: int, credits: int, label: string, days: int}>
     */
    public static function packs(): array
    {
        $days = (int) config('plans.storage_packs.days', 30);
        $out = [];
        foreach ((array) config('plans.storage_packs.packs', []) as $key => $pack) {
            $mb = (int) ($pack['mb'] ?? 0);
            $credits = (int) ($pack['credits'] ?? 0);
            if ($mb > 0 && $credits > 0) {
                $out[(string) $key] = ['key' => (string) $key, 'mb' => $mb, 'credits' => $credits, 'label' => Plans::storageLabel($mb), 'days' => $days];
            }
        }

        return $out;
    }

    /** Extra MB the user's packs add right now. */
    public static function activeMb(User $user): int
    {
        return (int) StorageBoost::query()->where('user_id', $user->id)->current()->sum('mb');
    }

    /**
     * Buys a pack with credits.
     *
     * @return array{ok: bool, error: ?string, boost: ?StorageBoost}
     */
    public function buy(User $user, string $packKey, bool $autoRenew = false): array
    {
        $pack = self::packs()[$packKey] ?? null;
        if (! $pack) {
            return ['ok' => false, 'error' => 'Pick one of the storage packs.', 'boost' => null];
        }
        if (! PaidFeatures::allows($user, 'storageBoost')) {
            return ['ok' => false, 'error' => 'More storage comes with the '.PaidFeatures::planName().' plan.', 'boost' => null];
        }

        return $this->charge($user, $pack, now(), $autoRenew);
    }

    /**
     * Renews packs ending within the next hour (auto-renew on, credits enough): the new one starts when the old
     * one ends. Runs from storage:renew, and for one person when they open billing. Returns how many renewed.
     */
    public function renewDue(?User $only = null): int
    {
        $n = 0;
        StorageBoost::query()->where('auto_renew', true)->whereNull('renewed_at')
            ->when($only, fn ($query) => $query->where('user_id', $only->id))
            ->where('expires_at', '<=', now()->addHour())->where('expires_at', '>', now()->subDay())
            ->orderBy('expires_at')->limit(500)->get()
            ->each(function (StorageBoost $boost) use (&$n) {
                $user = $boost->user;
                $pack = self::packs()[$boost->pack] ?? null;
                if (! $user || ! $pack || ! PaidFeatures::allows($user, 'storageBoost')) {
                    $boost->forceFill(['auto_renew' => false])->save();

                    return;
                }
                $result = $this->charge($user, $pack, $boost->expires_at->isFuture() ? $boost->expires_at : now(), true);
                if ($result['ok']) {
                    $boost->forceFill(['renewed_at' => now()])->save();
                    $n++;
                } elseif ($boost->expires_at->isPast()) {
                    $boost->forceFill(['auto_renew' => false])->save(); // not enough credits: it ends
                }
            });

        return $n;
    }

    /**
     * @param  array{key: string, mb: int, credits: int, label: string, days: int}  $pack
     * @return array{ok: bool, error: ?string, boost: ?StorageBoost}
     */
    private function charge(User $user, array $pack, CarbonInterface $startsAt, bool $autoRenew): array
    {
        $minutes = $pack['credits'] * Credits::MINUTES_PER_CREDIT;

        return DB::transaction(function () use ($user, $pack, $minutes, $startsAt, $autoRenew) {
            if (! $this->usage->spendCreditMinutes($user, $minutes)) {
                return ['ok' => false, 'error' => 'You need '.Credits::label($pack['credits']).' for '.$pack['label'].'. Buy more credits first.', 'boost' => null];
            }
            $boost = StorageBoost::create([
                'user_id' => $user->id,
                'pack' => $pack['key'],
                'mb' => $pack['mb'],
                'minutes' => $minutes,
                'starts_at' => $startsAt,
                'expires_at' => $startsAt->copy()->addDays($pack['days']),
                'auto_renew' => $autoRenew,
            ]);

            return ['ok' => true, 'error' => null, 'boost' => $boost];
        });
    }
}
