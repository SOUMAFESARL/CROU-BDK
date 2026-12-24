<?php

namespace App\Http\Controllers\admin\users;

use App\Http\Controllers\Controller;
use App\Http\Requests\UserRequest;
use App\Models\Cite;
use App\Models\Genre;
use App\Models\Role;
use App\Http\Services\UserService;
use App\Models\User;
use App\Services\AdminAccess;
use App\Support\SimpleXlsx;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Response as HttpResponse;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Illuminate\Http\Request;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

class usersController extends Controller
{
    protected  $userService;
    public function __construct(
         UserService $userService
    ) {
        $this->userService = $userService;

    }

    // ─────────────────────────────────────────────
    //  Liste
    // ─────────────────────────────────────────────
    public function index(Request $request, AdminAccess $access): Response
    {
        $actor = $request->user('admin');
        $filters = $this->filters($request);
        // Sans « utilisateurs.personal », e-mail et téléphone ne sont pas envoyés au navigateur.
        $personal = $actor->hasPermission('utilisateurs.personal');
        $can = [
            'create' => $access->allows($actor, 'admin.users.create'),
            'view' => $access->allows($actor, 'admin.users.show'),
            'edit' => $access->allows($actor, 'admin.users.edit'),
            'status' => $access->allows($actor, 'admin.users.status') && $actor->hasPermission('utilisateurs.update'),
        ];
        $actorIsSuperAdmin = (int) $actor->role_id === 1;

        $users = $this->userService
            ->paginateUsers($filters['search'], $filters['statut'], 10)
            ->through(fn (User $user) => [
                'id' => $user->id_user,
                'name' => $user->name,
                'civilite' => $user->genre?->name,
                'matricule' => $user->matricule,
                'role' => $user->role?->name,
                'email' => $personal ? $user->email : null,
                'telephone' => $personal ? $user->telephone_principal : null,
                'statut' => $user->statut === 'active' ? 'active' : 'inactive',
                'urls' => [
                    'show' => $can['view'] ? route('admin.users.show', $user->id_user) : null,
                    'edit' => $can['edit'] ? route('admin.users.edit', $user->id_user) : null,
                    // Pas de bascule sur son propre compte ni (hors super admin) sur un super admin.
                    'status' => $can['status']
                        && (string) $user->id_user !== (string) $actor->id_user
                        && ((int) $user->role_id !== 1 || $actorIsSuperAdmin)
                        ? route('admin.users.status', $user->id_user) : null,
                ],
            ]);

        return Inertia::render('Admin/Users/Index', [
            'users' => $users,
            'filters' => $filters,
            'showPersonal' => $personal,
            'createUrl' => $can['create'] ? route('admin.users.create') : null,
            // Mêmes filtres que la liste affichée ; un format sans droit n'est pas proposé.
            'exports' => array_filter([
                'excel' => $access->allows($actor, 'admin.users.export') ? route('admin.users.export', array_filter($filters, fn ($valeur) => $valeur !== '')) : null,
                'pdf' => $access->allows($actor, 'admin.users.export_pdf') ? route('admin.users.export_pdf', array_filter($filters, fn ($valeur) => $valeur !== '')) : null,
            ]) ?: null,
        ]);
    }

    // ─────────────────────────────────────────────
    //  Exports Excel et PDF (filtres de la liste en cours)
    // ─────────────────────────────────────────────
    public function export(Request $request): BinaryFileResponse
    {
        [$headers, $rows] = $this->exportTable($request);

        return SimpleXlsx::download('utilisateurs-'.now()->format('Y-m-d-His').'.xlsx', 'Utilisateurs', $headers, $rows);
    }

    /** Liste en PDF A4 paysage, affichée dans la fenêtre d'aperçu (enregistrée avec `?telecharger=1`). */
    public function exportPdf(Request $request): HttpResponse
    {
        $filters = $this->filters($request);
        [$headers, $rows, $personal] = $this->exportTable($request);

        $lignes = [];
        foreach ($rows as $row) {
            $lignes[] = [count($lignes) + 1, ...$row];
        }

        $pdf = Pdf::loadView('pdf.liste-provisoire', [
            'titre' => 'Liste des utilisateurs',
            'precisions' => implode(' · ', array_filter([
                $filters['search'] !== '' ? 'Recherche : '.$filters['search'] : null,
                $filters['statut'] !== '' ? 'Statut : '.($filters['statut'] === 'active' ? 'Actifs' : 'Inactifs') : null,
            ])),
            'entetes' => ['N°', ...$headers],
            'lignes' => $lignes,
            'par_page' => 25,
            'largeurs' => $personal ? [4, 18, 7, 10, 15, 21, 12, 5, 8] : [4, 30, 10, 16, 22, 8, 10],
            'resume' => 'utilisateur(s)',
            'vide' => 'Aucun utilisateur pour ces critères.',
            'pied' => 'Document confidentiel à usage interne.',
        ])->setPaper('a4', 'landscape');
        $fichier = 'utilisateurs-'.now()->format('Y-m-d').'.pdf';

        return ($request->boolean('telecharger') ? $pdf->download($fichier) : $pdf->stream($fichier))
            ->header('Cache-Control', 'private, no-store');
    }

