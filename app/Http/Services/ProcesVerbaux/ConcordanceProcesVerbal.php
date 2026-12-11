<?php

namespace App\Http\Services\ProcesVerbaux;

use App\Http\Services\Eligibilite\CriteresCampagne;
use App\Models\DemandeEtudiant;
use App\Models\Etudiant;
use App\Models\Filiere;
use App\Models\ProcesVerbal;
use App\Models\ProcesVerbalImport;
use App\Support\NomEtudiant;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Concordance d'une demande avec le procès-verbal de délibération (docs/notes/proces-verbaux.md) : les valeurs saisies par
 * l'étudiant sont comparées à sa ligne du PV, retrouvée par le **matricule** parmi les listes rattachées à la campagne
 * de la demande.
 *
 * Valeurs comparées : matricule (clé du croisement), civilité, nom et prénoms, filière, niveau (niveau précédent de la
 * demande), moyenne et crédits validés. Une valeur absente du PV (liste importée avant l'ajout de la colonne) n'est pas
 * comparée ; une valeur non renseignée par l'étudiant alors que le PV en porte une est un écart.
 *
 * Pas de contrôle (null) : étudiant sans matricule, étudiant venant de la Terminale (nouveau bachelier, absent des PV
 * universitaires), aucune ligne du PV pour ce matricule dans la campagne (aucun PV importé, ou étudiant absent).
 */
class ConcordanceProcesVerbal
{
    /** Lignes du PV par campagne puis par matricule : une seule lecture quand une liste de demandes est évaluée. */
    private array $lignesLues = [];

    /** Libellés des filières (nom et code) par identifiant. */
    private array $filieres = [];

    /**
     * @return array{import: ?string, annee: ?string, ecarts: list<array{champ: string, etudiant: string, pv: string}>}|null
     */
    public function comparer(Etudiant $etudiant, DemandeEtudiant $demande): ?array
    {
        $pv = $this->ligne($etudiant, $demande);
        if ($pv === null) {
            return null;
        }
        $precedent = $demande->niveauEtudiantPrecedent;

        $ecarts = [];
        $ajouter = function (string $champ, ?string $saisie, string $valeurPv) use (&$ecarts) {
            $ecarts[] = ['champ' => $champ, 'etudiant' => $saisie ?? 'non renseigné', 'pv' => $valeurPv];
        };

        if ($pv->civilite !== null && $pv->civilite !== '') {
            $genre = $etudiant->genre?->name;
            if (ImportProcesVerbaux::civilite($genre) !== ImportProcesVerbaux::civilite($pv->civilite)) {
                $ajouter('Civilité', $genre ?: null, $pv->civilite);
            }
        }

        $nomPv = NomEtudiant::composer($pv->nom, $pv->prenoms);
        $parties = NomEtudiant::parties($etudiant->nom ?? null, $etudiant->prenoms ?? null, $etudiant->name);
        $nomEtudiant = NomEtudiant::composer($parties['nom'], $parties['prenoms']);
        if ($nomPv !== '' && $this->mots($nomEtudiant) !== $this->mots($nomPv)) {
            $ajouter('Nom et prénoms', $nomEtudiant !== '' ? $nomEtudiant : null, $nomPv);
        }

        if (filled($pv->filiere)) {
            $libelles = $this->libellesFiliere($demande->filiere_code);
            if (! $this->correspond($pv->filiere, $libelles)) {
                $ajouter('Filière', $libelles[0] ?? null, $pv->filiere);
            }
        }

        if (filled($pv->niveau)) {
            $libelles = array_values(array_filter([$precedent?->name, $precedent?->abreviation ?? null], 'filled'));
            if (! $this->correspond($pv->niveau, $libelles)) {
                $ajouter('Niveau', $libelles[0] ?? null, $pv->niveau);
            }
        }

        if ($pv->moyenne !== null) {
            $moyenne = is_numeric($demande->moyenne) ? (float) $demande->moyenne : null;
            if ($moyenne === null || abs($moyenne - (float) $pv->moyenne) >= 0.005) {
                $ajouter('Moyenne', $moyenne === null ? null : self::texte($moyenne).'/20', self::texte((float) $pv->moyenne).'/20');
            }
        }

        if ($pv->credits_valides !== null) {
            $credits = is_numeric($demande->credit_valider) ? (float) $demande->credit_valider : null;
            if ($credits === null || abs($credits - (float) $pv->credits_valides) >= 0.005) {
                $max = '/'.DemandeEtudiant::CREDITS_PAR_AN;
                $ajouter('Crédits validés', $credits === null ? null : self::texte($credits).$max, $pv->credits_valides.$max);
            }
        }

        return ['import' => $pv->titre_import, 'annee' => $pv->annee, 'ecarts' => $ecarts];
    }

    /**
     * Ligne du PV de l'étudiant pour la campagne de la demande (matricule), aussi lue par le classement (rang du PV,
     * catégorie C2) ; null sans matricule, pour un étudiant venant de la Terminale ou absent des PV de la campagne.
     * Plusieurs années pour un même matricule : celle de l'année précédente de la demande, sinon la plus récente.
     */
    public function ligne(Etudiant $etudiant, DemandeEtudiant $demande): ?ProcesVerbal
    {
        $matricule = self::matricule($etudiant->matricule ?? null);
        $campagne = (string) $demande->campagne_id;
        $precedent = $demande->niveauEtudiantPrecedent;
        if ($matricule === '' || $campagne === ''
            || ($precedent && CriteresCampagne::niveauSansAgeMax($precedent->name, $precedent->abreviation ?? null))) {
            return null;
        }
        $lignes = ($this->lignesLues[$campagne] ??= $this->lire($campagne))->get($matricule);

        return $lignes ? ($lignes->firstWhere('annee', (string) $demande->annee_academique_precedent) ?? $lignes->sortByDesc('annee')->first()) : null;
    }

    /** Matricule comparé comme à l'import du PV : espaces retirés, en majuscules. */
    public static function matricule(?string $matricule): string
    {
        return mb_strtoupper((string) preg_replace('/\s+/u', '', (string) $matricule));
    }

    /** Lignes des listes rattachées à la campagne, groupées par matricule. */
    private function lire(string $campagne): Collection
    {
        if (! Schema::hasTable('proces_verbaux') || ! Schema::hasTable(ProcesVerbalImport::TABLE_CAMPAGNES)) {
            return collect();
        }
        $imports = DB::table(ProcesVerbalImport::TABLE_CAMPAGNES)->where('campagne_id', $campagne)->pluck('import_id');
        if ($imports->isEmpty()) {
            return collect();
        }

        return ProcesVerbal::query()
            ->join('proces_verbaux_imports', 'proces_verbaux_imports.id_import', '=', 'proces_verbaux.import_id')
            ->whereIn('proces_verbaux.import_id', $imports->all())
            ->get(['proces_verbaux.*', 'proces_verbaux_imports.titre as titre_import'])
            ->groupBy(fn (ProcesVerbal $pv) => self::matricule($pv->matricule));
    }

    /** Nom et code de la filière de la demande (`demande.filiere_code` = identifiant de la filière). */
    private function libellesFiliere($id): array
    {
        if (blank($id)) {
            return [];
        }
        if (! array_key_exists((string) $id, $this->filieres)) {
            $filiere = Schema::hasTable('filiere') ? Filiere::query()->whereKey($id)->first(['name', 'code_filiere']) : null;
            $this->filieres[(string) $id] = array_values(array_filter([$filiere?->name, $filiere?->code_filiere], 'filled'));
        }

        return $this->filieres[(string) $id];
    }

    /** Texte du PV égal à l'un des libellés (sans accents, casse, espaces ni ponctuation) : « Licence 2 » = « licence2 ». */
    private function correspond(string $pv, array $libelles): bool
    {
        $cle = $this->cle($pv);

        return collect($libelles)->contains(fn ($libelle) => $this->cle((string) $libelle) === $cle);
    }

    private function cle(string $texte): string
    {
        return (string) preg_replace('/[^a-z0-9]/', '', Str::lower(Str::ascii($texte)));
    }

    /** Mots d'un nom complet, sans accents ni casse, dans l'ordre alphabétique : l'ordre nom / prénoms ne compte pas. */
    private function mots(string $nom): array
    {
        $mots = preg_split('/[^a-z0-9]+/', Str::lower(Str::ascii($nom)), -1, PREG_SPLIT_NO_EMPTY);
        sort($mots);

        return $mots;
    }

    /** Nombre à la française, sans zéros inutiles (12,5 ; 48). */
    private static function texte(float $valeur): string
    {
        return str_replace('.', ',', rtrim(rtrim(number_format($valeur, 2, '.', ''), '0'), '.'));
    }
}
