<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (! Schema::hasTable('roles') || ! Schema::hasTable('role_assignments') || ! Schema::hasTable('user_responsibilities')) {
            return;
        }

        if (! Schema::hasColumn('user_responsibilities', 'archived_at') || ! Schema::hasColumn('user_responsibilities', 'senior_slot')) {
            return;
        }

        DB::table('roles')->insertOrIgnore([
            'key' => 'senior_manager',
            'name' => 'مدیر ارشد',
            'is_system' => true,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $seniorManagerRoleId = (int) DB::table('roles')->where('key', 'senior_manager')->value('id');
        $responsibilityRoleId = (int) DB::table('roles')->where('key', 'responsibility')->value('id');
        if ($seniorManagerRoleId <= 0 || $responsibilityRoleId <= 0) {
            throw new RuntimeException('Senior responsibility designation roles could not be initialized.');
        }

        $legacySeniorRows = DB::table('user_responsibilities')
            ->where('kind', 'secondary')
            ->where('senior_slot', 1)
            ->whereNotNull('archived_at')
            ->get(['user_id', 'title', 'department_id', 'created_at']);

        foreach ($legacySeniorRows as $row) {
            // The reconciliation migration prefixes senior-slot titles before
            // creating the role assignment. Match that exact migrated record,
            // not every free-form secondary title that happens to say "مدیر ارشد".
            $title = trim((string) $row->title);
            if (! str_starts_with($title, 'مدیر ارشد')) {
                $title = 'مدیر ارشد '.$title;
            }

            $query = DB::table('role_assignments')
                ->where('user_id', (int) $row->user_id)
                ->where('role_id', $responsibilityRoleId)
                ->where('is_primary', false)
                ->whereNull('ended_at')
                ->where('title', $title)
                ->when(
                    $row->department_id === null,
                    fn ($builder) => $builder->whereNull('department_id'),
                    fn ($builder) => $builder->where('department_id', (int) $row->department_id),
                );

            if ($row->created_at !== null) {
                $query->where('created_at', $row->created_at);
            } else {
                // A missing source timestamp is ambiguous; fail closed rather
                // than promote multiple same-title responsibilities.
                $matches = (clone $query)->limit(2)->pluck('id');
                if ($matches->count() !== 1) {
                    continue;
                }
                $query->where('id', (int) $matches->first());
            }

            $query->update([
                'role_id' => $seniorManagerRoleId,
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        throw new RuntimeException(
            'Senior designation migration is intentionally irreversible; use a reviewed backup/restore procedure.'
        );
    }
};
