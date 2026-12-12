<?php

namespace Tests;

use App\Models\User;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (trim((string) config('farast_admin.master_admin_mobile', '')) === '') {
            config(['farast_admin.master_admin_mobile' => '09120000000']);
        }

        // Only the default test sentinel is auto-bound; explicit identity tests remain strict.
        // Test fixtures that create the first legacy "admin" account should
        // bind that fixture to the single configured root identity. Tests
        // covering noncanonical admins set an explicit, different root mobile.
        User::creating(static function (User $user): void {
            $configuredMobile = trim((string) config('farast_admin.master_admin_mobile', ''));
            if (
                app()->environment('testing')
                && $user->role === User::ROLE_ADMIN
                && $configuredMobile === '09120000000'
                && ! User::query()->where('mobile', $configuredMobile)->exists()
                && trim((string) $user->mobile) !== ''
            ) {
                config(['farast_admin.master_admin_mobile' => trim((string) $user->mobile)]);
            }
        });
    }
}
