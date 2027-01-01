<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.key' => random_bytes(32),
            'donations.methods' => ['card' => 'fake', 'paypal' => 'fake', 'satispay' => null],
            'donations.crm' => 'fake',
        ]);
    }

    /** @return array<string, mixed> */
    protected function donationData(array $override = []): array
    {
        return array_replace_recursive([
            'amount' => 2500,
            'frequency' => 'once',
            'method' => 'card',
            'donor' => ['first_name' => 'Ada', 'last_name' => 'Rossi', 'email' => 'ada@example.org'],
            'consents' => ['privacy' => true],
        ], $override);
    }
}
