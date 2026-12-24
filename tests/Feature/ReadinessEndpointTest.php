<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ReadinessEndpointTest extends TestCase
{
    use RefreshDatabase;

    public function test_readiness_probe_reports_ready_on_a_migrated_database(): void
    {
        $response = $this->getJson(route('readiness'))
            ->assertOk()
            ->assertExactJson(['status' => 'ready']);

        // Laravel/Symfony normalizes the header (max-age=0, no-store, private);
        // the contract is that the response is never cacheable.
        $cacheControl = (string) $response->headers->get('Cache-Control');
        $this->assertStringContainsString('no-store', $cacheControl);
        $this->assertStringContainsString('max-age=0', $cacheControl);
    }
}
