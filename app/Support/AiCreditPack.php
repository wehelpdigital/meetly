<?php

namespace App\Support;

/**
 * AI credits as they are sold: packs for the AI features once a paid plan's
 * credits for the month are used (PHP 99, or US$1.99 outside the
 * Philippines, for 100 credits). This is the price side, for showing it: DS
 * AXIS computes what is charged. The balance is App\Services\Ai\AiCredits.
 *
 * Prices come from config('plans.ai_pack') merged with DS AXIS's overrides
 * (GET /api/meetly/v1/site → aiPack).
 */
final class AiCreditPack
{
    /**
     * @return array{enabled: bool, credits: int, price: float, priceUsd: float, validDays: int, maxPacks: int}
     */
    public static function pricing(): array
    {
        $defaults = (array) config('plans.ai_pack');
        $remote = array_filter(
            array_intersect_key((array) (Plans::site()['aiPack'] ?? []), array_flip(['enabled', 'credits', 'price', 'priceUsd', 'validDays', 'maxPacks'])),
            fn ($v) => $v !== null
        );
        $merged = array_merge($defaults, $remote);

        $pricing = [
            'enabled' => (bool) $merged['enabled'] && (float) $merged['price'] > 0,
            'credits' => max(1, (int) $merged['credits']),
            'price' => (float) $merged['price'],
            'priceUsd' => (float) ($merged['priceUsd'] ?? 0),
            'validDays' => max(1, (int) $merged['validDays']),
            'maxPacks' => max(1, (int) $merged['maxPacks']),
        ];
        // Outside the Philippines it is sold only while it has a dollar price.
        $pricing['enabled'] = $pricing['enabled'] && Currency::amount($pricing) > 0;

        return $pricing;
    }

    /** What $packs packs cost this visit (pesos, or US dollars outside the Philippines), as shown before checkout. */
    public static function priceFor(int $packs): float
    {
        return round(max(0, $packs) * Currency::amount(self::pricing()), 2);
    }

    /** "₱99 for 100 AI credits" (or "US$1.99 for 100 AI credits" outside the Philippines). */
    public static function offer(): string
    {
        $pricing = self::pricing();

        return Currency::price($pricing).' for '.self::creditsLabel($pricing['credits']);
    }

    /** "1 AI credit", "1,200 AI credits". */
    public static function creditsLabel(int $credits): string
    {
        return number_format($credits).' AI credit'.($credits === 1 ? '' : 's');
    }

    /** How long bought credits last, in words: "12 months" (365 days), "90 days". */
    public static function validityLabel(): string
    {
        $days = self::pricing()['validDays'];

        return $days % 365 === 0 ? (intdiv($days, 365) * 12).' months' : $days.' '.($days === 1 ? 'day' : 'days');
    }
}
