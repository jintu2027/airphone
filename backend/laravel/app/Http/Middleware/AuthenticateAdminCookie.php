<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Symfony\Component\HttpFoundation\Response;

final class AuthenticateAdminCookie
{
    public function handle(Request $request, Closure $next): Response
    {
        if (!str_starts_with($request->path(), 'api/admin')) {
            return $next($request);
        }

        $allowBearer = app()->environment('testing') || (bool) config('app.admin_allow_bearer_tokens', false);
        if ($request->bearerToken() !== null && !$allowBearer) {
            $request->headers->remove('Authorization');
            $request->server->remove('HTTP_AUTHORIZATION');
        }

        if ($request->bearerToken() === null) {
            $encrypted = (string) $request->cookie('airphone_admin_auth', '');
            if ($encrypted !== '') {
                try {
                    $token = Crypt::decryptString($encrypted);
                } catch (DecryptException) {
                    $token = '';
                }

                if ($token !== '') {
                    $request->headers->set('Authorization', 'Bearer '.$token);
                    $request->server->set('HTTP_AUTHORIZATION', 'Bearer '.$token);
                }
            }
        }

        return $next($request);
    }
}
