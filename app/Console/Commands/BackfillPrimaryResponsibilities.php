<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class BackfillPrimaryResponsibilities extends Command
{
    protected $signature = 'farast:backfill-primary-responsibilities {--apply : Persist the reviewed backfill plan}';

    protected $description = 'Conservatively backfill missing primary responsibilities without changing legacy roles or managed access.';

    public function handle(): int
    {
        if (! Schema::hasTable('roles') || ! Schema::hasTable('role_assignments')) {
            $this->error('Access-control schema is not available. Run migrations first.');

            return self::FAILURE;
        }

        $apply = (bool) $this->option('apply');
        $counts = ['eligible' => 0, 'applied' => 0, 'skipped' => 0];

        User::query()->orderBy('id')->chunkById(200, function ($users) use ($apply, &$counts): void {
            foreach ($users as $user) {
                $plan = $this->planFor($user);
                if ($plan === null) {
                    $counts['skipped']++;
                    continue;
                }

                $counts['eligible']++;
                if (! $apply) {
                    $this->line(sprintf(
                        'Would assign user #%d: %s (%s, %s)',
                        $user->id,
                        $plan['title'],
                        $plan['role_key'],
                        $plan['scope']
                    ));
                    continue;
                }

                if ($this->applyPlan($user, $plan)) {
                    $counts['applied']++;
                } else {
                    $counts['skipped']++;
                }
            }
        });

        $this->newLine();
        $this->info(($apply ? 'Applied' : 'Dry-run') . ' primary-responsibility backfill.');
        $this->table(['Eligible', 'Applied', 'Skipped'], [[
            $counts['eligible'],
            $counts['applied'],
            $counts['skipped'],
        ]]);
        if (! $apply) {
            $this->comment('No data was changed. Re-run with --apply only after reviewing this plan.');
        }

        return self::SUCCESS;
    }

    private function planFor(User $user): ?array
    {
        // The master administrator is a protected system identity. Keep its
        // legacy global authorization path rather than creating a scoped assignment.
        if ($user->isAdmin() || $user->role === User::ROLE_ADMIN) {
            // Non-canonical legacy admin labels fail closed and require reviewed reassignment.
            return null;
        }

        $primaryRows = DB::table('role_assignments')
            ->where('user_id', $user->id)
            ->where('is_primary', true)
            ->whereNull('ended_at')
            ->get(['id', 'starts_at', 'expires_at']);
        $hasCurrentPrimary = $primaryRows->contains(function (object $assignment): bool {
            $started = $assignment->starts_at === null || \Illuminate\Support\Carbon::parse($assignment->starts_at)->lte(now());
            $notExpired = $assignment->expires_at === null || \Illuminate\Support\Carbon::parse($assignment->expires_at)->gt(now());
            return $started && $notExpired;
        });
        if ($hasCurrentPrimary) {
            return null;
        }
        $stalePrimaryIds = $primaryRows->pluck('id')->map(fn ($id) => (int) $id)->all();

        $existingAssignment = DB::table('role_assignments')
            ->join('roles', 'roles.id', '=', 'role_assignments.role_id')
            ->where('role_assignments.user_id', $user->id)
            ->where('roles.is_active', true)
            ->whereNotIn('roles.key', ['responsibility', 'unassigned'])
            ->whereNull('role_assignments.ended_at')
            ->where(fn ($query) => $query->whereNull('role_assignments.starts_at')->orWhere('role_assignments.starts_at', '<=', now()))
            ->where(fn ($query) => $query->whereNull('role_assignments.expires_at')->orWhere('role_assignments.expires_at', '>', now()))
            ->orderBy('role_assignments.id')
            ->select('role_assignments.id', 'role_assignments.title', 'role_assignments.role_id', 'role_assignments.scope', 'role_assignments.organization_id', 'role_assignments.team_id', 'roles.key as role_key')
            ->first();

        if ($existingAssignment) {
            return [
                'promote_assignment_id' => (int) $existingAssignment->id,
                'stale_primary_ids' => $stalePrimaryIds,
                'role_id' => (int) $existingAssignment->role_id,
                'role_key' => (string) $existingAssignment->role_key,
                'scope' => (string) $existingAssignment->scope,
                'organization_id' => $existingAssignment->organization_id === null ? null : (int) $existingAssignment->organization_id,
                'team_ids' => $existingAssignment->team_id === null ? [] : [(int) $existingAssignment->team_id],
                'title' => $existingAssignment->title ?: (string) $existingAssignment->role_key,
            ];
        }

        if ($user->access_control_managed) {
            $unassignedRole = DB::table('roles')->where('key', 'unassigned')->where('is_active', true)->first();
            if (! $unassignedRole) {
                return null;
            }

            return [
                'promote_assignment_id' => null,
                'stale_primary_ids' => $stalePrimaryIds,
                'role_id' => (int) $unassignedRole->id,
                'role_key' => 'unassigned',
                'scope' => 'own',
                'organization_id' => null,
                'team_ids' => [],
                'title' => 'نیازمند تعیین مسئولیت',
            ];
        }

        $role = DB::table('roles')->where('key', $user->role)->where('is_active', true)->first();
        if (! $role) {
            return null;
        }

        $scope = 'own';
        $organizationId = null;
        $teamIds = collect();

        if ($user->role === User::ROLE_ORGANIZATION_MANAGER && $user->organization_id) {
            $scope = 'organization';
            $organizationId = (int) $user->organization_id;
        } elseif ($user->role === User::ROLE_TEAM_SUPERVISOR) {
            $teamIds = DB::table('teams')->where('supervisor_id', $user->id)
                ->whereNotNull('organization_id')->pluck('id');
            if (Schema::hasTable('team_user')) {
                $teamIds = $teamIds->merge(
                    DB::table('team_user')
                        ->join('teams', 'teams.id', '=', 'team_user.team_id')
                        ->where('team_user.user_id', $user->id)
                        ->whereIn('team_user.team_role', ['manager', 'owner', 'supervisor'])
                        ->whereNotNull('teams.organization_id')
                        ->pluck('team_user.team_id')
                );
            }
            $teamIds = $teamIds->map(fn ($id) => (int) $id)->unique()->values();
            // Do not invent an organization scope for supervisors without an organization-backed team.
            if ($teamIds->isEmpty()) {
                return null;
            }
            $scope = 'team';
            $organizationId = (int) DB::table('teams')->where('id', $teamIds->first())->value('organization_id');
        }

        return [
            'promote_assignment_id' => null,
            'stale_primary_ids' => $stalePrimaryIds,
            'role_id' => (int) $role->id,
            'role_key' => (string) $user->role,
            'scope' => $scope,
            'organization_id' => $organizationId,
            'team_ids' => $teamIds->all(),
            'title' => match ($user->role) {
                User::ROLE_ORGANIZATION_MANAGER => 'مدیر سازمان',
                User::ROLE_TEAM_SUPERVISOR => 'سرپرست تیم',
                User::ROLE_EMPLOYEE => 'کارشناس اجرایی',
                User::ROLE_OBSERVER => 'ناظر',
                User::ROLE_GUEST => 'مهمان',
                default => 'مشتری عادی',
            },
        ];
    }

    private function applyPlan(User $user, array $plan): bool
    {
        return DB::transaction(function () use ($user, $plan): bool {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();

            $now = now();
            $hasCurrentPrimary = DB::table('role_assignments')
                ->where('user_id', $user->id)
                ->where('is_primary', true)
                ->whereNull('ended_at')
                ->where(fn ($query) => $query->whereNull('starts_at')->orWhere('starts_at', '<=', $now))
                ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', $now))
                ->exists();
            if ($hasCurrentPrimary) {
                return false;
            }

            foreach ($plan['stale_primary_ids'] ?? [] as $staleId) {
                $stale = DB::table('role_assignments')->where('id', $staleId)->where('user_id', $user->id)->whereNull('ended_at')->first();
                if (! $stale) {
                    continue;
                }
                $expired = $stale->expires_at !== null && \Illuminate\Support\Carbon::parse($stale->expires_at)->lte($now);
                DB::table('role_assignments')->where('id', $staleId)->update([
                    'is_primary' => false,
                    'active_primary_user_id' => null,
                    'ended_at' => $expired ? $stale->expires_at : null,
                    'updated_at' => $now,
                ]);
            }
            if ($plan['promote_assignment_id'] !== null) {
                $updated = DB::table('role_assignments')
                    ->where('id', $plan['promote_assignment_id'])
                    ->where('user_id', $user->id)
                    ->where('is_primary', false)
                    ->whereNull('ended_at')
                    ->update([
                        'is_primary' => true,
                        'active_primary_user_id' => $user->id,
                        'updated_at' => $now,
                    ]);

                if ($updated !== 1) {
                    return false;
                }
            } else {
                $freshManaged = (bool) $user->fresh()->access_control_managed;
                if (($plan['role_key'] === 'unassigned') !== $freshManaged) {
                    return false;
                }

                DB::table('role_assignments')->insert([
                    'user_id' => $user->id,
                    'role_id' => $plan['role_id'],
                    'scope' => $plan['scope'],
                    'organization_id' => $plan['organization_id'],
                    'team_id' => $plan['team_ids'][0] ?? null,
                    'assigned_by' => null,
                    'starts_at' => $now,
                    'is_primary' => true,
                    'active_primary_user_id' => $user->id,
                    'title' => $plan['title'],
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                foreach (array_slice($plan['team_ids'], 1) as $teamId) {
                    $teamOrganizationId = DB::table('teams')->where('id', $teamId)->value('organization_id');
                    DB::table('role_assignments')->insert([
                        'user_id' => $user->id,
                        'role_id' => $plan['role_id'],
                        'scope' => 'team',
                        'organization_id' => $teamOrganizationId,
                        'team_id' => $teamId,
                        'assigned_by' => null,
                        'starts_at' => $now,
                        'is_primary' => false,
                        'active_primary_user_id' => null,
                        'title' => $plan['title'] . ' · تیم',
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                }
            }

            if (Schema::hasTable('access_audit_logs')) {
                DB::table('access_audit_logs')->insert([
                    'actor_id' => null,
                    'subject_id' => $user->id,
                    'event' => $plan['promote_assignment_id'] !== null
                        ? 'responsibility.primary.promoted_during_backfill'
                        : 'responsibility.primary.backfilled',
                    'subject_type' => 'user',
                    'subject_record_id' => $user->id,
                    'context' => json_encode([
                        'role_key' => $plan['role_key'],
                        'scope' => $plan['scope'],
                        'team_ids' => $plan['team_ids'],
                    ], JSON_UNESCAPED_UNICODE),
                    'created_at' => $now,
                ]);
            }

            return true;
        }, 3);
    }
}
