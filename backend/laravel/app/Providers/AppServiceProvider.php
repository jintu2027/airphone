<?php

namespace App\Providers;

use Airphone\RedPacketService;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Reuse Laravel's active PDO handle and avoid opening a second DB connection.
        $this->app->bind(RedPacketService::class, static function (): RedPacketService {
                        $pdo = DB::connection()->getPdo();
            $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
            $pdo->setAttribute(\PDO::ATTR_DEFAULT_FETCH_MODE, \PDO::FETCH_ASSOC);

            return new RedPacketService($pdo);
        });
    }

    public function boot(): void
    {
        RateLimiter::for('admin-login', static function (Request $request): Limit {
            $email = Str::lower(trim((string) $request->input('email')));

            return Limit::perMinute(5)->by($email.'|'.$request->ip());
        });

        RateLimiter::for('admin-mfa', static function (Request $request): Limit {
            $challenge = hash('sha256', (string) $request->input('challenge_token'));

            return Limit::perMinute(5)->by($challenge.'|'.$request->ip());
        });

        RateLimiter::for('admin-mfa-setup', static function (Request $request): Limit {
            $userId = (string) ($request->user()?->id ?? 'guest');

            return Limit::perMinute(5)->by($userId.'|'.$request->ip());
        });

        RateLimiter::for('stripe-webhook', static function (Request $request): Limit {
            return Limit::perMinute(120)->by($request->ip());
        });
    }
}
