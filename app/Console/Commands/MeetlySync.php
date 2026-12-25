<?php

namespace App\Console\Commands;

use App\Http\Controllers\App\SupportController;
use App\Models\Payment;
use App\Models\User;
use App\Services\Ai\AiRouter;
use App\Services\Billing\Subscriptions;
use App\Services\Mother\ClientSync;
use App\Services\Mother\MotherClient;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Throwable;

/**
 * Keeps Meetly and DS AXIS in step when an event or a call was missed:
 *
 *   payments   re-reads open checkouts (a paid one is applied, expired/rejected recorded)
 *   support    sends tickets that were queued while DS AXIS was away
 *   AI usage   what AI clips spent on Claude and Gemini this credit cycle (AiRouter::report)
 *   clients    (--clients) pushes every account seen in the last 2 days, every paying
 *              account and every plan that ended in the last day to the client registry
 */
#[Signature('meetly:sync {--clients : Also push accounts to the DS AXIS client registry}')]
#[Description('Sync open payments, queued support tickets and (optionally) clients with DS AXIS')]
class MeetlySync extends Command
{
    public function handle(MotherClient $mother, Subscriptions $subscriptions, ClientSync $clients, SupportController $support, AiRouter $ai): int
    {
        if (! $mother->configured()) {
            $this->warn('DS AXIS is not configured (MOTHER_API_TOKEN); nothing to sync.');

            return self::SUCCESS;
        }

        $updated = 0;
        Payment::query()->whereIn('status', Payment::OPEN)->where('created_at', '>', now()->subDays(5))->with('user')->limit(100)->get()
            ->each(function (Payment $payment) use ($mother, $subscriptions, &$updated) {
                try {
                    $answer = $mother->checkout($payment->token);
                    if ($answer['ok'] && $payment->user && ($answer['data']['ref'] ?? $payment->user->axisRef()) === $payment->user->axisRef()) {
                        $before = $payment->status;
                        $after = $subscriptions->sync($payment->user, $answer['data']);
                        if ($after->status !== $before) {
                            $updated++;
                        }
                    }
                } catch (Throwable $e) {
                    report($e);
                }
            });
        $this->line("Payments changed: {$updated}");

        $this->line('Support tickets sent: '.$support->sendQueued());

        try {
            $sent = $mother->aiUsage($ai->report());
            $this->line('AI usage reported: '.($sent['ok'] ? 'yes' : 'no ('.$sent['status'].')'));
        } catch (Throwable $e) {
            report($e);
        }

        if ($this->option('clients')) {
            $pushed = 0;
            User::query()
                ->where(fn ($q) => $q->where('last_seen_at', '>', now()->subDays(2))
                    ->orWhere('plan_ends_at', '>', now()->subDay())
                    ->orWhereNull('axis_synced_at'))
                ->orderBy('id')
                ->chunkById(100, function ($users) use ($clients, &$pushed) {
                    foreach ($users as $user) {
                        if ($clients->push($user)) {
                            $pushed++;
                        }
                    }
                });
            $this->line("Clients pushed: {$pushed}");
        }

        return self::SUCCESS;
    }
}
