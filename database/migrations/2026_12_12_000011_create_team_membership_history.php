<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('team_membership_history', function (Blueprint $table): void {
            $table->id();
            // Historical identifiers intentionally have no cascading foreign keys.
            $table->unsignedBigInteger('source_membership_id')->unique();
            $table->unsignedBigInteger('team_id')->index();
            $table->unsignedBigInteger('user_id')->index();
            $table->string('team_role', 40);
            $table->timestamp('joined_at')->nullable();
            $table->timestamp('left_at');
            $table->unsignedBigInteger('ended_by')->nullable()->index();
            $table->string('reason', 80);
            $table->timestamps();
            $table->index(['user_id', 'left_at'], 'team_membership_history_user_left_idx');
            $table->index(['team_id', 'left_at'], 'team_membership_history_team_left_idx');
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('team_membership_history') && DB::table('team_membership_history')->exists()) {
            throw new RuntimeException('team_membership_history_exists_rollback_refused');
        }

        Schema::dropIfExists('team_membership_history');
    }
};
