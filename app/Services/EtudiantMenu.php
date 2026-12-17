<?php

namespace App\Services;

use App\Http\Services\NouvelleDemandeService;
use App\Models\Etudiant;
use Illuminate\Http\Request;

/**
 * Menu de l'espace étudiant, partagé par la coque Blade (<x-etudiant-shell>)
 * et la mise en page React (EtudiantLayout, props Inertia `menuEtudiant`).
 *
 * Les entrées `page` correspondent aux sections du tableau de bord
 * (etudiant/index.blade.php) : elles sont actives selon `?section=`.
 * Les sections migrées en React (SECTIONS_REACT) s'ouvrent par un lien classique,
 * sans bascule locale dans la page Blade.
 */
class EtudiantMenu
{
    /** Sections `?section=` servies par une page Inertia (dashboardController::index). */
    public const SECTIONS_REACT = ['dashboard', 'chambre', 'paiements', 'maintenance', 'etat-lieux', 'demandes', 'absences', 'annonce', 'incidents', 'carte-interactive'];

    /**
     * @return list<array{label: string, items: list<array{label: string, icon: string, href: string, active: bool, page: ?string, react: bool, badge: int}>}>
     */
    public function groupes(Request $request): array
    {
        // Nouvelle admission qui n'a pas encore intégré de chambre : seul le tableau de bord est proposé.
        if (self::jamaisLoge($request->user('etudiant'))) {
            return [['label' => 'Principal', 'items' => [[
                'label' => 'Tableau de bord', 'icon' => 'layout-dashboard', 'href' => route('etudiants.dashboard'),
                'page' => 'dashboard', 'react' => true, 'active' => $request->routeIs('etudiants.dashboard'), 'badge' => 0,
            ]]]];
        }

        $surTableauDeBord = $request->routeIs('etudiants.dashboard');
        $section = $surTableauDeBord ? ($request->query('section') ?: 'dashboard') : null;
        $sectionUrl = fn (string $page) => route('etudiants.dashboard', ['section' => $page]);

        $groupes = [
            'Principal' => [
                ['label' => 'Tableau de bord', 'icon' => 'layout-dashboard', 'page' => 'dashboard', 'href' => route('etudiants.dashboard')],
                ['label' => 'Ma chambre', 'icon' => 'bed-double', 'page' => 'chambre', 'href' => $sectionUrl('chambre')],
            ],
            'Gestion' => [
                ['label' => 'Mon entrée et notifications', 'icon' => 'calendar-check', 'href' => route('etudiants.housing-entry'), 'routes' => ['etudiants.housing-entry']],
                // Les étudiants jamais logés (menu réduit ci-dessus) redéposent par le formulaire public d'une campagne ouverte.
                ['label' => 'Réadmission', 'icon' => 'file-plus', 'href' => route('etudiants.readmission'), 'routes' => ['etudiants.readmission*']],
                ['label' => 'Demandes', 'icon' => 'file-pen-line', 'page' => 'demandes', 'href' => $sectionUrl('demandes')],
                ['label' => 'Autorisation d’absence', 'icon' => 'calendar-off', 'page' => 'absences', 'href' => $sectionUrl('absences')],
                ['label' => 'État des lieux', 'icon' => 'clipboard-check', 'page' => 'etat-lieux', 'href' => $sectionUrl('etat-lieux')],
                ['label' => 'Mes loyers', 'icon' => 'credit-card', 'page' => 'paiements', 'href' => $sectionUrl('paiements')],
                ['label' => 'Annonces', 'icon' => 'megaphone', 'page' => 'annonce', 'href' => $sectionUrl('annonce'), 'badge' => $this->annoncesNonLues($request->user('etudiant'))],
                ['label' => 'Maintenance', 'icon' => 'wrench', 'page' => 'maintenance', 'href' => $sectionUrl('maintenance')],
                // Sanctions appliquées à l'étudiant et signalement d'incidents.
                ['label' => 'Conduite et signalements', 'icon' => 'triangle-alert', 'page' => 'incidents', 'href' => $sectionUrl('incidents')],
                ['label' => 'Carte interactive', 'icon' => 'map', 'page' => 'carte-interactive', 'href' => $sectionUrl('carte-interactive')],
                ['label' => 'Documents de la résidence', 'icon' => 'file-text', 'href' => route('etudiants.documents.index'), 'routes' => ['etudiants.documents.index']],
                ['label' => 'Mes documents', 'icon' => 'folder-open', 'href' => route('etudiants.documents.personal'), 'routes' => ['etudiants.documents.personal', 'etudiants.contract.*']],
            ],
        ];

        $resultat = [];
        foreach ($groupes as $libelle => $items) {
            $resultat[] = [
                'label' => $libelle,
                'items' => array_map(fn (array $item) => [
                    'label' => $item['label'],
                    'icon' => $item['icon'],
                    'href' => $item['href'],
                    'page' => $item['page'] ?? null,
                    'react' => in_array($item['page'] ?? null, self::SECTIONS_REACT, true),
                    'active' => isset($item['page'])
                        ? $section === $item['page']
                        : $request->routeIs(...$item['routes']),
                    'badge' => $item['badge'] ?? 0,
                ], $items),
            ];
        }

        return $resultat;
    }

    /** Badge « Annonces » ; le menu est sur toutes les pages : une erreur de comptage ne doit pas les bloquer. */
    private function annoncesNonLues(?Etudiant $etudiant): int
    {
        return $etudiant ? (int) rescue(fn () => app(EtudiantAnnonces::class)->nonLues($etudiant), 0) : 0;
    }

    /**
     * L'étudiant n'a jamais intégré de chambre. Après un état des lieux de sortie, il est un ancien résident :
     * il garde le menu complet, notamment pour déposer une demande de réadmission.
     */
    public static function jamaisLoge(?Etudiant $etudiant): bool
    {
        return $etudiant?->exists === true && ! app(NouvelleDemandeService::class)->estDejaResident($etudiant);
    }

    /** Initiales affichées dans l'avatar (deux premiers mots, accents compris). */
    public static function initiales(?string $nom): string
    {
        return collect(preg_split('/\s+/', trim($nom ?: 'Étudiant')))
            ->filter()
            ->take(2)
            ->map(fn ($mot) => mb_strtoupper(mb_substr($mot, 0, 1)))
            ->implode('');
    }
}
