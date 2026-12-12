<?php

namespace Tests;

use App\Models\User;
use Illuminate\Support\Facades\DB;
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

    protected function supportAgent(array $attributes = []): User
    {
        app(\\App\\Services\\AuthorizationService::class)->syncDefaults();

        $root = $this->mainAdmin();
        $agent = User::factory()->create(array_merge($attributes, [
            'role' => $attributes['role'] ?? User::ROLE_EMPLOYEE,
            'is_blocked' => false,
        ]));

        $permission = \\App\\Models\\Permission::firstOrCreate(
            ['key' => 'support.manage'],
            ['label' => 'Support management', 'group' => 'support'],
        );
        $roleKey = 'support_operator_test_'.$agent->id;
        DB::table('roles')->insert([
            'key' => $roleKey,
            'name' => 'Support operator test '.$agent->id,
            'is_system' => false,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        \\App\\Models\\RolePermission::firstOrCreate([
            'role' => $roleKey,
            'permission_id' => $permission->id,
        ]);

        app(\\App\\Services\\AuthorizationService::class)->assignRole(
            $root,
            $agent,
            $roleKey,
            'global',
        );

        return $agent->fresh();
    }

    protected function mainAdmin(array $attributes = []): User
    {
        $mobile = trim((string) config('farast_admin.master_admin_mobile', ''));
        if ($mobile === '') {
            $mobile = '09120000000';
            config(['farast_admin.master_admin_mobile' => $mobile]);
        }

        $admin = User::query()->where('mobile', $mobile)->first();
        if (! $admin) {
            $admin = User::factory()->create(array_merge($attributes, [
                'mobile' => $mobile,
                'role' => User::ROLE_ADMIN,
                'is_verified' => true,
                'is_blocked' => false,
            ]));
        } else {
            $admin->forceFill(array_merge($attributes, [
                'mobile' => $mobile,
                'role' => User::ROLE_ADMIN,
                'is_verified' => true,
                'is_blocked' => false,
            ]))->save();
        }

        return $admin->fresh();
    }
}
