<?php

namespace App\Http\Middleware;

use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;

/**
 * Vérifie le jeton de session (`_token` ou en-tête `X-CSRF-TOKEN`) sur tous les envois des espaces web.
 * L'API mobile s'authentifie par jeton Bearer : elle n'est pas concernée.
 */
class VerifyCsrfToken extends ValidateCsrfToken
{
    protected $except = ['api/*'];

    /** Pages et formulaires transmettent déjà le jeton : aucun cookie XSRF-TOKEN n'est émis. */
    protected $addHttpCookie = false;
}
