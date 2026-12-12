<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (trim((string) config('farast_admin.master_admin_mobile', '')) === '') {
            config(['farast_admin.master_admin_mobile' => '09120000000']);
        }
    }
}
