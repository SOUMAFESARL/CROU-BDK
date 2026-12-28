<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/**
 * Construit le menu admin (config/admin_menu.php) filtré selon les droits
 * de l'utilisateur, prêt à être partagé avec Inertia.
 */
class AdminMenu
{
    public function __construct(private AdminAccess $access) {}

    /**
     * @return list<array{label: string, icon: string, href: string, active: bool, children: list<array{label: string, icon: string, href: string, active: bool}>}>
     */
    public function forUser(?User $user, Request $request): array
    {
        if (! $user) {
            return [];
        }

        $items = [];

        foreach (config('admin_menu', []) as $item) {
            if (! $item = $this->accessible($user, $item)) {
                continue;
            }

            $items[] = $this->entry($item, $request) + [
                'children' => $this->children($user, $item, $request),
            ];
        }

        return $items;
    }

    /**
     * Sous-menu autorisé d'une entrée du menu (identifiée par sa route),
     * avec les champs propres aux cartes de module (`color`, `description`).
     *
     * @return list<array{label: string, icon: string, href: string, active: bool, color: ?string, description: ?string}>
     */
    public function childrenOf(?User $user, string $route, Request $request): array
    {
        $item = collect(config('admin_menu', []))->firstWhere('route', $route);

        if (! $user || ! $item) {
            return [];
        }

        return array_map(
            fn (array $child) => $this->entry($child, $request) + [
                'color' => $child['color'] ?? null,
                'description' => $child['description'] ?? null,
            ],
            $this->allowedChildren($user, $item)
        );
    }

    /**
     * @return list<array{label: string, icon: string, href: string, active: bool}>
     */
    private function children(User $user, array $item, Request $request): array
    {
        return array_map(fn (array $child) => $this->entry($child, $request), $this->allowedChildren($user, $item));
    }

    private function allowedChildren(User $user, array $item): array
    {
        return array_values(array_filter(array_map(fn (array $child) => $this->accessible($user, $child), $item['children'] ?? [])));
    }

    /** Entrée ouverte sur sa route ou, si l'utilisateur n'y a pas droit, sur sa route de repli (`repli`) ; null si aucune n'est permise. */
    private function accessible(User $user, array $item): ?array
    {
        foreach (array_filter([$item['route'], $item['repli'] ?? null]) as $route) {
            if (Route::has($route) && $this->access->allows($user, $route)) {
                return ['route' => $route] + $item;
            }
        }

        return null;
    }

    /**
     * @return array{label: string, icon: string, href: string, active: bool}
     */
    private function entry(array $item, Request $request): array
    {
        return [
            'label' => $item['label'],
            'icon' => $item['icon'],
            'href' => route($item['route'], $item['params'] ?? []),
            'active' => $request->routeIs(...($item['active'] ?? [$item['route']])),
        ];
    }
}
