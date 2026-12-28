<?php

namespace App\Services;

use App\Models\User;

class AdminAccess
{
    public function allowsUrl(?User $user, string $url, string $method = 'GET'): bool
    {
        if (!$url || $url === '#') {
            return false;
        }

        try {
            $route = app('router')->getRoutes()->match(\Illuminate\Http\Request::create($url, $method));
            return str_starts_with((string) $route->getName(), 'admin.')
                && $this->allows($user, $route->getName());
        } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $exception) {
            return false;
        }
    }

    public function allows(?User $user, string $routeName): bool
    {
        if (!$user) {
            return false;
        }

        if ($user->accesCitesConfigure() && \Illuminate\Support\Str::is([
            'admin.users.*',
            'admin.activity-logs.*',
            'admin.parametrage.*',
            'admin.hebergement.parametrage*.*',
            'admin.hebergement.proces_verbaux.*',
            'admin.hebergement.depart*.parametres.*',
            'admin.hebergement.campagnes_admission.commission_pv_pdf',
            'admin.hebergement.campagnes_admission.demandes_derogation.*',
            'admin.hebergement.resultats.visibilite',
            'admin.hebergement.parc-immobilier.storeCampus',
            'admin.hebergement.parc-immobilier.updateCampus',
            'admin.hebergement.parc-immobilier.storeCite',
            'admin.hebergement.campagnes_admission.post_campagnes',
            'admin.hebergement.campagnes_admission.create_campagne',
            'admin.admission_directe.*',
        ], $routeName)) {
            return false;
        }

        if (in_array($routeName, ['admin.users.edit', 'admin.users.update'], true)
            && !$user->hasPermission('utilisateurs.personal')) {
            return false;
        }

        if (in_array($routeName, ['admin.users.create', 'admin.users.store'], true)
            && !$user->hasPermission('parametrage.roles.assign')) {
            return false;
        }

        $rules = config('admin_permissions.routes', []);
        // New routes must be classified explicitly, even for administrators.
        if (!array_key_exists($routeName, $rules)) {
            return false;
        }

        // Un export ne donne pas plus que la page dont il reprend la liste.
        $page = config('admin_permissions.pages', [])[$routeName] ?? null;
        if ($page !== null && !$this->allows($user, $page)) {
            return false;
        }

        if ($rules[$routeName] === []) {
            return true;
        }

        foreach ((array) $rules[$routeName] as $permission) {
            if ($user->hasPermission($permission)) {
                return true;
            }
        }

        return false;
    }
}
