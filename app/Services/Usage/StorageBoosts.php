<?php

namespace App\Services\Usage;

use App\Models\StorageBoost;
use App\Models\User;
use App\Support\Currency;
use App\Support\Plans;
use Illuminate\Support\Collection;

/**
 * Extra storage for the library, bought in packs (config plans.storage_packs;
 * DS AXIS prices them): a pack adds its space for 30 days from the moment it
 * is paid, on any plan. Buying the same size again before it ends carries on
 * where the running one stops. When space runs out nothing is deleted: new
 * files just can't be saved until there is room again.
 */
final class StorageBoosts
{
    /**
     * The packs on sale: key => {key, mb, price, priceUsd, label, days, gcashOnly}. A
     * gcashOnly pack is not paid with PayPal: its fee is more than the pack costs. Outside
     * the Philippines only the packs with a dollar price are on sale (Currency).
     *
     * @return array<string, array{key: string, mb: int, price: float, priceUsd: float, label: string, days: int, gcashOnly: bool}>
     */
    public static function packs(): array
    {
        $prices = collect((array) (Plans::site()['storagePacks'] ?? []))->keyBy('key');
        $out = [];
        foreach ((array) config('plans.storage_packs.packs', []) as $key => $pack) {
            $remote = (array) ($prices[$key] ?? []);
            $price = (float) ($remote['price'] ?? $pack['price']);
            $gcashOnly = (bool) ($remote['gcashOnly'] ?? $pack['gcashOnly'] ?? false);
            $item = [
                'key' => (string) $key,
                'mb' => (int) ($remote['mb'] ?? $pack['mb']),
                'price' => $price,
                'priceUsd' => $gcashOnly ? 0.0 : (float) ($remote['priceUsd'] ?? $pack['priceUsd'] ?? 0),
                'label' => Plans::storageLabel((int) ($remote['mb'] ?? $pack['mb'])),
                'days' => (int) ($remote['validDays'] ?? config('plans.storage_packs.days', 30)),
                'gcashOnly' => $gcashOnly,
            ];
            if ($price > 0 && Currency::amount($item) > 0) {
                $out[(string) $key] = $item;
            }
        }

        return $out;
    }

    /** "5 GB and 20 GB": the packs paid with GCash only, or "" when there are none. */
    public static function gcashOnlyLabels(): string
    {
        return collect(self::packs())->where('gcashOnly', true)->pluck('label')->join(', ', ' and ');
    }

    /** Extra MB the user's packs add right now. */
    public static function activeMb(User $user): int
    {
        return (int) StorageBoost::query()->where('user_id', $user->id)->current()->sum('mb');
    }

    /**
     * The user's packs that run now or start later, the one that ends first first.
     *
     * @return Collection<int, StorageBoost>
     */
    public static function running(User $user): Collection
    {
        return StorageBoost::query()->where('user_id', $user->id)->where('expires_at', '>', now())->orderBy('expires_at')->get();
    }

    /** Gives a paid pack (once per payment): from now, or from the end of the pack of the same size that still runs. */
    public static function add(User $user, string $packKey, int $mb, int $days, string $paymentToken): void
    {
        if ($mb <= 0) {
            return;
        }
        $runsUntil = StorageBoost::query()->where('user_id', $user->id)->where('pack', $packKey)->max('expires_at');
        $startsAt = $runsUntil !== null && now()->lt($runsUntil) ? now()->parse($runsUntil) : now();

        StorageBoost::firstOrCreate(['payment_token' => $paymentToken], [
            'user_id' => $user->id,
            'pack' => $packKey,
            'mb' => $mb,
            'starts_at' => $startsAt,
            'expires_at' => $startsAt->copy()->addDays(max(1, $days)),
        ]);
    }
}
