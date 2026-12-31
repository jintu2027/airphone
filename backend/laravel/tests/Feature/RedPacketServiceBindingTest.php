<?php

namespace Tests\\Feature;

use Airphone\\RedPacketService;
use Illuminate\\Support\\Facades\\DB;
use Tests\\TestCase;

class RedPacketServiceBindingTest extends TestCase
{
    public function test_domain_service_uses_the_active_laravel_database_connection(): void
    {
        $service = $this->app->make(RedPacketService::class);

        $this->assertInstanceOf(RedPacketService::class, $service);
        $this->assertSame(DB::connection()->getPdo(), $this->readServicePdo($service));
    }

    private function readServicePdo(RedPacketService $service): \\PDO
    {
        $property = new \\ReflectionProperty($service, 'db');
        return $property->getValue($service);
    }
}
