<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Fréquentation du site (public, administration, espace étudiant) : personnes venues et personnes connectées.
 * Une personne connectée est comptée une fois, quel que soit le nombre d'appareils ; un visiteur anonyme, une fois par navigateur.
 */
class Frequentation
{
    /** Sans activité pendant ce délai, une personne n'est plus « connectée à l'instant ». */
    public const MINUTES_EN_LIGNE = 5;

    /** Les visites plus anciennes sont supprimées (routes/console.php). */
    public const JOURS_CONSERVES = 100;

    private const TABLE = 'visites';

    private const COMPTES = 'COUNT(DISTINCT visiteur) as visiteurs, COUNT(DISTINCT CASE WHEN connecte = 1 THEN visiteur END) as connectes';

    /** @param  ?string  $acteur  `admin:<id>` ou `student:<id>` ; null pour un visiteur non connecté. */
    public function enregistrer(string $navigateur, ?string $acteur): void
    {
        $maintenant = CarbonImmutable::now();
        $duJour = DB::table(self::TABLE)->where('navigateur', $navigateur)->where('heure', '>=', $maintenant->startOfDay());

        if ($acteur === null) {
            // Retour à la page de connexion après une déconnexion : la personne est déjà comptée aujourd'hui.
            if ((clone $duJour)->where('connecte', true)->exists()) {
                return;
            }
            $this->inscrire($maintenant, $navigateur, $navigateur, false);

            return;
        }

        $this->inscrire($maintenant, $acteur, $navigateur, true);

        // Pages vues aujourd'hui avant la connexion : même personne, à ne pas compter deux fois.
        $duJour->where('connecte', false);
        $heures = (clone $duJour)->pluck('heure');
        if ($heures->isNotEmpty()) {
            DB::table(self::TABLE)->insertOrIgnore($heures->map(fn ($heure) => [
                'heure' => $heure, 'visiteur' => $acteur, 'navigateur' => $navigateur, 'connecte' => false, 'vu_a' => null,
            ])->all());
            $duJour->where('visiteur', $navigateur)->delete();
        }
    }

    public function deconnecter(string $acteur): void
    {
        DB::table(self::TABLE)->where('visiteur', $acteur)->whereNotNull('vu_a')
            ->where('heure', '>=', CarbonImmutable::now()->subHours(2))
            ->update(['vu_a' => null]);
    }

    /**
     * Données du graphique : `heures` et `jours` sont des lignes [période, visiteurs, connectés], sans les périodes vides ;
     * `totaux` compte les personnes distinctes de chaque période (la somme des jours compterait plusieurs fois un habitué).
     */
    public function resume(): array
    {
        $historique = Cache::remember('frequentation:historique', 30, function () {
            $maintenant = CarbonImmutable::now();
            $debuts = [
                '24h' => $maintenant->startOfHour()->subHours(23),
                '7' => $maintenant->startOfDay()->subDays(6),
                '30' => $maintenant->startOfDay()->subDays(29),
                '90' => $maintenant->startOfDay()->subDays(89),
            ];
            $premiere = DB::table(self::TABLE)->min('heure');

            return [
                'maintenant' => $maintenant->format('Y-m-d H'),
                'depuis' => $premiere ? substr($premiere, 0, 10) : null,
                'heures' => $this->lignes('heure', $debuts['24h'], 13),
                'jours' => $this->lignes('DATE(heure)', $debuts['90'], 10),
                'totaux' => array_map(fn (CarbonImmutable $debut) => $this->compter($debut), $debuts),
            ];
        });

        return [...$historique, 'enLigne' => $this->enLigne()];
    }

    /** @return array{administration: int, etudiants: int} */
    private function enLigne(): array
    {
        $presents = DB::table(self::TABLE)->where('connecte', true)
            ->where('vu_a', '>=', CarbonImmutable::now()->subMinutes(self::MINUTES_EN_LIGNE))
            ->distinct()->pluck('visiteur');
        $administration = $presents->filter(fn (string $visiteur) => str_starts_with($visiteur, 'admin:'))->count();

        return ['administration' => $administration, 'etudiants' => $presents->count() - $administration];
    }

    /** @return list<array{0: string, 1: int, 2: int}> */
    private function lignes(string $periode, CarbonImmutable $debut, int $longueur): array
    {
        return DB::table(self::TABLE)->where('heure', '>=', $debut)
            ->selectRaw("{$periode} as periode, ".self::COMPTES)
            ->groupByRaw($periode)->orderByRaw($periode)->get()
            ->map(fn ($ligne) => [substr($ligne->periode, 0, $longueur), (int) $ligne->visiteurs, (int) $ligne->connectes])
            ->all();
    }

    /** @return array{0: int, 1: int} */
    private function compter(CarbonImmutable $debut): array
    {
        $total = DB::table(self::TABLE)->where('heure', '>=', $debut)->selectRaw(self::COMPTES)->first();

        return [(int) $total->visiteurs, (int) $total->connectes];
    }

    private function inscrire(CarbonImmutable $maintenant, string $visiteur, string $navigateur, bool $connecte): void
    {
        DB::table(self::TABLE)->upsert(
            [['heure' => $maintenant->startOfHour(), 'visiteur' => $visiteur, 'navigateur' => $navigateur, 'connecte' => $connecte, 'vu_a' => $maintenant]],
            ['heure', 'visiteur'],
            ['navigateur', 'connecte', 'vu_a'],
        );
    }
}
