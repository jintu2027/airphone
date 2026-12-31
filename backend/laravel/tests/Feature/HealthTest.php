<?php

namespace Tests\\Feature;

use Tests\\TestCase;

class HealthTest extends TestCase
{
    public function test_api_health_endpoint_returns_laravel_service_status(): void
    {
        $this->getJson('/api/health')
            ->assertOk()
            ->assertJsonPath('service', 'airphone-api')
            ->assertJsonPath('framework', 'laravel-12')
            ->assertJsonPath('status', 'ok');
    }
}
