<?php

use App\\Services\\AuthorizationService;
use Illuminate\\Database\\Migrations\\Migration;

return new class extends Migration
{
    public function up(): void
    {
        // Register newly introduced permission keys on existing installations.
        // syncDefaults is additive and does not grant marketing.manage to any
        // default staff role.
        app(AuthorizationService::class)->syncDefaults();
    }

    public function down(): void
    {
        // Keep permission rows and role mappings intact during rollback.
    }
};
