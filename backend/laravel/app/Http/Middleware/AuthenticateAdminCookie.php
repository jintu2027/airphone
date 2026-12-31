<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Symfony\Component\HttpFoundation\Response;

final class AuthenticateAdminCookie
{
    public function handle(Request $request, Closure $next): Response
    {
        $allowBearer = app()->environment('testing') || (bool) config('app.admin_allow_bearer_tokens', false);
        if ($request->bearerToken() !== null && !$allowBearer) {
            $request->headers->remove('Authorization');
            $request->server->remove('HTTP_AUTHORIZATION');
        }

        if ($request->bearerToken() === null) {
            $encrypted = (string) $request->cookie('airphone_admin_auth', '');
            if ($encrypted === '') {
                foreach (explode(';', (string) $request->headers->get('Cookie', '')) as $part) {
                    [$name, $value] = array_pad(explode('=', trim($part), 2), 2, '');
                    if ($name === 'airphone_admin_auth') {
                        $encrypted = trim(rawurldecode($value), '"');
                        break;
                    }
                }
            }

            if ($encrypted !== '') {
                try {
                    $token = Crypt::decryptString($encrypted);
                } catch (DecryptException) {
                    // EncryptCookies may already have decrypted the cookie before this middleware.
                    $token = preg_match('/^[0-9]+\|[A-Za-z0-9]+$/', $encrypted) ? $encrypted : '';
                }

                if ($token !== '') {
                    $request->headers->set('Authorization', 'Bearer '.$token);
                    $request->server->set('HTTP_AUTHORIZATION', 'Bearer '.$token);
                }
            }
        }

        Auth::shouldUse('sanctum');
        $guard = Auth::guard('sanctum');
        $guard->setRequest($request);
        $guard->forgetUser();
        $user = $guard->user();
        abort_unless($user, 401, 'Unauthenticated.');
        $request->setUserResolver(static fn () => $user);

        return $next($request);
    }
}
