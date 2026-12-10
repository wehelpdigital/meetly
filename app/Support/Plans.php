<?php

namespace App\Support;

use App\Services\Mother\MotherClient;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * The plan catalogue: config/plans.php merged with DS AXIS's overrides from
 * GET /api/meetly/v1/site (cached; the defaults are used whenever DS AXIS
 * can't be reached). Every plan is returned with its key and every field;
 * onSale() is what the public sees. Pro and Business are retired for good
 * (RETIRED): always switched off, whatever DS AXIS says, so they are never
 * shown or sold; anyone who still holds one keeps its limits until it ends.
 * Credits have their own math in App\Support\Credits. Admin accounts work
 * with unlimited() instead of their plan (User::currentPlan).
 */
final class Plans
{
    public const ORDER = ['free', 'starter', 'pro', 'business'];

    /** Plans that are no longer sold (rooms over 10 people use credits instead). */
    public const RETIRED = ['pro', 'business'];

    /** How long one run of an admin's meeting may last (a day, so a forgotten tab still ends). */
    public const UNLIMITED_MEETING_MINUTES = 1440;

    private const FIELDS = [
        'name', 'tagline', 'price', 'yearlyPrice', 'maxParticipants', 'maxMeetingMinutes', 'largeRoomMinutes',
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
            foreach (['price', 'yearlyPrice'] as $money) {
                $plan[$money] = (float) ($plan[$money] ?? 0);
            }
            foreach (['maxParticipants', 'maxMeetingMinutes', 'largeRoomMinutes', 'storageMb', 'transcriptionMinutes'] as $int) {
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
     * What an admin account works with instead of its plan: everything Starter has, rooms of up to the
     * free size (10 people), meetings of up to a day, and storage and AI transcripts that are as good as
     * endless. Rooms past 10 people use credits, as on any paid plan. Never sold or shown publicly.
     */
    public static function unlimited(): array
    {
        $freePeople = max(1, (int) Credits::pricing()['freePeople']);

        return array_merge(self::get('starter'), [
            'key' => 'admin',
            'name' => 'Admin',
            'tagline' => 'No limits up to '.$freePeople.' people',
            'price' => 0.0,
            'yearlyPrice' => 0.0,
            'maxParticipants' => $freePeople,
            'maxMeetingMinutes' => self::UNLIMITED_MEETING_MINUTES,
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

    /** Plans someone can buy (paid and switched on). */
    public static function purchasable(): array
    {
        return array_filter(self::all(), fn (array $p) => $p['key'] !== 'free' && $p['active'] && $p['price'] > 0);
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

    /** The retired hour pack (no longer sold; kept so old payments still read). */
    public static function hourPack(): array
    {
        $remote = (array) (self::site()['hourPack'] ?? []);

        return array_merge((array) config('plans.hour_pack'), array_filter($remote, fn ($v) => $v !== null));
    }

    public static function canBuyHours(string $planKey): bool
    {
        return in_array($planKey, (array) config('plans.hour_pack_plans'), true);
    }

    /** GCash / PayPal availability and the support e-mail, as DS AXIS says. */
    public static function payments(): array
    {
        $site = self::site();

        return [
            'gcash' => (array) ($site['gcash'] ?? ['enabled' => false]),
            'paypal' => (array) ($site['paypal'] ?? ['enabled' => false]),
            'supportEmail' => $site['supportEmail'] ?? config('meetly.support_email'),
        ];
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

    /** ₱1,234 (no decimals when whole). */
    public static function money(float|int|string $amount): string
    {
        $value = (float) $amount;

        return '₱'.number_format($value, fmod($value, 1.0) === 0.0 ? 0 : 2);
    }

    public static function storageLabel(int $mb): string
    {
        if ($mb >= 1024 * 1024) {
            return rtrim(rtrim(number_format($mb / 1024 / 1024, 1), '0'), '.').' TB';
        }

        return $mb >= 1024 ? rtrim(rtrim(number_format($mb / 1024, 1), '0'), '.').' GB' : $mb.' MB';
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
