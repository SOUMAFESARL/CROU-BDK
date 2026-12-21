<?php

namespace App\Services;

use App\Http\Services\AttributionRules;
use App\Models\{Aile_Batiment, AssignationChambre, Batiment, Chambre, Cite, EquipementAffectation, OrdreTravail, User};
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Schema;

class ParkReportingService
{
    public function __construct(private HousingDashboardScope $scope, private AttributionRules $attribution)
    {
    }

    public function cites(User $user)
    {
        $residences = (int) $user->role_id === 1 && $user->accesCitesConfigure() === null ? null : $this->scope->residences($user);

        return $this->scope->apply(Cite::query(), $residences, 'id_cite');
    }

    public function sections(Carbon $start, Carbon $end, ?string $cite, User $user): array
    {
        $cites = $this->cites($user)->when($cite, fn ($query) => $query->whereKey($cite));
        $rooms = Chambre::configurees()->whereIn('cite_id', (clone $cites)->select('id_cite'))
            ->with(['typeChambre', 'typeOccupation', 'batiment.typeOccupation', 'cite.typeCite'])
            ->orderBy('numero_chambre')->get();
        $assignments = AssignationChambre::whereIn('chambre_id', $rooms->modelKeys());
        $used = (clone $assignments)->mobilisantPlace()->with('etudiant.genre')->get()->groupBy('chambre_id');
        $active = (clone $assignments)->actives()->count();
        $exploitableRooms = $rooms->filter(fn (Chambre $room) => $room->estActivePourAttribution()
            && in_array($room->etat, ['disponible', 'occupee', 'reservee'], true));
        $exploitableCapacity = (int) $exploitableRooms->sum('capacite_max');
        $activeByRoom = (clone $assignments)->actives()->whereIn('chambre_id', $exploitableRooms->modelKeys())
            ->selectRaw('chambre_id, COUNT(*) as total')->groupBy('chambre_id')->pluck('total', 'chambre_id');
        $activeInService = $activeByRoom->sum();
        $capacity = (int) $rooms->sum('capacite_max');
        $rotatedRooms = (clone $assignments)->whereIn('statut', ['annulee', 'expulsion'])
            ->whereBetween('date_fin', [$start, $end->min(now())])->distinct()->count('chambre_id');

        $availability = $rooms->map(function (Chambre $room) use ($used) {
            $occupants = $used->get($room->getKey(), new Collection);
            if ($room->etat !== 'disponible' || !$room->estActivePourAttribution()
                || ($free = (int) $room->capacite_max - $occupants->count()) <= 0) {
                return null;
            }

            $required = $this->attribution->sexeRequis($room);
            $occupiedBy = $this->attribution->sexeOccupants($occupants);
            if (!in_array($required, ['m', 'f', 'mixte'], true)
                || ($occupiedBy && ($occupiedBy === 'mixte' || !in_array($required, ['mixte', $occupiedBy], true)))) {
                return null;
            }

            $gender = match ($occupiedBy ?? $required) {
                'm' => 'Hommes',
                'f' => 'Femmes',
                default => 'Mixte',
            };

            return ['citeId' => $room->cite_id, 'cite' => $room->cite->name, 'type' => $this->roomType($room), 'genre' => $gender, 'places' => $free];
        })->filter();

        $available = $availability->sum('places');
        $groups = $rooms->groupBy('cite_id')->map(function ($items, $id) use ($availability) {
            $name = $items->first()->cite->name;
            return [$name, $items->count(), (int) $items->sum('capacite_max'), $availability->where('citeId', $id)->sum('places')];
        })->values()->all();
        $rates = $exploitableRooms->groupBy('cite_id')->map(function ($items, $id) use ($activeByRoom, $availability) {
            $beds = $items->sum('capacite_max');
            if (!$beds) {
                return null;
            }

            return [$items->first()->cite->name, round(100 * $items->sum(fn ($room) => $activeByRoom->get($room->getKey(), 0)) / $beds, 1),
                round(100 * $availability->where('citeId', $id)->sum('places') / $beds, 1)];
        })->filter()->values()->all();
        $distribution = fn ($groups) => $groups->map(fn ($items, $label) => [$label, $items->count()])->values()->all();

        $sections = [
            $this->section('overview', 'Vue générale', 'Capacité en lits configurés. La rotation mesure la part des chambres dont au moins une affectation a pris fin par annulation ou expulsion durant la période.', [
                'Cités' => (clone $cites)->count(),
                'Bâtiments' => Batiment::whereIn('cite_id', (clone $cites)->select('id_cite'))->count(),
                ...(Schema::hasTable((new Aile_Batiment)->getTable()) ? [
                    'Ailes et blocs' => Aile_Batiment::whereIn('batiment_id', Batiment::whereIn('cite_id', (clone $cites)->select('id_cite'))->select('id_batiment'))->count(),
                ] : []),
                'Chambres' => $rooms->count(),
                'Capacité totale' => $capacity,
                'Places occupées' => $active,
                'Places réservées' => (clone $assignments)->mobilisantPlace()->where(fn ($query) => $query->where('statut', 'en_attente')->orWhere('date_assignation', '>', now()))->count(),
                'Places libres utilisables' => $available,
                'Occupation / capacité totale (%)' => $capacity ? round(100 * $active / $capacity, 1) : 0,
                'Lits exploitables' => $exploitableCapacity,
                ...($exploitableCapacity ? [
                    'Occupation / lits exploitables (%)' => round(100 * $activeInService / $exploitableCapacity, 1),
                    'Disponibilité / lits exploitables (%)' => round(100 * $available / $exploitableCapacity, 1),
                ] : []),
                'Chambres en maintenance' => $rooms->where('etat', 'maintenance')->count(),
                'Chambres hors service' => $rooms->where('etat', 'hors_service')->count(),
                ...($rooms->isNotEmpty() ? [
                    'Chambres en maintenance (%)' => round(100 * $rooms->where('etat', 'maintenance')->count() / $rooms->count(), 1),
                    'Chambres hors service (%)' => round(100 * $rooms->where('etat', 'hors_service')->count() / $rooms->count(), 1),
                ] : []),
                'Rotation sur la période (%)' => $rooms->isNotEmpty() ? round(100 * $rotatedRooms / $rooms->count(), 1) : 0,
            ], [
                $this->table('État des chambres', ['État', 'Chambres'], $distribution($rooms->groupBy(fn ($room) => $room->getLabelEtat())), 'distribution'),
                $this->table('Comparatif des cités', ['Cité', 'Chambres', 'Capacité', 'Places libres'], $groups, 'comparison'),
                $this->table('Chambres par type', ['Type', 'Chambres'], $distribution($rooms->groupBy(fn ($room) => $this->roomType($room))), 'distribution'),
                $this->table('Occupation et disponibilité par cité', ['Cité', 'Occupation (%)', 'Disponibilité (%)'], $rates, 'comparison'),
            ]),
            $this->section('availability', 'Disponibilités', 'Places libres après déduction des occupations et réservations. Une chambre mixte vide n’est comptée qu’une fois. Les places PMR suivent les règles d’attribution.', [], [
                $this->table('Places attribuables par résidence, type et genre', ['Résidence', 'Type', 'Genre admis', 'Places libres'], $availability
                    ->groupBy(['citeId', 'type', 'genre'])->flatMap(fn ($types) => $types->flatMap(fn ($genres, $type) =>
                        $genres->map(fn ($items, $genre) => [$items->first()['cite'], $type, $genre, $items->sum('places')])->values()
                    ))->values()->all()),
            ]),
        ];

        $canMaintenance = $user->hasPermission('hebergement.maintenance.view') && Schema::hasTable((new OrdreTravail)->getTable());
        $orders = $canMaintenance ? OrdreTravail::whereNull('deleted_at')
            ->whereIn('statut', ['en_attente', 'en_cours', 'en_attente_pieces', 'reporte'])
            ->where(fn ($query) => $query->whereNull('cite_id')->orWhereIn('cite_id', (clone $cites)->select('id_cite')))
            ->where(fn ($query) => $query->whereIn('chambre_id', $rooms->modelKeys())
                ->orWhere(fn ($query) => $query->whereNull('chambre_id')->whereIn('cite_id', (clone $cites)->select('id_cite'))))
            ->with(['residence', 'batiment', 'chambre.cite', 'chambre.batiment'])->oldest()->get() : collect();
        $byRoom = $orders->whereIn('type_intervention', ['corrective', 'urgente'])->groupBy('chambre_id');
        foreach (['maintenance' => 'En maintenance', 'hors_service' => 'Hors service'] as $state => $title) {
            $rows = $rooms->where('etat', $state)->map(function ($room) use ($byRoom) {
                $orders = $byRoom->get($room->getKey(), collect());
                $first = $orders->first();

                return [$room->cite->name, $room->batiment?->name ?? '—', $room->numero_chambre,
                    $orders->pluck('numero_ot')->filter()->implode(', ') ?: '—', $first?->cause ?: ($first?->titre ?: 'Non renseigné'),
                    $first?->created_at ? max(0, (int) $first->created_at->diffInDays(now())) : 'Non renseigné'];
            })->values()->all();
            $sections[] = $this->section($state, $title, $canMaintenance
                ? 'La durée affichée correspond au temps écoulé depuis l’ouverture du plus ancien OT correctif ou urgent encore ouvert. Sans OT daté, la durée est non renseignée.'
                : 'Le détail des ordres de travail est réservé aux utilisateurs autorisés à consulter la maintenance.', [], [
                $this->table('Chambres '.$title, ['Résidence', 'Bâtiment', 'Chambre', 'OT', 'Cause ou motif', 'Jours depuis ouverture'], $rows),
            ]);
        }

        if ($user->hasPermission('hebergement.equipements.view') && Schema::hasTable((new EquipementAffectation)->getTable())) {
            $equipment = EquipementAffectation::whereNull('returned_at')->whereNotNull('batiment_id')
                ->whereIn('cite_id', (clone $cites)->select('id_cite'))->with(['cite', 'batiment', 'equipement'])->get();
            $rated = $equipment->whereIn('etat', ['bon', 'moyen', 'defectueux'])->sum('quantite');
            $defective = $equipment->where('etat', 'defectueux')->sum('quantite');
            $worn = $equipment->where('etat', 'moyen')->sum('quantite');
            $sections[] = $this->section('equipment', 'État des équipements', 'Indice de vétusté pondéré par les quantités. Bon vaut 0, Moyen vaut 0,5 et Défectueux vaut 1.', [
                'Unités évaluées' => $rated,
                ...($rated ? ['Indice de vétusté (%)' => round(100 * ($defective + 0.5 * $worn) / $rated, 1)] : []),
            ], [
                $this->table('État des unités', ['État', 'Unités'], $equipment->groupBy('etat')
                    ->map(fn ($items, $state) => [$this->equipmentState($state), $items->sum('quantite')])->values()->all(), 'distribution'),
                $this->table('Équipements par bâtiment', ['Résidence', 'Bâtiment', 'Équipement', 'État', 'Quantité'], $equipment->map(fn ($row) => [
                    $row->cite?->name ?? '—', $row->batiment?->name ?? '—', $row->equipement?->name ?? '—',
                    $this->equipmentState($row->etat), $row->quantite,
                ])->all()),
            ]);
        }

        if ($canMaintenance) {
            $upcoming = $orders->where('type_intervention', 'preventive')->map(function ($order) {
                $date = $order->date_debut_intervention?->gte(today())
                    ? $order->date_debut_intervention
                    : $order->date_echeance;
                return $date && $date->gte(today()) ? [$date, $order] : null;
            })->filter()->sortBy(fn ($item) => $item[0])->values();
            $sections[] = $this->section('preventive', 'Contrôles préventifs', 'Ordres préventifs ouverts dont la date d’intervention ou l’échéance est à venir.', [], [
                $this->table('Calendrier des contrôles', ['Date', 'Résidence', 'Bâtiment', 'Chambre', 'OT', 'Intervention', 'Statut'], $upcoming->map(fn ($item) => [
                    $item[0]->format('d/m/Y'), $item[1]->residence?->name ?? $item[1]->chambre?->cite?->name ?? '—',
                    $item[1]->batiment?->name ?? $item[1]->chambre?->batiment?->name ?? '—', $item[1]->chambre?->numero_chambre ?? '—',
                    $item[1]->numero_ot ?? '—', $item[1]->titre ?? '—', $item[1]->statut_label ?? '—',
                ])->all()),
            ]);
        }

        return $sections;
    }

    private function roomType(Chambre $room): string
    {
        $type = $room->typeChambre?->name ?? 'Non renseigné';

        return $room->pmr ? $type.' · PMR' : $type;
    }

    private function equipmentState(?string $state): string
    {
        return ['bon' => 'Bon', 'moyen' => 'Moyen', 'defectueux' => 'Défectueux'][$state] ?? 'Non renseigné';
    }

    private function section(string $tab, string $title, string $note, array $metrics, array $tables): array
    {
        return compact('tab', 'title', 'note', 'metrics', 'tables') + ['unavailable' => false];
    }

    private function table(string $title, array $headers, array $rows, string $kind = 'detail'): array
    {
        return compact('title', 'headers', 'rows', 'kind');
    }
}