    /**
     * En-têtes et lignes communs aux exports Excel et PDF.
     *
     * @return array{0: list<string>, 1: \Generator<list<string>>, 2: bool} Le booléen indique si e-mail et téléphone sont inclus.
     */
    private function exportTable(Request $request): array
    {
        $filters = $this->filters($request);
        // Sans « utilisateurs.personal », e-mail et téléphone ne sont pas exportés (comme dans la liste).
        $personal = $request->user('admin')->hasPermission('utilisateurs.personal');
        $dateFormat = systemConfig('date_format', 'd/m/Y');

        $headers = array_merge(
            ['Nom complet', 'Civilité', 'Matricule', 'Rôle'],
            $personal ? ['Adresse e-mail', 'Téléphone'] : [],
            ['Statut', 'Date de création'],
        );
        $query = $this->userService->filteredUsers($filters['search'], $filters['statut']);
        $rows = (function () use ($query, $personal, $dateFormat) {
            foreach ($query->lazy(200) as $user) {
                yield array_merge(
                    [(string) $user->name, (string) $user->genre?->name, (string) $user->matricule, (string) $user->role?->name],
                    $personal ? [(string) $user->email, (string) $user->telephone_principal] : [],
                    [$user->statut === 'active' ? 'Actif' : 'Inactif', $user->created_at?->format($dateFormat) ?? ''],
                );
            }
        })();

        return [$headers, $rows, $personal];
    }

    /** Filtres de la liste (recherche, statut), partagés par la page et les exports. */
    private function filters(Request $request): array
    {
        return [
            'search' => trim((string) $request->query('search', '')),
            'statut' => in_array($request->query('statut'), ['active', 'inactive'], true) ? $request->query('statut') : '',
        ];
    }

    // ─────────────────────────────────────────────
    //  Formulaire création
    // ─────────────────────────────────────────────
    public function create(Request $request): Response
    {
        return Inertia::render('Admin/Users/Create', array_merge($this->formData($request->user('admin')), [
            'storeUrl' => route('admin.users.store'),
            'indexUrl' => route('admin.users.index'),
        ]));
    }

    // ─────────────────────────────────────────────
    //  Enregistrement
    // ─────────────────────────────────────────────
    public function store(UserRequest $request): RedirectResponse
    {
        $this->userService->createUser(
            $request->validated()
        );

        return redirect()
            ->route('admin.users.index')
            ->with('success', 'Utilisateur créé avec succès !');
    }

    // ─────────────────────────────────────────────
    //  Détail
    // ─────────────────────────────────────────────
    public function show(Request $request, AdminAccess $access, string $id_user): Response
    {
        $actor = $request->user('admin');
        $user = $this->userService->getUserById($id_user);
        // Sans « utilisateurs.personal », civilité, e-mail et téléphone ne sont pas envoyés au navigateur.
        $personal = $actor->hasPermission('utilisateurs.personal');
        $canManage = (int) $user->role_id !== 1 || (int) $actor->role_id === 1;

        return Inertia::render('Admin/Users/Show', [
            'user' => [
                'name' => $user->name,
                'civilite' => $personal ? $user->genre?->name : null,
                'matricule' => $user->matricule,
                'role' => $user->role?->name,
                'email' => $personal ? $user->email : null,
                'telephone' => $personal ? $user->telephone_principal : null,
                'statut' => $user->statut === 'active' ? 'active' : 'inactive',
                'createdAt' => $user->created_at?->toIso8601String(),
                'updatedAt' => $user->updated_at?->toIso8601String(),
            ],
            'showPersonal' => $personal,
            'urls' => [
                'index' => $access->allows($actor, 'admin.users.index') ? route('admin.users.index') : null,
                'edit' => $canManage && $access->allows($actor, 'admin.users.edit') ? route('admin.users.edit', $user->id_user) : null,
                // Pas de bascule sur son propre compte ni (hors super admin) sur un super admin.
                'status' => $canManage
                    && (string) $user->id_user !== (string) $actor->id_user
                    && $access->allows($actor, 'admin.users.status')
                    && $actor->hasPermission('utilisateurs.update')
                    ? route('admin.users.status', $user->id_user) : null,
            ],
        ]);
    }

