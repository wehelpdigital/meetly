<?php

namespace App\Console\Commands;

use App\Services\Usage\StorageBoosts;
use Illuminate\Console\Command;

/**
 * Renews storage packs that end within the hour from the owner's credits
 * (auto-renew on; hourly on the scheduler). A pack that can't be renewed
 * (not enough credits, or no paid plan) simply ends: nothing is deleted.
 */
class StorageRenew extends Command
{
    protected $signature = 'storage:renew';

    protected $description = 'Renew storage packs that are ending, paid from credits';

    public function handle(StorageBoosts $boosts): int
    {
        $renewed = $boosts->renewDue();
        $this->info("Renewed {$renewed} storage ".($renewed === 1 ? 'pack' : 'packs').'.');

        return self::SUCCESS;
    }
}
