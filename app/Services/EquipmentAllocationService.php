<?php

namespace App\Services;

use App\Models\{Equipement, EquipementAffectation, Cite, Batiment, Chambre};
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class EquipmentAllocationService
{
    public function allocate(array $data, ?string $actor): EquipementAffectation
    {
        return DB::transaction(function () use ($data, $actor) {
            $equipment = Equipement::whereKey($data['equipement_id'])->lockForUpdate()->firstOrFail();
            Cite::whereKey($data['cite_id'])->firstOrFail();
            $building = !empty($data['batiment_id']) ? Batiment::whereKey($data['batiment_id'])->where('cite_id', $data['cite_id'])->first() : null;
            if (!empty($data['batiment_id']) && !$building) throw ValidationException::withMessages(['batiment_id' => 'Ce bâtiment ne fait pas partie de la cité sélectionnée.']);
            if (!empty($data['chambre_id']) && (!$building || !Chambre::whereKey($data['chambre_id'])->where('batiment_id', $building->getKey())->where('cite_id', $data['cite_id'])->exists())) {
                throw ValidationException::withMessages(['chambre_id' => 'Choisissez une chambre du bâtiment sélectionné.']);
            }
            if ((int) $data['quantite'] < 1) {
                throw ValidationException::withMessages(['quantite' => 'Indiquez au moins une unité.']);
            }
            $this->ensureStock($equipment, (int) $data['quantite'], 'quantite');
            $allocation = EquipementAffectation::create($data + ['created_by' => $actor]);
            $this->movement($equipment, 'exit', $allocation->quantite, self::motif('exit', $allocation), $actor);
            return $allocation;
        });
    }

    public function allocateToLocation(array $data, ?string $actor): int
    {
        return DB::transaction(function () use ($data, $actor) {
            Equipement::whereKey($data['equipement_id'])->lockForUpdate()->firstOrFail();
            Cite::whereKey($data['cite_id'])->firstOrFail();

            $building = $data['batiment_id'] ?? null;
            $room = $data['chambre_id'] ?? null;
            if ($building && !Batiment::whereKey($building)->where('cite_id', $data['cite_id'])->exists()) {
                throw ValidationException::withMessages(['batiment_id' => 'Ce bâtiment ne fait pas partie de la cité sélectionnée.']);
            }
            if ($room && (!$building || !Chambre::whereKey($room)->where('batiment_id', $building)->where('cite_id', $data['cite_id'])->exists())) {
                throw ValidationException::withMessages(['chambre_id' => 'Choisissez une chambre du bâtiment sélectionné.']);
            }

            $rooms = Chambre::query()->where('chambre.cite_id', $data['cite_id'])
                ->whereNotNull('numero_chambre')
                ->whereHas('batiment', fn ($query) => $query->where('batiment.cite_id', $data['cite_id']))
                ->when($building, fn ($query) => $query->where('chambre.batiment_id', $building))
                ->when($room, fn ($query) => $query->whereKey($room))
                ->whereDoesntHave('equipementAffectations', fn ($query) => $query
                    ->where('equipement_id', $data['equipement_id'])->whereNull('returned_at'))
                ->orderBy('id_chambre')->lockForUpdate()->pluck('id_chambre');

            if ($rooms->isEmpty()) {
                throw ValidationException::withMessages([
                    $room ? 'chambre_id' : ($building ? 'batiment_id' : 'cite_id') => 'Aucune chambre à équiper dans cette sélection.',
                ]);
            }

            $this->allocateToRooms(
                $data['equipement_id'],
                $rooms->map(fn ($id) => ['chambre_id' => $id, 'quantite' => (int) $data['quantite']])->all(),
                $data['etat'],
                $data['notes'] ?? null,
                $actor,
                stockField: 'quantite',
            );

            return $rooms->count();
        }, 3);
    }

    public function allocateToAvailableRooms(string $equipmentId, string $condition, ?string $notes, ?string $actor): int
    {
        return DB::transaction(function () use ($equipmentId, $condition, $notes, $actor) {
            Equipement::whereKey($equipmentId)->lockForUpdate()->firstOrFail();
            $rooms = Chambre::query()
                ->where('etat', 'disponible')
                ->where('statut', 'actif')
                ->whereNotNull('numero_chambre')
                ->whereHas('cite', fn ($query) => $query->whereIn('statut', Cite::STATUTS_ACTIFS))
                ->whereHas('batiment', fn ($query) => $query->where('statut', 'actif')->whereColumn('batiment.cite_id', 'chambre.cite_id'))
                ->whereDoesntHave('equipementAffectations', fn ($query) => $query
                    ->where('equipement_id', $equipmentId)->whereNull('returned_at'))
                ->orderBy('id_chambre')
                ->lockForUpdate()
                ->pluck('id_chambre');

            if ($rooms->isEmpty()) {
                throw ValidationException::withMessages(['toutes_chambres' => 'Aucune chambre disponible ne reste à équiper.']);
            }

            $this->allocateToRooms(
                $equipmentId,
                $rooms->map(fn ($id) => ['chambre_id' => $id, 'quantite' => 1])->all(),
                $condition,
                $notes,
                $actor,
            );

            return $rooms->count();
        }, 3);
    }

    public function allocateToRooms(string $equipmentId, array $destinations, string $condition, ?string $notes, ?string $actor, string $stockField = 'destinations'): void
    {
        DB::transaction(function () use ($equipmentId, $destinations, $condition, $notes, $actor, $stockField) {
            $equipment = Equipement::whereKey($equipmentId)->lockForUpdate()->firstOrFail();
            $this->ensureStock($equipment, array_sum(array_column($destinations, 'quantite')), $stockField);

            $rooms = Chambre::whereKey(array_column($destinations, 'chambre_id'))->get()->keyBy('id_chambre');
            foreach ($destinations as $index => $destination) {
                $room = $rooms->get($destination['chambre_id']);
                if (!$room || !$room->cite_id || !$room->batiment_id) {
                    throw ValidationException::withMessages([
                        "destinations.$index.chambre_id" => 'Choisissez une chambre rattachée à une cité et à un bâtiment.',
                    ]);
                }

                $this->allocate([
                    'equipement_id' => $equipmentId,
                    'cite_id' => $room->cite_id,
                    'batiment_id' => $room->batiment_id,
                    'chambre_id' => $room->getKey(),
                    'quantite' => $destination['quantite'],
                    'etat' => $condition,
                    'notes' => $notes,
                ], $actor);
            }
        }, 3);
    }

    private function ensureStock(Equipement $equipment, int $requested, string $field): void
    {
        $available = max(0, (int) $equipment->stock_actuel);
        if ($requested > $available) {
            throw ValidationException::withMessages([
                $field => "Stock insuffisant. Quantité demandée : $requested. Quantité disponible : $available.",
            ]);
        }
    }

    public function returnToStock(EquipementAffectation $allocation, ?string $actor): void
    {
        DB::transaction(function () use ($allocation, $actor) {
            $equipment = Equipement::whereKey($allocation->equipement_id)->lockForUpdate()->firstOrFail();
            $allocation = EquipementAffectation::whereKey($allocation->id)->lockForUpdate()->firstOrFail();
            if ($allocation->returned_at) return;
            if ($allocation->etat !== 'bon') throw ValidationException::withMessages(['etat' => 'Remettez le matériel en bon état avant de le réintégrer au stock disponible.']);
            $this->movement($equipment, 'entry', $allocation->quantite, self::motif('entry', $allocation), $actor);
            $allocation->update(['returned_at' => now()]);
        });
    }

    /** Motif lisible d'un mouvement lié à une affectation : sortie vers un emplacement ou retour en stock. */
    public static function motif(string $type, EquipementAffectation $allocation): string
    {
        return ($type === 'exit' ? 'Affectation : ' : 'Retour en stock depuis : ').self::emplacement($allocation);
    }

    /** Emplacement d'une affectation, ex. « Cité A · Bâtiment B · Chambre 12 ». */
    public static function emplacement(EquipementAffectation $allocation): string
    {
        $allocation->loadMissing(['cite', 'batiment', 'chambre']);
        $parties = array_filter([
            $allocation->cite?->name,
            $allocation->batiment ? ($allocation->batiment->name ?: $allocation->batiment->code) : null,
            $allocation->chambre?->numero_chambre ? 'Chambre '.$allocation->chambre->numero_chambre : null,
        ]);

        return $parties ? implode(' · ', $parties) : 'emplacement non renseigné';
    }

    /**
     * Motifs enregistrés avant la correction (« Affectation au parc <uuid> », « Retour du parc <uuid> ») :
     * l'identifiant technique est remplacé par l'emplacement de l'affectation.
     *
     * @param  iterable<string|null>  $motifs
     * @return array<string, string>  motif d'origine => motif lisible
     */
    public static function motifsLisibles(iterable $motifs): array
    {
        $anciens = [];
        foreach ($motifs as $motif) {
            if ($motif && preg_match('/^(Affectation au|Retour du) parc ([0-9a-f-]{20,})$/i', $motif, $m)) {
                $anciens[$motif] = [str_starts_with($m[1], 'Affectation') ? 'exit' : 'entry', $m[2]];
            }
        }
        if (! $anciens) {
            return [];
        }

        $affectations = EquipementAffectation::with(['cite', 'batiment', 'chambre'])
            ->whereKey(array_unique(array_column($anciens, 1)))->get()->keyBy('id');

        return array_map(function (array $ancien) use ($affectations) {
            [$type, $id] = $ancien;
            $affectation = $affectations->get($id);

            return $affectation ? self::motif($type, $affectation) : ($type === 'exit' ? 'Affectation à un emplacement supprimé' : 'Retour en stock depuis un emplacement supprimé');
        }, $anciens);
    }

    public function movement(Equipement $equipment, string $type, float $quantity, ?string $reason, ?string $actor): void
    {
        if (!$equipment->mouvements()->exists() && (float) $equipment->stock_initial > 0) {
            $equipment->mouvements()->create(['type' => 'entry', 'quantity' => $equipment->stock_initial, 'reason' => 'Reprise du stock initial', 'created_by' => $actor]);
        }
        $equipment->mouvements()->create(['type' => $type, 'quantity' => $quantity, 'reason' => $reason, 'created_by' => $actor]);
        $equipment->updateStockActuel();
    }
}
