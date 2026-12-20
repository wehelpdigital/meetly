<?php

namespace App\Support;

/**
 * Credits for rooms of more than config('plans.credits.freePeople') people:
 *
 *   meetings  1 credit = 1 person for 1 hour (the room runs on LiveKit, which
 *             is switched off: meetings stop at the free size for now)
 *   webinars  1 credit = 10 viewers for 1 hour (the audience watches the
 *             broadcast, App\Services\Meet\WebinarCast); the stage is free
 *
 * Spent per person per second (meet_participants.livekitSeconds, a tenth of
 * them for a viewer) and kept as minutes in hour_credits (1 credit = 60
 * minutes), oldest-expiring first.
 *
 * Prices come from config('plans.credits') merged with DS AXIS's overrides
 * (GET /api/meetly/v1/site → credits); DS AXIS always computes the amount
 * charged, these are for showing it.
 *
 * Cost (Dec 2026): $0.084–0.11 (PHP 5–6.5) per person-hour in a meeting on
 * LiveKit Cloud, so PHP 8–10 per credit keeps a 35–60% margin before payment
 * fees. A webinar for 200 reads the storage some 720,000 times an hour: about
 * $0.38 (PHP 22) against 20 credits.
 */
final class Credits
{
    public const MINUTES_PER_CREDIT = 60;

    /**
     * @return array{enabled: bool, price: float, tiers: list<array{from: int, price: float}>, min: int, max: int,
     *               validDays: int, freePeople: int, maxPeople: int, maxWebinarPeople: int, viewersPerCredit: int, maxSessionMinutes: int}
     */
    public static function pricing(): array
    {
        $defaults = (array) config('plans.credits');
        $remote = (array) (Plans::site()['credits'] ?? []);
        $merged = array_merge($defaults, array_filter(
            array_intersect_key($remote, array_flip(['enabled', 'price', 'tiers', 'min', 'max', 'validDays'])),
            fn ($v) => $v !== null
        ));

        $tiers = [];
        foreach ((array) ($merged['tiers'] ?? []) as $tier) {
            $from = (int) ($tier['from'] ?? 0);
            $price = (float) ($tier['price'] ?? 0);
            if ($from > 0 && $price > 0) {
                $tiers[] = ['from' => $from, 'price' => $price];
            }
        }
        usort($tiers, fn (array $a, array $b) => $a['from'] <=> $b['from']);

        return [
            'enabled' => (bool) ($merged['enabled'] ?? true),
            'price' => (float) ($merged['price'] ?? 10),
            'tiers' => $tiers,
            'min' => max(1, (int) ($merged['min'] ?? 20)),
            'max' => max(1, (int) ($merged['max'] ?? 10000)),
            'validDays' => max(1, (int) ($merged['validDays'] ?? 365)),
            'freePeople' => (int) ($defaults['freePeople'] ?? 10),
            'maxPeople' => (int) ($defaults['maxPeople'] ?? 100),
            'maxWebinarPeople' => (int) ($defaults['maxWebinarPeople'] ?? 200),
            'viewersPerCredit' => max(1, (int) ($defaults['viewersPerCredit'] ?? 10)),
            'maxSessionMinutes' => (int) ($defaults['maxSessionMinutes'] ?? 480),
        ];
    }

    /** The price of one credit when buying $credits at once (bigger packs cost less per credit). */
    public static function unitPrice(int $credits): float
    {
        $pricing = self::pricing();
        $price = $pricing['price'];
        foreach ($pricing['tiers'] as $tier) {
            if ($credits >= $tier['from']) {
                $price = $tier['price'];
            }
        }

        return $price;
    }

    /** What $credits cost, as shown before checkout. */
    public static function priceFor(int $credits): float
    {
        return round(max(0, $credits) * self::unitPrice($credits), 2);
    }

