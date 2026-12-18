<?php

namespace App\Http\Services;

use App\Http\Requests\EtudiantRequest;
use App\Models\Campagne;
use App\Models\Document;
use App\Models\Filiere;
use App\Models\Genre;
use App\Models\groupeSanguin;
use App\Models\NiveauEtude;
use App\Models\Region;
use App\Models\Ville;

class AdmissionFormulaire
{
    public function donnees(): array
    {
        return $this->construire(Campagne::depotsAdmissionOuverts()
            ->with('documentCampagnes.documents')
            ->orderByDesc('created_at')
            ->first());
    }

    /** Mêmes données pour une campagne donnée, même close (demande par dérogation, `DemandeParDerogation`). */
    public function donneesPour(Campagne $campagne): array
    {
        return $this->construire($campagne->loadMissing('documentCampagnes.documents'));
    }

    private function construire(?Campagne $campagne): array
    {
        $options = fn ($items, string $cle = 'id') => $items
            ->map(fn ($item) => ['id' => (string) $item->{$cle}, 'libelle' => (string) $item->name])
            ->values();

        $piece = fn (Document $document, bool $requis, bool $bachelier = false) => [
            'slug' => $document->slug,
            'nom' => $document->name,
            'requis' => $requis,
            // Pièce demandée aux seuls nouveaux bacheliers (niveau précédent : Terminale).
            'bachelier' => $bachelier,
            'formats' => EtudiantRequest::formatsAcceptes($document),
        ];
        $releve = \App\Support\ReleveNotesBac::document();
        $documents = $campagne
            ? $campagne->documentCampagnes
                ->flatMap(fn ($lien) => $lien->documents)
                ->unique('id_document')
                ->reject(fn (Document $document) => $document->slug === \App\Support\ReleveNotesBac::SLUG)
                ->sortBy('ordre_affiche')
                ->map(fn (Document $document) => $piece($document, (bool) $document->champs_requis))
                // Relevé de notes du bac : exigé des nouveaux bacheliers, quels que soient les documents de la campagne.
                ->when($releve, fn ($liste) => $liste->push($piece($releve, true, true)))
                ->values()
            : [];

        $dateLimite = $campagne?->periode_fin;
        if ($dateLimite && $campagne->date_echeance_demande?->lt($dateLimite)) {
            $dateLimite = $campagne->date_echeance_demande;
        }

        return [
            'campagne' => $campagne ? [
                'id' => $campagne->id_campagne,
                'annee' => $campagne->annee_campagne,
                'dateLimite' => $dateLimite?->format('d/m/Y'),
            ] : null,
            'documents' => $documents,
            'genres' => $options(Genre::all()),
            // Documents obligatoires de la campagne (à défaut, les types de pièce d'identité du référentiel).
            'typesPiece' => app(\App\Http\Services\PiecesIdentiteDemande::class)->options($campagne),
            'groupesSanguins' => $options(groupeSanguin::all()),
            // `terminale` : retirée de la liste « niveau actuel » ; en niveau précédent, la moyenne devient la note au bac.
            'niveaux' => NiveauEtude::ordonnes()->get()
                ->map(fn ($niveau) => [
                    'id' => (string) $niveau->id_niveau_etude,
                    'libelle' => (string) $niveau->name,
                    'terminale' => \App\Http\Services\Eligibilite\CriteresCampagne::niveauSansAgeMax($niveau->name, $niveau->abreviation ?? null),
                ])
                ->values(),
            'filieres' => $options(Filiere::orderBy('name')->get(), 'id_filiere'),
            'regions' => $options(Region::orderBy('name')->get()),
            // Toutes les villes d'un coup : la liste admin/list/city est réservée aux administrateurs.
            'villes' => Ville::orderBy('name')->get(['id', 'name', 'region_id'])
                ->map(fn ($ville) => ['id' => (string) $ville->id, 'libelle' => (string) $ville->name, 'region' => (string) $ville->region_id])
                ->values(),
        ];
    }
}