    // ─────────────────────────────────────────────
    //  Formulaire édition
    // ─────────────────────────────────────────────
    public function edit(Request $request, AdminAccess $access, string $id_user): Response
    {
        $actor = $request->user('admin');
        $user = $this->userService->getUserById($id_user);
        // Seul un super administrateur peut modifier un compte super administrateur (cf. UserRequest).
        abort_if((int) $user->role_id === 1 && (int) $actor->role_id !== 1, 403);

        return Inertia::render('Admin/Users/Edit', array_merge($this->formData($actor), [
            'user' => [
                'id' => (string) $user->id_user,
                'genre_id' => $user->genre_id !== null ? (string) $user->genre_id : '',
                'name' => (string) $user->name,
                'telephone_principal' => (string) $user->telephone_principal,
                'email' => (string) $user->email,
                'role_id' => $user->role_id !== null ? (string) $user->role_id : '',
                'acces_cites' => $user->accesCitesConfigure() ?? [],
            ],
            'updateUrl' => route('admin.users.update', $user->id_user),
            'cancelUrl' => $access->allows($actor, 'admin.users.show')
                ? route('admin.users.show', $user->id_user)
                : route('admin.users.index'),
        ]));
    }

    // ─────────────────────────────────────────────
    //  Mise à jour
    // ─────────────────────────────────────────────
    public function update(UserRequest $request, string $id_user): RedirectResponse
    {
        $this->userService->updateUser(
            $id_user,
            $request->validated()
        );

        return redirect()
            ->route('admin.users.index')
            ->with('success', 'Utilisateur modifié avec succès !');
    }

    // ─────────────────────────────────────────────
    //  Suppression
    // ─────────────────────────────────────────────
    public function destroy(string $id_user): RedirectResponse
    {
        $target = \App\Models\User::findOrFail($id_user);
        abort_if((int) $target->role_id === 1 && (int) auth('admin')->user()->role_id !== 1, 403);
        $this->userService->deleteUser($id_user);

        return redirect()
            ->route('admin.users.index')
            ->with('success', 'Utilisateur supprimé avec succès !');
    }

    // ─────────────────────────────────────────────
    //  Données communes aux formulaires
    // ─────────────────────────────────────────────
    public function status(\Illuminate\Http\Request $request, string $id_user): RedirectResponse
    {
        $actor = $request->user('admin');
        abort_unless($actor && $actor->hasPermission('utilisateurs.update'), 403);
        $target = \App\Models\User::findOrFail($id_user);
        abort_if((int) $target->role_id === 1 && (int) $actor->role_id !== 1, 403);
        $data = $request->validate(['statut' => ['required', 'in:active,inactive']]);
        if ($data['statut'] === 'inactive' && (string) $actor->id_user === (string) $target->id_user) {
            return back()->with('error', 'Vous ne pouvez pas désactiver votre propre compte.');
        }
        $target->update(['statut' => $data['statut'], 'updated_by' => $actor->id_user]);
        return back()->with('success', $data['statut'] === 'active' ? 'Utilisateur activé.' : 'Utilisateur désactivé.');
    }
    /** Données communes aux formulaires de création et d'édition (Inertia). */
    private function formData(User $actor): array
    {
        $actorIsSuperAdmin = (int) $actor->role_id === 1;

        return [
            'genres' => Genre::orderBy('name')->get(['id', 'name'])
                ->map(fn (Genre $genre) => ['id' => (string) $genre->id, 'name' => $genre->name]),
            // Le rôle super administrateur (id 1) n'est proposé qu'à un super administrateur.
            'roles' => Role::orderBy('name')->get(['id', 'name'])
                ->reject(fn (Role $role) => (int) $role->id === 1 && !$actorIsSuperAdmin)
                ->map(fn (Role $role) => ['id' => (string) $role->id, 'name' => $role->name])
                ->values(),
            // Sans ce droit, UserRequest refuse tout changement de rôle (et donc toute création).
            'canAssignRole' => $actor->hasPermission('parametrage.roles.assign'),
            'cites' => Cite::orderBy('name')->orderBy('id_cite')->get(['id_cite', 'name'])
                ->map(fn (Cite $cite) => ['id' => $cite->getKey(), 'name' => $cite->name]),
            'telephonePrefixes' => UserRequest::PREFIXES_TELEPHONE_CI,
            'passwordPolicy' => [
                'min' => (int) systemConfig('password_min_length', 8),
                'mixedCase' => (bool) systemConfig('password_require_uppercase', true),
                'numbers' => (bool) systemConfig('password_require_number', true),
                'symbols' => (bool) systemConfig('password_require_special', false),
            ],
        ];
    }
}









