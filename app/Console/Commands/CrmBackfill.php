<?php

namespace App\Console\Commands;

use App\Models\CrmActivity;
use App\Services\Crm\Backfill;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Fills the hosts' contacts from what happened before the CRM kept them: registrations, bookings, visits, product
 * clicks and codes, poll answers, questions, chat counts and certificates of every meeting, webinar and booking
 * page that keeps contacts (App\Services\Crm\Backfill). Safe to run again: only what is new is added.
 */
#[Signature('crm:backfill {--user= : Only this account (user id)}')]
#[Description('Contacts: keep the people of past meetings, webinars and bookings, and what they did, as contacts')]
class CrmBackfill extends Command
{
    public function handle(): int
    {
        $user = $this->option('user');
        if ($user !== null && ! ctype_digit((string) $user)) {
            $this->error('--user takes a user id.');

            return self::INVALID;
        }
        $this->info('Keeping past meetings’ people as contacts…');
        $made = (new Backfill(fn (string $line) => $this->line($line)))->run($user !== null ? (int) $user : null);

        $contacts = $made['contacts'] ?? 0;
        unset($made['contacts']);
        $this->line('Contacts added: '.$contacts.'.');
        $this->line($made === []
            ? 'Activities added: none.'
            : 'Activities added: '.collect($made)->map(fn (int $n, string $kind) => (CrmActivity::KINDS[$kind] ?? $kind).' '.$n)->implode(', ').'.');

        return self::SUCCESS;
    }
}
