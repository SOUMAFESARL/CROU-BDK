<?php

namespace App\Http\Middleware;

use App\Models\ActivityLog;
use App\Models\Etudiant;
use App\Services\ActivityJournal;
use App\Support\ModificationsRequete;
use App\Support\UserFacingErrors;
use Closure;
use Illuminate\Contracts\Support\MessageProvider;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Support\ViewErrorBag;
use Symfony\Component\HttpFoundation\Response;

/** Enregistre dans le journal d'activité les opérations, exports et impressions, réussis ou échoués (App\Services\ActivityJournal). */
class LogUserActivity
{
    private const TRACKED_METHODS = ['POST', 'PUT', 'PATCH', 'DELETE'];

    /** Clés de session par lesquelles un contrôleur renvoie une erreur avec une redirection. */
    private const ERREURS_FLASH = ['errors', 'error', 'status_error'];

    /** Routes de l'administration et de l'espace étudiant accessibles sans être connecté. */
    private const SANS_CONNEXION = ['admin.post.login', 'admin.two-factor.verify', 'admin.logout', 'etudiants.logout'];

    public function handle(Request $request, Closure $next): Response
    {
        if (!$this->estSuivie($request)) {
            return $next($request);
        }

        $modifications = app(ModificationsRequete::class);
        $actor = $entree = null;

        if ($this->journalActif()) {
            $actor = $this->resolveActor($request);
            // Avant le contrôleur : un élément supprimé n'a plus de nom ensuite.
            $entree = rescue(fn () => app(ActivityJournal::class)->preparer($request));
            $modifications->demarrer();
        }

        try {
            $response = $next($request);
        } finally {
            $modifications->arreter();
        }

        // Trop de tentatives : non enregistré, pour qu'un envoi en boucle ne remplisse pas le journal.
        if (!$entree || $response->getStatusCode() === 429) {
            return $response;
        }

        // Une connexion réussie rend l'acteur disponible seulement après le contrôleur.
        $actor ??= $this->resolveActor($request);

        try {
            [$success, $erreur] = $this->resultat($request, $response, $actor);
            $journal = app(ActivityJournal::class);
            $operation = $journal->terminer($entree, $modifications, $success);

            ActivityLog::create([
                'actor_type' => $actor['type'] ?? 'anonymous',
                'actor_id' => $actor['id'] ?? null,
                'actor_name' => $actor['name'] ?? null,
                'action' => $operation['action'],
                'description' => $operation['description'],
                'method' => $request->method(),
                'route_name' => $request->route()?->getName(),
                'controller_action' => $request->route()?->getActionName(),
                'url' => $request->fullUrl(),
                'ip_address' => $request->ip(),
                'user_agent' => mb_substr((string) $request->userAgent(), 0, 1000),
                'status_code' => $response->getStatusCode(),
                'success' => $success,
                'context' => array_filter([
                    'route_parameters' => $journal->parametres($request),
                    'objet' => $operation['objet'],
                    'champs' => $operation['champs'],
                    'erreur' => $erreur,
                ]),
            ]);
        } catch (\Throwable $exception) {
            report($exception);
        }

        return $response;
    }

    /** Opérations de modification, plus les exports et impressions (requêtes GET décrites dans config/activity_journal.php). */
    private function estSuivie(Request $request): bool
    {
        if (in_array($request->method(), self::TRACKED_METHODS, true)) {
            return true;
        }

        return $request->isMethod('GET')
            && ActivityJournal::estTelechargement($request->route()?->getName(), $request->route()?->uri());
    }

    /** Configuration › Général › Journal d'activité. */
    protected function journalActif(): bool
    {
        return (bool) systemConfig('activity_log', false);
    }

    /**
     * Un formulaire refusé répond souvent par une redirection (302/303) : l'échec se lit alors dans la session.
     *
     * @return array{0: bool, 1: ?string} réussite, message d'erreur montré à l'utilisateur
     */
    private function resultat(Request $request, Response $response, ?array $actor): array
    {
        $status = $response->getStatusCode();

        if ($response instanceof JsonResponse) {
            $data = $response->getData(true);
            if ($status >= 400 || (is_array($data) && ($data['success'] ?? true) === false)) {
                return [false, $this->message($data['message'] ?? null) ?? UserFacingErrors::messageForStatus($status)];
            }

            return [true, null];
        }

        if ($status >= 400) {
            return [false, UserFacingErrors::messageForStatus($status)];
        }

        if ($request->hasSession()) {
            foreach (array_intersect(self::ERREURS_FLASH, (array) $request->session()->get('_flash.new', [])) as $cle) {
                return [false, $this->message($request->session()->get($cle))];
            }
        }

        // Session expirée : redirection vers la page de connexion, rien n'a été fait.
        if (!$actor && $response->isRedirection() && $request->routeIs('admin.*', 'etudiants.*') && !$request->routeIs(...self::SANS_CONNEXION)) {
            return [false, UserFacingErrors::messageForStatus(401)];
        }

        return [true, null];
    }

    /** Premier message d'une erreur : texte, tableau ou sac d'erreurs de validation. */
    private function message(mixed $erreur): ?string
    {
        $messages = match (true) {
            $erreur instanceof ViewErrorBag => collect($erreur->getBags())->flatMap(fn ($bag) => $bag->all())->all(),
            $erreur instanceof MessageProvider => $erreur->getMessageBag()->all(),
            default => Arr::flatten((array) $erreur),
        };
        $message = Str::squish(strip_tags(collect($messages)->first(fn ($texte) => is_string($texte) && trim($texte) !== '') ?? ''));

        return $message === '' ? null : Str::limit($message, 300, '…');
    }

    /**
     * Les deux espaces peuvent être ouverts dans le même navigateur : une opération de l'espace étudiant
     * est attribuée à l'étudiant, une opération de l'administration à l'agent.
     */
    private function resolveActor(Request $request): ?array
    {
        $guards = match (true) {
            $request->routeIs('admin.*') => ['admin'],
            $request->routeIs('etudiants.*', 'login.etudiant', 'etudiant.*') => ['etudiant'],
            default => ['admin', 'etudiant', 'web'],
        };

        foreach ($guards as $guard) {
            if (!Auth::guard($guard)->check()) {
                continue;
            }

            return $this->actor(Auth::guard($guard)->user());
        }

        // Application mobile : étudiant identifié par son jeton (AuthenticateStudentApi), après le contrôleur.
        $student = $request->attributes->get('student');

        return $student instanceof Etudiant ? $this->actor($student) : null;
    }

    private function actor($user): array
    {
        return [
            'type' => $user instanceof Etudiant ? 'student' : 'admin',
            'id' => (string) $user->getAuthIdentifier(),
            'name' => $user->name ?? $user->email ?? null,
        ];
    }
}
