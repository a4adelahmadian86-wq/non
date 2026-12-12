<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (! Schema::hasTable('user_responsibilities') || ! Schema::hasTable('role_assignments') || ! Schema::hasTable('roles')) {
            return;
        }

        if (! Schema::hasColumn('user_responsibilities', 'archived_at')) {
            Schema::table('user_responsibilities', function (Blueprint $table): void {
                $table->timestamp('archived_at')->nullable()->index();
            });
        }

        DB::table('roles')->insertOrIgnore([[
            'key' => 'responsibility',
            'name' => 'مسئولیت فرعی بدون مجوز مستقل',
            'is_system' => true,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]]);

        $responsibilityRoleId = (int) DB::table('roles')->where('key', 'responsibility')->value('id');
        if ($responsibilityRoleId <= 0) {
            throw new RuntimeException('The non-authorizing responsibility role could not be initialized.');
        }

        DB::transaction(function () use ($responsibilityRoleId): void {
            $rows = DB::table('user_responsibilities')->whereNull('archived_at')->orderByRaw("CASE WHEN kind = 'primary' THEN 0 ELSE 1 END")->orderBy('id')->get();
            foreach ($rows as $row) {
                $user = DB::table('users')->where('id', $row->user_id)->first();
                if (! $user || in_array((string) $user->role, ['admin', 'user'], true)) {
                    DB::table('user_responsibilities')->where('id', $row->id)->update(['archived_at' => now()]);
                    continue;
                }

                $roleKey = DB::table('roles')->where('key', (string) $user->role)->where('is_active', true)->value('key');
                $roleKey = $roleKey ?: 'unassigned';
                $roleId = (int) DB::table('roles')->where('key', $roleKey)->value('id');
                if ($roleId <= 0) {
                    DB::table('user_responsibilities')->where('id', $row->id)->update(['archived_at' => now()]);
                    continue;
                }

                $primary = DB::table('role_assignments')
                    ->where('user_id', $row->user_id)
                    ->where('is_primary', true)
                    ->whereNull('ended_at')
                    ->first();

                $departmentId = $row->department_id !== null && DB::table('departments')->where('id', $row->department_id)->exists() ? (int) $row->department_id : null;
                $title = trim((string) $row->title);
                if ((int) ($row->senior_slot ?? 0) === 1 && ! str_starts_with($title, 'مدیر ارشد')) {
                    $title = 'مدیر ارشد '.$title;
                }

                if ($row->kind === 'primary') {
                    if (! $primary) {
                        $scope = 'own';
                        $organizationId = null;
                        $teamId = null;
                        if ($roleKey === 'organization_manager' && $user->organization_id !== null) {
                            $scope = 'organization';
                            $organizationId = (int) $user->organization_id;
                        } elseif ($roleKey === 'team_supervisor') {
                            $team = DB::table('teams')->where('supervisor_id', $row->user_id)->orderBy('id')->first();
                            if ($team) {
                                $scope = 'team';
                                $organizationId = (int) $team->organization_id;
                                $teamId = (int) $team->id;
                            }
                        }

                        DB::table('role_assignments')->insert([
                            'user_id' => $row->user_id,
                            'role_id' => $roleId,
                            'scope' => $scope,
                            'organization_id' => $organizationId,
                            'team_id' => $teamId,
                            'assigned_by' => $row->assigned_by,
                            'starts_at' => $row->created_at ?: now(),
                            'expires_at' => null,
                            'is_primary' => true,
                            'active_primary_user_id' => $row->user_id,
                            'title' => $title,
                            'department_id' => $departmentId,
                            'ended_at' => null,
                            'created_at' => $row->created_at ?: now(),
                            'updated_at' => now(),
                        ]);
                    } elseif (blank($primary->title)) {
                        DB::table('role_assignments')->where('id', $primary->id)->update([
                            'title' => $title,
                            'department_id' => $primary->department_id ?: $departmentId,
                            'updated_at' => now(),
                        ]);
                    }
                } elseif ($row->kind === 'secondary') {
                    $scope = $primary->scope ?? 'own';
                    $organizationId = $primary->organization_id ?? null;
                    $teamId = $primary->team_id ?? null;
                    $duplicate = DB::table('role_assignments')
                        ->where('user_id', $row->user_id)
                        ->where('is_primary', false)
                        ->whereNull('ended_at')
                        ->where('title', $title)
                        ->when($row->department_id === null, fn ($query) => $query->whereNull('department_id'), fn ($query) => $query->where('department_id', $departmentId))
                        ->exists();

                    if (! $duplicate) {
                        DB::table('role_assignments')->insert([
                            'user_id' => $row->user_id,
                            'role_id' => $responsibilityRoleId,
                            'scope' => $scope,
                            'organization_id' => $organizationId,
                            'team_id' => $teamId,
                            'assigned_by' => $row->assigned_by,
                            'starts_at' => $row->created_at ?: now(),
                            'expires_at' => null,
                            'is_primary' => false,
                            'active_primary_user_id' => null,
                            'title' => $title,
                            'department_id' => $row->department_id,
                            'ended_at' => null,
                            'created_at' => $row->created_at ?: now(),
                            'updated_at' => now(),
                        ]);
                    }
                }

                DB::table('user_responsibilities')->where('id', $row->id)->update(['archived_at' => now()]);
            }
        }, 3);
    }

    public function down(): void
    {
        // Legacy responsibility rows and the canonical assignments are retained.
        // Reversing this data migration automatically could duplicate or reactivate
        // responsibilities that were subsequently edited or ended.
    }
};
