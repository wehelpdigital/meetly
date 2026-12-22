<?php

namespace Tests;

use App\Services\Meet\MeetRooms;
use App\Support\Plans;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Plans memoises DS AXIS's /site answer per process; every test starts clean.
        Plans::forget();
        // MeetRooms keeps the room owners it read (per request); ids start over in every test's fresh database
        MeetRooms::flush();

        // Accounts from before the December 2026 price list keep their old limits for two weeks; the tests run on
        // the new ones, whatever day it is (PlanNoticeTest covers the old).
        config(['plans.early_accounts.before' => null]);
    }
}
