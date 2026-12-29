<?php

namespace App\Support;

use App\Models\User;
use App\Services\Mother\MotherClient;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * The plan catalogue: config/plans.php merged with DS AXIS's overrides from
 * GET /api/meetly/v1/site (cached; the defaults are used whenever DS AXIS
 * can't be reached). Every plan is returned with its key and every field;
 * onSale() is what the public sees. Pro and Business are retired for good
 * (RETIRED): always switched off, whatever DS AXIS says, so they are never
 * shown or sold; anyone who still holds one keeps its limits until it ends.
 * Webinar time has its own math in App\Support\WebinarTime. Admin accounts
 * work with unlimited() instead of their plan (User::currentPlan).
 */
final class Plans
{
    public const ORDER = ['free', 'starter', 'pro', 'business'];

    /** Plans that are no longer sold. */
    public const RETIRED = ['pro', 'business'];

    /** A whole day: how long a meeting "without a time limit" may run, so a forgotten tab still ends. */
    public const NO_TIME_LIMIT = 1440;

    private const FIELDS = [
        'name', 'tagline', 'price', 'yearlyPrice', 'priceUsd', 'yearlyPriceUsd', 'maxParticipants', 'maxMeetingMinutes', 'monthlyMinutes',
        'storageMb', 'transcriptionMinutes', 'aiClips', 'watermark', 'active',
    ];

    /** @var array<string, array>|null */
    private static ?array $memo = null;

    /** @return array<string, array> every plan, in display order */
    public static function all(): array
    {
        if (self::$memo !== null) {
            return self::$memo;
        }

        $defaults = (array) config('plans.plans');
        $remote = (array) (self::site()['plans'] ?? []);
        $plans = [];

        foreach (self::ORDER as $key) {
            $base = (array) ($defaults[$key] ?? []);
            $override = array_intersect_key((array) ($remote[$key] ?? []), array_flip(self::FIELDS));
            $plan = array_merge($base, array_filter($override, fn ($v) => $v !== null));
            $plan['key'] = $key;
            foreach (['price', 'yearlyPrice', 'priceUsd', 'yearlyPriceUsd'] as $money) {
                $plan[$money] = (float) ($plan[$money] ?? 0);
            }
            foreach (['maxParticipants', 'maxMeetingMinutes', 'monthlyMinutes', 'storageMb', 'transcriptionMinutes'] as $int) {
                $plan[$int] = (int) ($plan[$int] ?? 0);
            }
            foreach (['aiClips', 'watermark', 'active'] as $bool) {
                $plan[$bool] = (bool) ($plan[$bool] ?? false);
            }
            if (self::isRetired($key)) {
                $plan['active'] = false;
            }
            $plan['unlimited'] = false;
            $plans[$key] = $plan;
        }

        return self::$memo = $plans;
    }

    public static function get(string $key): array
    {
        return self::all()[$key] ?? self::all()['free'];
    }

    /**
     * What an admin account works with instead of its plan: everything Starter has, meetings of up to 10
     * people, and storage that is as good as endless. Webinars for more people use webinar time, as on any
     * plan. Never sold or shown publicly.
     */
    public static function unlimited(): array
    {
        $people = self::largestMeeting();

        return array_merge(self::get('starter'), [
            'key' => 'admin',
            'name' => 'Admin',
            'tagline' => 'No limits up to '.$people.' people',
            'price' => 0.0,
            'yearlyPrice' => 0.0,
            'priceUsd' => 0.0,
            'yearlyPriceUsd' => 0.0,
            'maxParticipants' => $people,
            'maxMeetingMinutes' => self::NO_TIME_LIMIT,
            'monthlyMinutes' => 0,
            'storageMb' => 1024 * 1024,
            'transcriptionMinutes' => 1_000_000,
            'aiClips' => true,
            'watermark' => false,
            'active' => false,
            'unlimited' => true,
        ]);
    }

    public static function exists(string $key): bool
    {
        return in_array($key, self::ORDER, true);
    }

    public static function isRetired(string $key): bool
    {
        return in_array($key, self::RETIRED, true);
    }

    /** Plans someone can buy (paid and switched on, with a price in this visit's currency). */
    public static function purchasable(): array
    {
        return array_filter(self::all(), fn (array $p) => $p['key'] !== 'free' && $p['active'] && $p['price'] > 0 && Currency::amount($p) > 0);
    }

    /**
     * The plans shown to the public: Free plus every plan that is switched on (Pro and Business are retired).
     *
     * @return array<string, array>
     */
    public static function onSale(): array
    {
        return array_filter(self::all(), fn (array $p) => $p['key'] === 'free' || $p['active']);
    }

    public static function rank(string $key): int
    {
        return (int) array_search($key, self::ORDER, true);
    }

    /** Whether a bigger plan than this one is on sale (Starter is the top plan while Pro and Business are retired). */
    public static function hasUpgradeFrom(string $key): bool
    {
        foreach (array_keys(self::purchasable()) as $purchasableKey) {
            if (self::rank($purchasableKey) > self::rank($key)) {
                return true;
            }
        }

        return false;
    }

    /** The most people any meeting (or a webinar's stage) can hold. */
    public static function largestMeeting(): int
    {
        return max(1, (int) config('plans.standard_room_max', 10));
    }

    /**
     * The Free plan for someone who signed up before the December 2026 price list: the old limits until
     * config('plans.early_accounts.until'), so nobody's calls change without notice.
     */
    public static function freeFor(User $user): array
    {
        $plan = self::get('free');
        if (self::changesOn($user) === null) {
            return $plan;
        }
        $old = (array) config('plans.early_accounts');

        return array_merge($plan, ['maxParticipants' => (int) $old['maxParticipants'], 'monthlyMinutes' => (int) $old['monthlyMinutes']]);
    }

    /** The day this Free account moves to the new Free limits, or null when it already has them. */
    public static function changesOn(User $user): ?CarbonImmutable
    {
        $old = (array) config('plans.early_accounts');
        if (empty($old['before']) || empty($old['until']) || ! $user->created_at || $user->planKey() !== 'free' || $user->hasNoLimits()) {
            return null;
        }
        $until = CarbonImmutable::parse($old['until'], 'Asia/Manila');

        return $until->isFuture() && $user->created_at->lt(CarbonImmutable::parse($old['before'], 'Asia/Manila')) ? $until : null;
    }

    /** GCash / bank transfer / PayPal availability and the support e-mail, as DS AXIS says. */
    public static function payments(): array
    {
        $site = self::site();

        return [
            'gcash' => (array) ($site['gcash'] ?? ['enabled' => false]),
            'bank' => (array) ($site['bank'] ?? ['enabled' => false]),
            'paypal' => (array) ($site['paypal'] ?? ['enabled' => false]),
            'supportEmail' => $site['supportEmail'] ?? config('meetly.support_email'),
        ];
    }

    /**
     * "GCash, a bank transfer or PayPal": the ways to pay that are open (all three
     * when DS AXIS can't be asked, as before), without PayPal for $withoutPaypal.
     * Outside the Philippines (US dollars) it is PayPal only.
     */
    public static function waysToPay(?array $methods = null, bool $withoutPaypal = false): string
    {
        if (Currency::usd()) {
            return 'PayPal';
        }
        $methods ??= self::payments();
        $ways = array_keys(array_filter([
            'GCash' => (bool) ($methods['gcash']['enabled'] ?? false),
            'a bank transfer' => (bool) ($methods['bank']['enabled'] ?? false),
            'PayPal' => ! $withoutPaypal && (bool) ($methods['paypal']['enabled'] ?? false),
        ]));
        if ($ways === []) {
            $ways = $withoutPaypal ? ['GCash'] : ['GCash', 'PayPal'];
        }

        return count($ways) > 1 ? implode(', ', array_slice($ways, 0, -1)).' or '.end($ways) : $ways[0];
    }

    /** DS AXIS's /site answer (cached), or [] when it can't be reached. */
    public static function site(): array
    {
        try {
            $cached = Cache::get('meetly.mother.site');
            if (is_array($cached)) {
                return $cached;
            }

            // A good answer is kept for site_cache seconds; a failed read only for a minute, so a short
            // DS AXIS outage doesn't hide GCash/PayPal for long.
            $site = app(MotherClient::class)->site();
            Cache::put('meetly.mother.site', $site ?? [], is_array($site) ? (int) config('meetly.mother.site_cache', 600) : 60);

            return $site ?? [];
        } catch (Throwable $e) {
            report($e);

            return [];
        }
    }

    public static function forget(): void
    {
        self::$memo = null;
        Cache::forget('meetly.mother.site');
    }

    /** ₱1,234 or US$6.99 (no decimals when whole), in pesos unless $currency says USD. */
    public static function money(float|int|string $amount, ?string $currency = Currency::PESOS): string
    {
        $value = (float) $amount;
        $symbol = strtoupper((string) $currency) === Currency::DOLLARS ? 'US$' : '₱';

        return $symbol.number_format($value, fmod($value, 1.0) === 0.0 ? 0 : 2);
    }

    public static function storageLabel(int $mb): string
    {
        if ($mb >= 1024 * 1024) {
            return rtrim(rtrim(number_format($mb / 1024 / 1024, 1), '0'), '.').' TB';
        }

        return $mb >= 1024 ? rtrim(rtrim(number_format($mb / 1024, 1), '0'), '.').' GB' : $mb.' MB';
    }

    /** 2 → "1-on-1 meetings", 10 → "Up to 10 people". */
    public static function peopleLabel(int $people): string
    {
        return $people <= 2 ? '1-on-1 meetings' : 'Up to '.$people.' people';
    }

    /** "600 minutes a month", or "Unlimited meetings" for a plan without a monthly limit. */
    public static function monthlyLabel(int $minutes): string
    {
        return $minutes > 0 ? number_format($minutes).' minutes a month' : 'Unlimited meetings';
    }

    /** "Up to 10 hours", or "No time limit" for a plan whose meetings may run all day. */
    public static function meetingLengthLabel(int $minutes): string
    {
        return $minutes <= 0 || $minutes >= self::NO_TIME_LIMIT ? 'No time limit' : 'Up to '.self::minutesLabel($minutes);
    }

    /** 45 → "45 min", 120 → "2 hours", 90 → "1 hr 30 min". */
    public static function minutesLabel(int $minutes): string
    {
        if ($minutes < 60) {
            return $minutes.' min';
        }
        $hours = intdiv($minutes, 60);
        if ($minutes % 60 === 0) {
            return $hours.' '.($hours === 1 ? 'hour' : 'hours');
        }

        return $hours.' hr '.($minutes % 60).' min';
    }
}
