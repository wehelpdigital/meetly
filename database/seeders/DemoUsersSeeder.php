<?php

namespace Database\Seeders;

use App\Models\HourCredit;
use App\Models\Payment;
use App\Models\User;
use App\Support\Plans;
use App\Support\WebinarTime;
use Illuminate\Database\Seeder;

/**
 * Demo accounts for local development and visual QA (password "password"),
 * an open demo checkout for demo@meetly.test so /pay can be seen without
 * DS AXIS, and webinar time for starter@meetly.test (4 paid hours and a
 * small welcome gift that ends sooner). pro@ and business@ hold the
 * retired plans. Never run in production: it refuses to.
 */
class DemoUsersSeeder extends Seeder
{
    public const DEMO_CHECKOUT_TOKEN = 'demoCheckoutToken000000000000001';

    public const DEMO_TIME_TOKEN = 'demoWebinarTimeToken000000000001';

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
        $this->demoWebinarTime(User::where('email', 'starter@meetly.test')->firstOrFail());
    }

    /** Two paid packs of webinar time (applied) and a gift from support, so Billing shows lots with their end dates. */
    private function demoWebinarTime(User $user): void
    {
        $paidAt = now()->subDays(2);
        $hours = 2 * WebinarTime::pricing()['hours'];
        $title = 'LemonJuice webinar time — '.$hours.' hours';
        Payment::updateOrCreate(['token' => self::DEMO_TIME_TOKEN], [
            'user_id' => $user->id,
            'item_type' => 'hours',
            'packs' => 2,
            'hours' => $hours,
            'title' => $title,
            'amount' => WebinarTime::priceFor(2),
            'currency' => 'PHP',
            'status' => 'paid',
            'method' => 'gcash',
            'data' => ['token' => self::DEMO_TIME_TOKEN, 'ref' => $user->axisRef(), 'status' => 'paid', 'item' => ['type' => 'hours', 'packs' => 2, 'hours' => $hours]],
            'paid_at' => $paidAt,
            'applied_at' => $paidAt,
        ]);

        HourCredit::updateOrCreate(['payment_token' => self::DEMO_TIME_TOKEN], [
            'user_id' => $user->id,
            'minutes' => $hours * 60,
            'used_minutes' => 0,
            'expires_at' => $paidAt->copy()->addDays(WebinarTime::pricing()['validDays']),
            'source' => 'payment',
            'note' => $title,
        ]);

        HourCredit::updateOrCreate(['user_id' => $user->id, 'source' => 'admin', 'note' => 'Demo welcome gift'], [
            'minutes' => 30,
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
            'title' => 'LemonJuice Starter — 1 month',
            'amount' => Plans::get('starter')['price'],
            'currency' => 'PHP',
            'gcash' => ['accountName' => 'LemonJuice PH', 'accountNumber' => '0917 000 0000', 'qrUrl' => null, 'note' => 'Use "Send Money" in GCash.'],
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
            'amount' => $data['amount'],
            'currency' => 'PHP',
            'status' => 'pending',
            'data' => $data,
        ]);
    }
}
