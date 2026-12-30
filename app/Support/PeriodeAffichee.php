<?php

namespace App\Support;

use Carbon\Carbon;

/**
 * Choix de la période des tableaux (tableau de bord, reporting des campagnes) : type de période (année de campagne,
 * aujourd'hui, semaine, mois, trimestre, année) et canevas précis (`repere`), du plus récent au plus ancien.
 * Repris tel quel du tableau de bord (`dashboardController`), qui s'en sert.
 */
class PeriodeAffichee
{
    /**
     * Types de période proposés et nombre de canevas listés pour chacun (du plus récent au plus ancien).
     * `campaign` : année de campagne (année universitaire, 1er septembre – 31 août) ; ses canevas sont les années des
     * campagnes enregistrées, plus l'année en cours.
     */
    public const PERIODS = ['campaign' => 1, 'today' => 1, 'week' => 26, 'month' => 24, 'quarter' => 8, 'year' => 5];

    /** Type de période affiché sans choix : l'année de campagne en cours. */
    public const DEFAULT_PERIOD = 'campaign';

    /** Période libre « du … au … » (tableau de bord, listes du reporting) ; son repère porte les deux dates : `2026-12-05_2026-12-28`. */
    public const CUSTOM_PERIOD = 'custom';

    /**
     * Période choisie dans une liste du reporting : un type de PERIODS avec son canevas, ou une période personnalisée.
     * Null (toutes les dates) si le type est inconnu ou si les dates personnalisées sont invalides ou inversées.
     *
     * @return array{type: string, repere: string, debut: string, fin: string, reperes: \Illuminate\Support\Collection, libelle: string}|null
     */
    public function periodeListe(string $type, string $repere): ?array
    {
        if ($type === self::CUSTOM_PERIOD) {
            $dates = $this->datesPersonnalisees($repere);
            if ($dates === null) {
                return null;
            }
            [$debut, $fin] = $dates;

            return ['type' => $type, 'repere' => $repere, 'debut' => $debut->toDateString(), 'fin' => $fin->endOfDay()->toDateTimeString(),
                'reperes' => collect(), 'libelle' => 'du '.$debut->format('d/m/Y').' au '.$fin->format('d/m/Y')];
        }
        if (! array_key_exists($type, self::PERIODS)) {
            return null;
        }
        [$type, $debut, $fin, $repere] = $this->resolvePeriod($type, $repere);
        $reperes = collect($this->periodReferences($type, $type === 'campaign' ? $this->campaignYears() : []));

        // Début en date seule (périodes commencées à minuit), comme le rapport : comparaison sûre avec une date sans heure.
        return ['type' => $type, 'repere' => $repere, 'debut' => $debut->toDateString(), 'fin' => $fin->toDateTimeString(), 'reperes' => $reperes,
            'libelle' => $type === 'today' ? 'Aujourd’hui' : (string) ($reperes->firstWhere('value', $repere)['label'] ?? $repere)];
    }

