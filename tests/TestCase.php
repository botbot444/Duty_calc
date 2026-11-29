<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Http;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Tests never reach a real service (live exchange rates, the AI). A test that wants a
        // response sets it up with Http::fake(); anything else fails like a network error.
        Http::preventStrayRequests();
    }
}
