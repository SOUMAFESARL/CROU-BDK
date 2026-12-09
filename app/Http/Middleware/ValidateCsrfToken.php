<?php

namespace App\Http\Middleware;

use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken as Middleware;

/**
 * Vérification CSRF des actions sensibles. Le groupe « web » n'utilise pas EncryptCookies : le cookie XSRF-TOKEN
 * (renvoyé par Inertia dans X-XSRF-TOKEN) est donc en clair. Laravel ne lit que sa forme chiffrée et
 * refusait toutes ces actions envoyées depuis les pages React (419 « CSRF token mismatch »).
 */
class ValidateCsrfToken extends Middleware
{
    protected function getTokenFromRequest($request)
    {
        $token = $request->input('_token') ?: $request->header('X-CSRF-TOKEN');

        if (! $token && $header = $request->header('X-XSRF-TOKEN')) {
            try {
                $token = CookieValuePrefix::remove($this->encrypter->decrypt($header, static::serialized()));
            } catch (DecryptException) {
                $token = $header;
            }
        }

        return $token;
    }
}
