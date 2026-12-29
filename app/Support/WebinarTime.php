<?php

namespace App\Support;

/**
 * Webinar time: the hours an audience may watch webinars inside Meetly, sold
 * in packs (PHP 150, or US$4.99 outside the Philippines, for 2 hours). One rate whatever the number of viewers, up
 * to 200. This is the price side, for showing it: DS AXIS computes what is
 * charged. The balance is App\Services\Usage\WebinarMinutes, and what spends
 * it App\Services\Meet\MeetMeter.
 *
 * Prices come from config('plans.webinar') merged with DS AXIS's overrides
 * (GET /api/meetly/v1/site → hourPack).
 */
final class WebinarTime
{
    /** What one old credit became when credits were retired (PHP 10 at PHP 75 an hour). */
    public const MINUTES_PER_OLD_CREDIT = 8;

    /**
     * @return array{enabled: bool, hours: int, price: float, priceUsd: float, validDays: int, maxPacks: int, maxPeople: int, maxSessionMinutes: int}
     */
    public static function pricing(): array
    {
        $defaults = (array) config('plans.webinar');
        $remote = array_filter(
            array_intersect_key((array) (Plans::site()['hourPack'] ?? []), array_flip(['enabled', 'hours', 'price', 'priceUsd', 'validDays', 'maxPacks'])),
            fn ($v) => $v !== null
        );
        $merged = array_merge($defaults, $remote);

        $pricing = [
            'enabled' => (bool) $merged['enabled'] && (float) $merged['price'] > 0,
            'hours' => max(1, (int) $merged['hours']),
            'price' => (float) $merged['price'],
            'priceUsd' => (float) ($merged['priceUsd'] ?? 0),
            'validDays' => max(1, (int) $merged['validDays']),
            'maxPacks' => max(1, (int) $merged['maxPacks']),
            'maxPeople' => (int) $defaults['maxPeople'],
            'maxSessionMinutes' => (int) $defaults['maxSessionMinutes'],
        ];
        // Outside the Philippines it is sold only while it has a dollar price.
        $pricing['enabled'] = $pricing['enabled'] && Currency::amount($pricing) > 0;

        return $pricing;
    }

    /** Minutes in one pack. */
    public static function packMinutes(): int
    {
        return self::pricing()['hours'] * 60;
    }

    /** What $packs packs cost this visit (pesos, or US dollars outside the Philippines), as shown before checkout. */
    public static function priceFor(int $packs): float
    {
        return round(max(0, $packs) * Currency::amount(self::pricing()), 2);
    }

    /** The packs that cover $minutes more (at least one, at most what one checkout takes). */
    public static function packsFor(int $minutes): int
    {
        return min(self::pricing()['maxPacks'], max(1, (int) ceil($minutes / self::packMinutes())));
    }

    /** "₱150 for 2 hours" (or "US$4.99 for 2 hours" outside the Philippines). */
    public static function offer(): string
    {
        $pricing = self::pricing();

        return Currency::price($pricing).' for '.Plans::minutesLabel($pricing['hours'] * 60);
    }

    /** How long bought time lasts, in words: "12 months" (365 days), "90 days". */
    public static function validityLabel(): string
    {
        $days = self::pricing()['validDays'];

        return $days % 365 === 0 ? (intdiv($days, 365) * 12).' months' : $days.' '.($days === 1 ? 'day' : 'days');
    }
}
