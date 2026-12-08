<?php

namespace Database\Seeders;

use App\Models\HourCredit;
use App\Models\Payment;
use App\Models\User;
use App\Support\Credits;
use Illuminate\Database\Seeder;

/**
 * Demo accounts for local development and visual QA (password "password"),
 * an open demo checkout for demo@meetly.test so /pay can be seen without
 * DS AXIS, and credits for starter@meetly.test (a paid lot of 120 and a
 * small welcome lot that expires sooner). pro@ and business@ hold the
 * retired plans. Never run in production: it refuses to.
 */
class DemoUsersSeeder extends Seeder
{
    public const DEMO_CHECKOUT_TOKEN = 'demoCheckoutToken000000000000001';

    public const DEMO_CREDITS_TOKEN = 'demoCreditsToken0000000000000001';

    public function run(): void
    {
        if (app()->isProduction()) {
            $this->command?->warn('DemoUsersSeeder does not run in production.');

            return;
        }

        $accounts = [
            ['demo@meetly.test', 'Maria Santos', 'free'],
            ['starter@meetly.test', 'Paolo Reyes', 'starter'],
            ['pro@meetly.test', 'Andrea Cruz', 'pro'],
            ['business@meetly.test', 'Miguel Garcia', 'business'],
        ];

        foreach ($accounts as [$email, $name, $plan]) {
            User::updateOrCreate(['email' => $email], [
                'name' => $name,
                'password' => 'password',
                'email_verified_at' => now(),
                'plan' => $plan,
                'plan_started_at' => $plan === 'free' ? null : now()->subDays(3),
                'plan_ends_at' => $plan === 'free' ? null : now()->addDays(27),
                'status' => 'active',
            ]);
        }

        $this->demoCheckout(User::where('email', 'demo@meetly.test')->firstOrFail());
        $this->demoCredits(User::where('email', 'starter@meetly.test')->firstOrFail());
    }

    /** A paid credits purchase (applied) and a welcome lot from support, so Billing shows lots with expiry. */
    private function demoCredits(User $user): void
    {
        $paidAt = now()->subDays(2);
        Payment::updateOrCreate(['token' => self::DEMO_CREDITS_TOKEN], [
            'user_id' => $user->id,
            'item_type' => 'credits',
            'credits' => 120,
            'title' => 'Meetly credits × 120',
            'amount' => Credits::priceFor(120),
            'currency' => 'PHP',
            'status' => 'paid',
            'method' => 'gcash',
            'data' => ['token' => self::DEMO_CREDITS_TOKEN, 'ref' => $user->axisRef(), 'status' => 'paid', 'item' => ['type' => 'credits', 'credits' => 120]],
            'paid_at' => $paidAt,
            'applied_at' => $paidAt,
        ]);

        HourCredit::updateOrCreate(['payment_token' => self::DEMO_CREDITS_TOKEN], [
            'user_id' => $user->id,
            'minutes' => Credits::toMinutes(120),
            'used_minutes' => 0,
            'expires_at' => $paidAt->copy()->addDays(Credits::pricing()['validDays']),
            'source' => 'payment',
            'note' => 'Meetly credits × 120',
        ]);

        HourCredit::updateOrCreate(['user_id' => $user->id, 'source' => 'admin', 'note' => 'Demo welcome credits'], [
            'minutes' => Credits::toMinutes(10),
            'used_minutes' => 0,
            'expires_at' => now()->addDays(30),
        ]);
    }

    private function demoCheckout(User $user): void
    {
        $data = [
            'token' => self::DEMO_CHECKOUT_TOKEN,
            'ref' => $user->axisRef(),
            'status' => 'pending',
            'item' => ['type' => 'plan', 'plan' => 'starter', 'months' => 1],
            'title' => 'Meetly Starter — 1 month',
            'amount' => 200,
            'currency' => 'PHP',
            'gcash' => ['accountName' => 'Meetly PH', 'accountNumber' => '0917 000 0000', 'qrUrl' => null, 'note' => 'Use "Send Money" in GCash.'],
            'paypalEnabled' => true,
            'createdAt' => now()->toIso8601String(),
            'expiresAt' => now()->addDays(2)->toIso8601String(),
        ];

        Payment::updateOrCreate(['token' => self::DEMO_CHECKOUT_TOKEN], [
            'user_id' => $user->id,
            'item_type' => 'plan',
            'plan' => 'starter',
            'months' => 1,
            'title' => $data['title'],
            'amount' => 200,
            'currency' => 'PHP',
            'status' => 'pending',
            'data' => $data,
        ]);
    }
}
