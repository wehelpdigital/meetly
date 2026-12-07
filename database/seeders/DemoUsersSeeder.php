<?php

namespace Database\Seeders;

use App\Models\Payment;
use App\Models\User;
use Illuminate\Database\Seeder;

/**
 * Demo accounts for local development and visual QA (password "password"),
 * plus an open demo checkout for demo@meetly.test so /pay can be seen
 * without DS AXIS. Never run in production: it refuses to.
 */
class DemoUsersSeeder extends Seeder
{
    public const DEMO_CHECKOUT_TOKEN = 'demoCheckoutToken000000000000001';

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
