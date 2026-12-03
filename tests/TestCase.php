<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Http;

abstract class TestCase extends BaseTestCase
{
    /**
     * Safaricom/Africa's Talking calls must always be explicitly faked —
     * a test that forgets to fake one must fail loudly instead of
     * silently reaching the real sandbox (or worse, production) API.
     */
    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
    }
}
