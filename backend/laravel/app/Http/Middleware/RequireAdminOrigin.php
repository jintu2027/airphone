<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class RequireAdminOrigin
{
    public function handle(Request $request, Closure $next): Response
    {
        if (in_array($request->method(), ['GET', 'HEAD', 'OPTIONS'], true)) {
            return $next($request);
        }

        $origin = $request->headers->get('Origin');
        if (!$origin) {
            $referer = $request->headers->get('Referer');
            if ($referer) {
                $parts = parse_url($referer);
                if (is_array($parts) && isset($parts['scheme'], $parts['host'])) {
                    $origin = $parts['scheme'].'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '');
                }
            }
        }

        if (!$origin && !app()->environment('production')) {
            return $next($request);
        }

        abort_unless($origin, 403, 'Admin request origin is required.');

        $allowed = array_filter(array_merge(
            [(string) config('app.url')],
            array_map('trim', explode(',', (string) config('app.admin_allowed_origins', ''))),
        ));
        $normalize = static function (string $value): ?string {
            $parts = parse_url($value);
            if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
                return null;
            }
            $normalized = strtolower($parts['scheme'].'://'.$parts['host']);
            if (isset($parts['port'])) {
                $normalized .= ':'.$parts['port'];
            }
            return $normalized;
        };
        $requestOrigin = $normalize($origin);
        $allowedOrigins = array_filter(array_map($normalize, $allowed));

        abort_unless($requestOrigin !== null && in_array($requestOrigin, $allowedOrigins, true), 403, 'Admin request origin is not allowed.');

        return $next($request);
    }
}
