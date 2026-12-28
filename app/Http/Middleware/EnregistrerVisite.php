<?php

namespace App\Http\Middleware;

use App\Services\Frequentation;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/** Compte les personnes présentes sur le site (graphique du journal d'activité), sans relever les pages consultées. */
class EnregistrerVisite
{
    /** Identifiant aléatoire du navigateur, sans donnée personnelle. */
    public const COOKIE = 'crou_visiteur';

    /** Une même session n'écrit en base qu'une fois par minute. */
    private const INTERVALLE = 60;

    private const ROBOTS = '~bot|crawl|spider|slurp|preview|monitor|curl|wget|python|headless~i';

    public function handle(Request $request, Closure $next): Response
    {
        if (!$this->estSuivie($request)) {
            return $next($request);
        }

        $frequentation = app(Frequentation::class);
        // Le comptage ne doit jamais empêcher l'affichage d'une page (rescue).
        // Personne déjà connectée : enregistrée avant la page, pour que le journal d'activité la compte dès son ouverture.
        $avant = rescue(function () use ($request, $frequentation) {
            if ($acteur = $this->acteur($request)) {
                $this->enregistrer($request, $frequentation, $acteur);
            }

            return $acteur;
        });

        $response = $next($request);

        rescue(function () use ($request, $response, $frequentation, $avant) {
            $acteur = $this->acteur($request);
            if ($avant && !$acteur) {
                $frequentation->deconnecter($avant);
            } elseif (!$avant && $response->getStatusCode() < 400) {
                // Visiteur, ou connexion qui vient de réussir.
                $this->enregistrer($request, $frequentation, $acteur);
            }
        });

        return $response;
    }

    private function enregistrer(Request $request, Frequentation $frequentation, ?string $acteur): void
    {
        $navigateur = $request->cookie(self::COOKIE);
        if (!is_string($navigateur) || !Str::isUuid($navigateur)) {
            $navigateur = (string) Str::uuid();
            Cookie::queue(Cookie::make(self::COOKIE, $navigateur, 60 * 24 * 365, null, null, null, true, false, 'lax'));
        }

        // Changement de personne ou d'heure : enregistré sans attendre la fin de l'intervalle.
        $cle = ($acteur ?? 'anonyme').'|'.now()->format('Y-m-d H');
        $session = $request->hasSession() ? $request->session() : null;
        [$derniereCle, $derniere] = $session?->get('visite') ?? [null, 0];
        if ($derniereCle === $cle && now()->timestamp - $derniere < self::INTERVALLE) {
            return;
        }
        $session?->put('visite', [$cle, now()->timestamp]);

        $frequentation->enregistrer($navigateur, $acteur);
    }

    private function estSuivie(Request $request): bool
    {
        $agent = (string) $request->userAgent();

        return $this->journalActif()
            && $agent !== '' && !preg_match(self::ROBOTS, $agent)
            // Page préchargée par le navigateur, pas encore consultée.
            && !$request->prefetch();
    }

    /** Configuration › Général › Journal d'activité. */
    protected function journalActif(): bool
    {
        return (bool) systemConfig('activity_log', false);
    }

    private function acteur(Request $request): ?string
    {
        $guards = match (true) {
            $request->routeIs('admin.*') => ['admin'],
            $request->routeIs('etudiants.*') => ['etudiant'],
            default => ['etudiant', 'admin'],
        };
        foreach ($guards as $guard) {
            if ($id = Auth::guard($guard)->id()) {
                return ($guard === 'admin' ? 'admin' : 'student').':'.$id;
            }
        }

        return null;
    }
}
