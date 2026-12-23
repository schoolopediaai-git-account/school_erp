<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Insidedigit\ErpLicence\License;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // The licence is enforced everywhere and has no environment switch,
        // so the suite runs as an activated install with every module
        // through the package's code-only test seam. LicenseTest swaps this
        // for real verification with its own keypair (useKeysForTesting).
        License::fake();
    }
}
