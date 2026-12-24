<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** En-têtes de protection des pages web (l'API mobile n'est pas modifiée). */
class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        if ($request->is('api', 'api/*')) {
            return $response;
        }

        $entetes = [
            // Les aperçus PDF s'affichent dans une fenêtre de la même origine.
            'X-Frame-Options' => 'SAMEORIGIN',
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
        ];
        if ($request->secure()) {
            $entetes['Strict-Transport-Security'] = 'max-age=31536000';
        }
        foreach ($entetes as $nom => $valeur) {
            if (! $response->headers->has($nom)) {
                $response->headers->set($nom, $valeur);
            }
        }

        return $response;
    }
}