    /** Credits a session would use: $people for $minutes; nothing while it stays within the free size. */
    public static function estimate(int $people, int $minutes, bool $webinar = false): int
    {
        $pricing = self::pricing();
        if ($people <= $pricing['freePeople'] || $minutes <= 0) {
            return 0;
        }

        return (int) ceil($people * $minutes / self::MINUTES_PER_CREDIT / ($webinar ? $pricing['viewersPerCredit'] : 1));
    }

    /**
     * The seconds credits pay for out of $seconds more of watching a webinar, for a viewer who was in for
     * $before: one in ten, counted so that nothing is lost or doubled between two polls.
     */
    public static function viewerSeconds(int $before, int $seconds): int
    {
        $per = self::pricing()['viewersPerCredit'];

        return intdiv($before + $seconds, $per) - intdiv($before, $per);
    }

    /** Minutes → credits, rounded down to one decimal (a balance is never shown higher than it is). */
    public static function fromMinutes(int $minutes): float
    {
        return floor(max(0, $minutes) / self::MINUTES_PER_CREDIT * 10) / 10;
    }

    public static function toMinutes(int|float $credits): int
    {
        return (int) round($credits * self::MINUTES_PER_CREDIT);
    }

    /** An amount someone may buy in one checkout: at least the minimum, at most the maximum. */
    public static function clamp(int $credits): int
    {
        $pricing = self::pricing();

        return max($pricing['min'], min($pricing['max'], $credits));
    }

    /**
     * The price table shown to buyers, from the minimum purchase up: "20–199: ₱10, 200–999: ₱9, 1,000+: ₱8".
     *
     * @return list<array{from: int, to: int|null, price: float}>
     */
    public static function tierTable(): array
    {
        $pricing = self::pricing();
        $rows = [['from' => $pricing['min'], 'to' => null, 'price' => self::unitPrice($pricing['min'])]];
        foreach ($pricing['tiers'] as $tier) {
            if ($tier['from'] > $pricing['min'] && $tier['from'] <= $pricing['max']) {
                $rows[] = ['from' => $tier['from'], 'to' => null, 'price' => $tier['price']];
            }
        }
        foreach ($rows as $index => $row) {
            $rows[$index]['to'] = isset($rows[$index + 1]) ? $rows[$index + 1]['from'] - 1 : null;
        }

        return $rows;
    }

    /**
     * What the credits calculator (resources/views/components/credits/calculator.blade.php) needs in the browser.
     *
     * @return array{price: float, tiers: list<array{from: int, price: float}>, min: int, max: int, validDays: int,
     *               freePeople: int, maxPeople: int, maxWebinarPeople: int, viewersPerCredit: int, maxSessionMinutes: int}
     */
    public static function forCalculator(): array
    {
        $pricing = self::pricing();

        return [
            'price' => $pricing['price'],
            'tiers' => $pricing['tiers'],
            'min' => $pricing['min'],
            'max' => $pricing['max'],
            'validDays' => $pricing['validDays'],
            'freePeople' => $pricing['freePeople'],
            'maxPeople' => $pricing['maxPeople'],
            'maxWebinarPeople' => $pricing['maxWebinarPeople'],
            'viewersPerCredit' => $pricing['viewersPerCredit'],
            'maxSessionMinutes' => $pricing['maxSessionMinutes'],
        ];
    }

    /** How long bought credits last, in words: "12 months" (365 days), "90 days". */
    public static function validityLabel(): string
    {
        $days = self::pricing()['validDays'];
        if ($days % 365 === 0) {
            $months = intdiv($days, 365) * 12;

            return $months.' months';
        }

        return $days.' '.($days === 1 ? 'day' : 'days');
    }

    /** "1 credit", "12.5 credits", "1,200 credits". */
    public static function label(int|float $credits): string
    {
        $value = (float) $credits;
        $text = number_format($value, fmod($value, 1.0) === 0.0 ? 0 : 1);

        return $text.' '.($value === 1.0 ? 'credit' : 'credits');
    }
}
