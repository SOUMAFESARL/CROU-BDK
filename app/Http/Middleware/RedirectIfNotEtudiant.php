<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Illuminate\Support\Facades\Auth;

class RedirectIfNotEtudiant
{
    /**
     * Handle an incoming request.
     *
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     */
    public function handle(Request $request, Closure $next, $guard = 'etudiant'): Response
    {
        // ✅ CORRECTION : Rediriger si l'utilisateur N'EST PAS connecté
        if (!Auth::guard($guard)->check()) {
            // Sauvegarder l'URL demandée pour redirection après login
            session()->put('url.intended', $request->url());
            return redirect()->route('etudiant.login')->with('error', 'Veuillez vous connecter pour accéder à cette page.');
        }

        // Compte suspendu depuis Vie résidentielle › Vie étudiante (ou désactivé) : la session en cours est fermée.
        $statut = Auth::guard($guard)->user()->statut;
        if ($statut !== null && (int) $statut !== 1) {
            Auth::guard($guard)->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()->route('etudiant.login')->withErrors(['email' => 'Votre compte a été suspendu. Veuillez contacter l’administration du CROU.']);
        }


        return $next($request);
    }
}