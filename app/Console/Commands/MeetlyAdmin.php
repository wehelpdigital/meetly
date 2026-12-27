<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Admin\AccountActionException;
use App\Services\Admin\AccountActions;
use App\Services\Admin\AdminActor;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Makes an existing account a Meetly admin (how the first admin is made), or
 * takes it back with --revoke (never the last admin). Audited like /admin.
 */
#[Signature('meetly:admin {email : The e-mail of an existing LemonJuice account} {--revoke : Take admin rights away instead}')]
#[Description('Make an account a LemonJuice admin (or revoke it with --revoke)')]
class MeetlyAdmin extends Command
{
    public function handle(AccountActions $actions): int
    {
        $email = mb_strtolower(trim((string) $this->argument('email')));
        $user = User::query()->where('email', $email)->first();
        if (! $user) {
            $this->error('No LemonJuice account uses '.$email.'. Sign up first, then run this again.');

            return self::FAILURE;
        }

        try {
            $this->info($actions->setAdmin($user, ! $this->option('revoke'), AdminActor::console()));
        } catch (AccountActionException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
