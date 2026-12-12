<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\AuthorizationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class GovernanceResponsibilityMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_migration_reconciles_expired_and_future_primary_assignments_before_archiving_legacy_responsibilities(): void
    {
        app(AuthorizationService::class)->syncDefaults();
        $employeeRoleId = (int) DB::table('roles')->where('key', 'employee')->value('id');
        $cases = [
            ['starts_at' => now()->subDays(5), 'expires_at' => now()->subDay()],
            ['starts_at' => now()->addDay(), 'expires_at' => null],
        ];

        $fixtures = [];
        foreach ($cases as $case) {
            $user = User::factory()->create(['role' => 'employee']);
            $assignmentId = DB::table('role_assignments')->insertGetId([
                'user_id' => $user->id,
                'role_id' => $employeeRoleId,
                'scope' => 'own',
                'assigned_by' => null,
                'is_primary' => true,
                'active_primary_user_id' => $user->id,
                'title' => 'مسئولیت قبلی',
                'starts_at' => $case['starts_at'],
                'expires_at' => $case['expires_at'],
                'ended_at' => null,
                'created_at' => now()->subDays(10),
                'updated_at' => now(),
            ]);
            $legacyId = DB::table('user_responsibilities')->insertGetId([
                'user_id' => $user->id,
                'kind' => 'primary',
                'title' => 'مسئولیت قدیمی',
                'department_id' => null,
                'senior_slot' => false,
                'assigned_by' => null,
                'created_at' => now()->subDays(10),
                'updated_at' => now(),
            ]);
            $fixtures[] = [
                'user' => $user,
                'assignmentId' => $assignmentId,
                'legacyId' => $legacyId,
                'expired' => $case['expires_at'] !== null,
            ];
        }

        $migration = require database_path('migrations/2026_12_12_000008_reconcile_governance_responsibility_records.php');
        $migration->up();

        foreach ($fixtures as $fixture) {
            $old = DB::table('role_assignments')->where('id', $fixture['assignmentId'])->first();
            $this->assertFalse((bool) $old->is_primary);
            $this->assertNull($old->active_primary_user_id);
            $newPrimary = DB::table('role_assignments')
                ->where('user_id', $fixture['user']->id)
                ->where('is_primary', true)
                ->whereNull('ended_at')
                ->where(fn ($query) => $query->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
                ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
                ->first();
            $this->assertNotNull($newPrimary);
            $this->assertSame($employeeRoleId, (int) $newPrimary->role_id);
            $this->assertNotNull(DB::table('user_responsibilities')->where('id', $fixture['legacyId'])->value('archived_at'));

            if ($fixture['expired']) {
                $this->assertNotNull($old->ended_at);
            } else {
                $this->assertNull($old->ended_at);
            }
        }
    }

    public function test_migration_nulls_orphaned_legacy_secondary_department_reference(): void
    {
        app(AuthorizationService::class)->syncDefaults();
        $user = User::factory()->create(['role' => 'employee']);
        $orphanDepartmentId = ((int) DB::table('departments')->max('id')) + 1000;

        $legacyId = DB::table('user_responsibilities')->insertGetId([
            'user_id' => $user->id,
            'kind' => 'secondary',
            'title' => 'هماهنگ‌کننده قدیمی',
            'department_id' => $orphanDepartmentId,
            'senior_slot' => null,
            'assigned_by' => null,
            'created_at' => now()->subDay(),
            'updated_at' => now()->subDay(),
        ]);

        $migration = require database_path('migrations/2026_12_12_000008_reconcile_governance_responsibility_records.php');
        $migration->up();

        $assignment = DB::table('role_assignments')
            ->where('user_id', $user->id)
            ->where('title', 'هماهنگ‌کننده قدیمی')
            ->where('is_primary', false)
            ->first();

        $this->assertNotNull($assignment);
        $this->assertNull($assignment->department_id);
        $this->assertNotNull(DB::table('user_responsibilities')->where('id', $legacyId)->value('archived_at'));
    }

}
