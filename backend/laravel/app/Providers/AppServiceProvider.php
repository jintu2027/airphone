<?php

namespace App\Providers;

use Airphone\RedPacketService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Reuse Laravel's active PDO handle and avoid opening a second DB connection.
        $this->app->bind(RedPacketService::class, static function (): RedPacketService {
            return new RedPacketService(DB::connection()->getPdo());
        });
    }

    public function boot(): void
    {
        //
    }
}
