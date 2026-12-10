<?php

namespace Tests\Feature;

use Tests\TestCase;

class HostingReadinessCheckTest extends TestCase
{
    public function test_hosting_check_runs_and_reports_status_rows(): void
    {
        $this->artisan('farast:hosting:check')
            ->expectsOutputToContain('PHP')
            ->expectsOutputToContain('FAIL:');
    }

    public function test_front_controller_rewrite_rules_ship_with_the_app(): void
    {
        $this->assertFileExists(public_path('.htaccess'));
        $this->assertStringContainsString('index.php', file_get_contents(public_path('.htaccess')));
        $this->assertFileExists(base_path('.htaccess'));
    }
}