    /**
     * Dates d'une période personnalisée, à minuit ; null si elles sont invalides ou inversées.
     *
     * @return array{0: Carbon, 1: Carbon}|null
     */
    private function datesPersonnalisees(string $repere): ?array
    {
        if (! preg_match('/^(\d{4})-(\d{2})-(\d{2})_(\d{4})-(\d{2})-(\d{2})$/', $repere, $m)
            || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1]) || ! checkdate((int) $m[5], (int) $m[6], (int) $m[4])) {
            return null;
        }
        [$debut, $fin] = array_map(fn (string $date) => Carbon::parse($date), explode('_', $repere));

        return $debut->gt($fin) ? null : [$debut, $fin];
    }

    /**
     * Années des campagnes enregistrées (`2026-2027`), déjà commencées, de la plus récente à la plus ancienne.
     *
     * @return list<string>
     */
    public function campaignYears(): array
    {
        $current = $this->periodStart('campaign', now());

        return \App\Models\Campagne::query()->whereNotNull('annee_campagne')->distinct()->pluck('annee_campagne')
            ->map(fn ($year) => trim((string) $year))
            ->filter(fn (string $year) => ($start = $this->parseReference('campaign', $year)) !== null && $start->lte($current))
            ->values()->all();
    }

    /**
     * Période affichée : type (aujourd'hui, semaine, mois, trimestre, année) et canevas précis (`repere`).
     * Sans repère, ou avec un repère invalide ou futur, le canevas en cours est retenu.
     * Période personnalisée : les deux dates du repère ; invalides, inversées ou futures, la période par défaut est retenue.
     * La fin est bornée à la fin de la journée en cours.
     *
     * @return array{0: string, 1: Carbon, 2: Carbon, 3: string}
     */
    public function resolvePeriod(string $period, string $reference): array
    {
        $now = now();
        if ($period === self::CUSTOM_PERIOD) {
            [$start, $end] = $this->datesPersonnalisees($reference) ?? [null, null];
            if ($start !== null && $start->year >= 2000 && $start->lte($now)) {
                $end = $end->min($now)->copy()->endOfDay();

                return [$period, $start, $end, $start->toDateString().'_'.$end->toDateString()];
            }
        }
        $period = array_key_exists($period, self::PERIODS) ? $period : self::DEFAULT_PERIOD;
        $current = $this->periodStart($period, $now);
        $start = $period === 'today' ? null : $this->parseReference($period, $reference);
        if ($start === null || $start->gt($current)) {
            $start = $current;
        }
        $end = $this->periodEnd($period, $start);
        if ($end->gt($now)) {
            $end = $now->copy()->endOfDay();
        }

        return [$period, $start, $end, $this->referenceKey($period, $start)];
    }

    /**
     * Découpage d'une courbe d'après l'étendue de la période : par heure (un jour), par jour (jusqu'à un mois) ou par mois.
     * Par mois, la courbe part du 1er du mois : une période commencée le 15 ne saute pas son dernier mois.
     *
     * @return array{0: string, 1: string, 2: string, 3: Carbon} [format de la clé, format du libellé, pas, premier point]
     */
    public function decoupage(Carbon $debut, Carbon $fin): array
    {
        return match (true) {
            $debut->isSameDay($fin) => ['Y-m-d H', 'H\h', 'addHour', $debut->copy()],
            $debut->copy()->addMonthNoOverflow()->endOfDay()->gte($fin) => ['Y-m-d', 'd M', 'addDay', $debut->copy()],
            default => ['Y-m', 'M Y', 'addMonth', $debut->copy()->startOfMonth()],
        };
    }

    public function periodStart(string $period, Carbon $date): Carbon
    {
        return match ($period) {
            'today' => $date->copy()->startOfDay(),
            // L'année universitaire commence en septembre (comme getAnneeUniversitaire()).
            'campaign' => Carbon::create($date->month >= 9 ? $date->year : $date->year - 1, 9, 1)->startOfDay(),
            'week' => $date->copy()->startOfWeek(Carbon::MONDAY),
            'quarter' => $date->copy()->startOfQuarter(),
            'year' => $date->copy()->startOfYear(),
            default => $date->copy()->startOfMonth(),
        };
    }

    public function periodEnd(string $period, Carbon $start): Carbon
    {
        return match ($period) {
            'today' => $start->copy()->endOfDay(),
            'campaign' => $start->copy()->addYear()->subDay()->endOfDay(),
            'week' => $start->copy()->endOfWeek(Carbon::SUNDAY),
            'quarter' => $start->copy()->endOfQuarter(),
            'year' => $start->copy()->endOfYear(),
            default => $start->copy()->endOfMonth(),
        };
    }

    /**
     * Clé d'un canevas : lundi de la semaine (`2026-12-14`), mois (`2026-12`), trimestre (`2026-T4`), année (`2026`),
     * année de campagne (`2026-2027`).
     */
    public function referenceKey(string $period, Carbon $start): string
    {
        return match ($period) {
            'today', 'week' => $start->format('Y-m-d'),
            'campaign' => $start->year.'-'.($start->year + 1),
            'quarter' => $start->format('Y').'-T'.$start->quarter,
            'year' => $start->format('Y'),
            default => $start->format('Y-m'),
        };
    }

    public function parseReference(string $period, string $reference): ?Carbon
    {
        $pattern = match ($period) {
            'week' => '/^(\d{4})-(\d{2})-(\d{2})$/',
            'campaign' => '/^(\d{4})-(\d{4})$/',
            'month' => '/^(\d{4})-(\d{2})$/',
            'quarter' => '/^(\d{4})-T([1-4])$/',
            'year' => '/^(\d{4})$/',
            default => null,
        };
        if ($pattern === null || ! preg_match($pattern, $reference, $m)) {
            return null;
        }
        $year = (int) $m[1];
        if ($year < 2000) {
            return null;
        }

        return match ($period) {
            'campaign' => (int) $m[2] === $year + 1 ? Carbon::create($year, 9, 1)->startOfDay() : null,
            'week' => checkdate((int) $m[2], (int) $m[3], $year)
                ? Carbon::create($year, (int) $m[2], (int) $m[3])->startOfWeek(Carbon::MONDAY)
                : null,
            'month' => (int) $m[2] >= 1 && (int) $m[2] <= 12 ? Carbon::create($year, (int) $m[2], 1)->startOfDay() : null,
            'quarter' => Carbon::create($year, ((int) $m[2] - 1) * 3 + 1, 1)->startOfDay(),
            default => Carbon::create($year, 1, 1)->startOfDay(),
        };
    }

    /**
     * Canevas proposés pour un type de période, du plus récent (en cours) au plus ancien.
     * Année de campagne : l'année en cours et celles des campagnes enregistrées (`$campaignYears`).
     *
     * @param  list<string>  $campaignYears
     * @return list<array{value: string, label: string}>
     */
    public function periodReferences(string $period, array $campaignYears = []): array
    {
        if ($period === 'today' || $period === self::CUSTOM_PERIOD) {
            return [];
        }
        if ($period === 'campaign') {
            $current = $this->referenceKey('campaign', $this->periodStart('campaign', now()));

            return collect([$current, ...$campaignYears])->unique()->sortDesc()->values()
                ->map(fn (string $year) => ['value' => $year, 'label' => $year === $current ? 'Année en cours · '.$year : $year])
                ->all();
        }
        $cursor = $this->periodStart($period, now());
        $references = [];
        for ($index = 0; $index < self::PERIODS[$period]; $index++) {
            $references[] = [
                'value' => $this->referenceKey($period, $cursor),
                'label' => $this->referenceLabel($period, $cursor, $index === 0),
            ];
            $cursor = match ($period) {
                'week' => $cursor->copy()->subWeek(),
                'quarter' => $cursor->copy()->subQuarter(),
                'year' => $cursor->copy()->subYear(),
                default => $cursor->copy()->subMonthNoOverflow(),
            };
        }

        return $references;
    }

    public function referenceLabel(string $period, Carbon $start, bool $current): string
    {
        $start = $start->copy()->locale('fr');
        $end = $this->periodEnd($period, $start)->locale('fr');
        $label = match ($period) {
            'week' => 'Semaine du '.($start->month === $end->month
                ? $start->format('j').' au '.$end->translatedFormat('j M Y')
                : ($start->year === $end->year
                    ? $start->translatedFormat('j M').' au '.$end->translatedFormat('j M Y')
                    : $start->translatedFormat('j M Y').' au '.$end->translatedFormat('j M Y'))),
            'quarter' => 'T'.$start->quarter.' '.$start->year.' ('.$start->translatedFormat('M').' – '.$end->translatedFormat('M').')',
            'year' => (string) $start->year,
            default => ucfirst($start->translatedFormat('F Y')),
        };
        if (! $current) {
            return $label;
        }

        return match ($period) {
            'week' => 'Cette semaine · '.mb_substr($label, 11),
            'quarter' => 'Ce trimestre · '.$label,
            'year' => 'Cette année · '.$label,
            default => 'Ce mois · '.$label,
        };
    }
}
