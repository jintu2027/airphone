<?php

namespace App\\Http\\Middleware;

use Closure;
use Illuminate\\Contracts\\Encryption\\DecryptException;
use Illuminate\\Http\\Request;
use Illuminate\\Support\\Facades\\Crypt;
use Symfony\\Component\\HttpFoundation\\Response;

final class AuthenticateAdminCookie
{
    public function handle(Request $request, Closure $next): Response
    {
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
