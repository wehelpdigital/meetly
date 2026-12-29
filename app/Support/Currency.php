<?php

namespace App\Support;

use Illuminate\Http\Request;

/**
 * Pesos in the Philippines, US dollars everywhere else.
 *
 * Every plan, webinar time and storage pack has a peso price and a US dollar price (DS AXIS's
 * Meetly > Settings; config/plans.php while DS AXIS can't be asked). Visitors outside the
 * Philippines see the dollar prices and pay them with PayPal only; GCash and bank transfers are
 * for pesos. A dollar price of 0 means it is not sold in dollars.
 *
 * Who sees dollars: never search engines and link previews (the pages stay in pesos for them);
 * else the country the edge reports (CF-IPCountry); else whether the address is one APNIC gave
 * out in the Philippines (PhilippineIpRanges). Private and unknown addresses get pesos. There is
 * no switch: the prices differ, so the country decides which ones apply.
 *
 * Payment records keep the currency they were made in (Plans::money($amount, $currency)).
 */
final class Currency
{
    public const PESOS = 'PHP';

    public const DOLLARS = 'USD';

    private const BOTS = '/bot|crawl|spider|slurp|preview|facebookexternalhit|embedly|lighthouse|whatsapp|telegram|discord|skype/i';

    /** Whether this visit sees and pays US dollars. */
    public static function usd(?Request $request = null): bool
    {
        $request ??= request();
        if (! $request->attributes->has('lj.usd')) {
            $request->attributes->set('lj.usd', self::abroad($request));
        }

        return (bool) $request->attributes->get('lj.usd');
    }

    /** "USD" or "PHP", for this visit. */
    public static function code(?Request $request = null): string
    {
        return self::usd($request) ? self::DOLLARS : self::PESOS;
    }

    /** "US dollars" or "pesos", for sentences such as "priced in pesos". */
    public static function words(?Request $request = null): string
    {
        return self::usd($request) ? 'US dollars' : 'pesos';
    }

    /**
     * What a plan, webinar time or storage pack costs this visit: $item[$field] in pesos,
     * $item[$field.'Usd'] in US dollars (0 when it is not sold in dollars).
     *
     * @param  array<string, mixed>  $item
     */
    public static function amount(array $item, string $field = 'price', ?Request $request = null): float
    {
        return (float) ($item[self::usd($request) ? $field.'Usd' : $field] ?? 0);
    }

    /**
     * That price as this visit sees it: "₱199" or "US$6.99".
     *
     * @param  array<string, mixed>  $item
     */
    public static function price(array $item, string $field = 'price', ?Request $request = null): string
    {
        return self::money(self::amount($item, $field, $request), $request);
    }

    /** An amount already in this visit's currency: "₱199" or "US$6.99". */
    public static function money(float|int|string $amount, ?Request $request = null): string
    {
        return Plans::money($amount, self::code($request));
    }

    /** An amount in this visit's currency rounded up to what is shown: a whole peso, a whole cent. */
    public static function roundUp(float $amount, ?Request $request = null): float
    {
        return self::usd($request) ? ceil(round($amount * 100, 6)) / 100 : ceil(round($amount, 6));
    }

    /**
     * What the page's own script needs to show amounts the same way (resources/js/app.js Meetly.money).
     *
     * @return array{code: string, symbol: string}
     */
    public static function forScript(?Request $request = null): array
    {
        return ['code' => self::code($request), 'symbol' => self::usd($request) ? 'US$' : '₱'];
    }

    /** Whether the visitor is outside the Philippines (by the edge's country, else the address). */
    private static function abroad(Request $request): bool
    {
        if (preg_match(self::BOTS, (string) $request->userAgent())) {
            return false;
        }
        $country = strtoupper(trim((string) $request->header('CF-IPCountry')));
        if (preg_match('/^[A-Z]{2}$/', $country) && ! in_array($country, ['XX', 'T1'], true)) {
            return $country !== 'PH';
        }
        $ip = (string) $request->ip();
        if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return false;
        }

        return ! self::inPhilippines($ip);
    }

    /** Whether APNIC gave the address out in the Philippines. */
    public static function inPhilippines(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $n = ip2long($ip);
            $low = 0;
            $high = count(PhilippineIpRanges::V4) - 1;
            while ($low <= $high) {
                $mid = intdiv($low + $high, 2);
                [$first, $last] = PhilippineIpRanges::V4[$mid];
                if ($n < $first) {
                    $high = $mid - 1;
                } elseif ($n > $last) {
                    $low = $mid + 1;
                } else {
                    return true;
                }
            }

            return false;
        }
        $packed = @inet_pton($ip);
        if ($packed === false || strlen($packed) !== 16) {
            return false;
        }
        $hex = bin2hex($packed);
        foreach (PhilippineIpRanges::V6 as [$network, $prefix]) {
            // The whole hex digits of the prefix, then the bits left over in the next digit.
            $whole = intdiv($prefix, 4);
            if (strncmp($hex, $network, $whole) !== 0) {
                continue;
            }
            $rest = $prefix % 4;
            $mask = (0xF << (4 - $rest)) & 0xF;
            if ($rest === 0 || (hexdec($hex[$whole]) & $mask) === (hexdec($network[$whole]) & $mask)) {
                return true;
            }
        }

        return false;
    }
}
