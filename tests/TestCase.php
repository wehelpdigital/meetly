<?php

namespace Tests;

use App\Support\Plans;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Plans memoises DS AXIS's /site answer per process; every test starts clean.
        Plans::forget();
    }
}
