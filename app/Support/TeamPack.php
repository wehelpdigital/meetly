<?php

namespace App\Support;

/**
 * Team accounts as they are sold: an upgrade on any plan for PHP 349 a month (US$6 outside the Philippines), bought
 * for 1 or 12 months, for up to `seats` members. This is the price side, for showing it: DS AXIS computes what is
 * charged. Who is in a team is App\Services\Teams\Teams.
 *
 * Prices come from config('plans.team_pack') merged with DS AXIS's overrides (GET /api/meetly/v1/site → teamPack).
 */
final class TeamPack
{
    /**
     * @return array{enabled: bool, price: float, priceUsd: float, seats: int}
     */
    public static function pricing(): array
    {
        $defaults = (array) config('plans.team_pack');
        $remote = array_filter(
            array_intersect_key((array) (Plans::site()['teamPack'] ?? []), array_flip(['enabled', 'price', 'priceUsd', 'seats'])),
            fn ($v) => $v !== null
        );
        $merged = array_merge($defaults, $remote);

        $pricing = [
            'enabled' => (bool) $merged['enabled'] && (float) $merged['price'] > 0,
            'price' => (float) $merged['price'],
            'priceUsd' => (float) ($merged['priceUsd'] ?? 0),
            'seats' => max(1, (int) $merged['seats']),
        ];
        // Outside the Philippines it is sold only while it has a dollar price.
        $pricing['enabled'] = $pricing['enabled'] && Currency::amount($pricing) > 0;

        return $pricing;
    }

    /** What $months months cost this visit (pesos, or US dollars outside the Philippines). */
    public static function priceFor(int $months): float
    {
        return round(max(0, $months) * Currency::amount(self::pricing()), 2);
    }

    /** "₱349 a month" (or "US$6 a month" outside the Philippines). */
    public static function offer(): string
    {
        return Currency::price(self::pricing()).' a month';
    }

    /** "10 members". */
    public static function seatsLabel(?int $seats = null): string
    {
        $seats ??= self::pricing()['seats'];

        return number_format($seats).' '.($seats === 1 ? 'member' : 'members');
    }
}
