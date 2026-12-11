<?php

namespace App\Http\Services\ProcesVerbaux;

use App\Models\ProcesVerbal;
use App\Models\ProcesVerbalImport;
use App\Support\NomEtudiant;
use App\Support\SimpleXlsx;
use App\Support\UserFacingErrors;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Import d'une liste de procès-verbal (.xlsx ou .csv) pour une ou plusieurs campagnes, sous un titre : une ligne par étudiant, colonnes
 * matricule, civilité, nom, prénoms, filière, niveau, rang, moyenne, % d'UE validées, crédits validés (sur 60), année. Les lignes rejoignent la liste globale ;
 * la liste peut être retirée d'un bloc depuis l'historique. Un étudiant ne figure qu'une fois par campagne et par année :
 * une ligne déjà présente (même fichier ou autre liste de l'une des campagnes) est refusée. Les lignes invalides sont signalées
 * sans bloquer les autres (docs/notes/proces-verbaux.md).
 */
class ImportProcesVerbaux
{
    /** Nombre maximal de lignes de données par fichier. */
    public const MAX_LIGNES = 10000;

    /** En-têtes du modèle, dans l'ordre, et clé interne de chaque colonne. */
    public const COLONNES = [
        'matricule' => 'Matricule',
        'civilite' => 'Civilité',
        'nom' => 'Nom étudiant',
        'prenoms' => 'Prénoms étudiant',
        'filiere' => 'Filière',
        'niveau' => 'Niveau',
        'rang' => 'Rang',
        'moyenne' => 'Moyenne',
        'pourcentage_ue' => '% d’UE validées',
        'credits_valides' => 'Crédits validés',
        'annee' => 'Année',
    ];

    /** Civilités enregistrées (libellés de la table `genre`) et valeurs acceptées pour chacune (après normalisation). */
    public const CIVILITES = [
        'Homme' => ['homme', 'h', 'm', 'mr', 'monsieur', 'masculin', 'garcon'],
        'Femme' => ['femme', 'f', 'mme', 'mlle', 'madame', 'mademoiselle', 'feminin', 'fille'],
    ];

    /** Nombre de crédits d'une année académique. */
    public const CREDITS_ANNUELS = 60;

    /** Autres en-têtes acceptés (après normalisation), en plus de ceux du modèle. */
    private const ALIAS = [
        'civilite' => 'civilite', 'genre' => 'civilite', 'sexe' => 'civilite',
        'nom' => 'nom', 'nom_etudiant' => 'nom', 'noms' => 'nom', 'nom_de_l_etudiant' => 'nom',
        'prenom' => 'prenoms', 'prenoms' => 'prenoms', 'prenom_etudiant' => 'prenoms', 'prenoms_etudiant' => 'prenoms',
        'filiere' => 'filiere', 'niveau' => 'niveau', 'niveau_d_etude' => 'niveau', 'niveau_etude' => 'niveau',
        'rang' => 'rang', 'classement' => 'rang', 'moyenne' => 'moyenne', 'moyenne_generale' => 'moyenne',
        'ue_validees' => 'pourcentage_ue', 'd_ue_validees' => 'pourcentage_ue', 'due_validees' => 'pourcentage_ue',
        'pourcentage_ue' => 'pourcentage_ue', 'pourcentage_d_ue_validees' => 'pourcentage_ue', 'pct_ue_validees' => 'pourcentage_ue',
        'credits' => 'credits_valides', 'credits_valides' => 'credits_valides', 'nombre_de_credits_valides' => 'credits_valides', 'nb_credits_valides' => 'credits_valides',
        'annee' => 'annee', 'annee_academique' => 'annee', 'annee_universitaire' => 'annee',
    ];

    /**
     * Crée la liste importée, rattachée aux campagnes choisies, et ses lignes valides (aucune liste n'est créée si aucune
     * ligne n'est valide).
     *
     * @param  list<string>  $campagneIds
     * @return array{import: ProcesVerbalImport|null, ajoutees: int, refusees: list<string>}
     */
    public function importer(UploadedFile $fichier, string $titre, array $campagneIds, ?string $admin): array
    {
        $campagneIds = array_values(array_unique($campagneIds));
        $lignes = $this->lire($fichier);
        // Lignes déjà présentes pour l'une des campagnes (autres listes importées) : matricule|année => titre de la liste.
        $existants = ProcesVerbal::query()->with('import:id_import,titre')
            ->whereIn('import_id', DB::table(ProcesVerbalImport::TABLE_CAMPAGNES)->select('import_id')->whereIn('campagne_id', $campagneIds))
            ->whereIn('annee', collect($lignes)->pluck('donnees.annee')->filter()->unique()->values())
            ->get(['import_id', 'matricule', 'annee'])
            ->mapWithKeys(fn (ProcesVerbal $pv) => [$this->cle($pv->matricule, $pv->annee) => (string) $pv->import?->titre]);
        $portee = count($campagneIds) > 1 ? 'd’une des campagnes choisies' : 'de cette campagne';

        $vues = [];
        $refusees = [];
        $aEnregistrer = [];
        foreach ($lignes as ['numero' => $numero, 'donnees' => $donnees, 'erreurs' => $erreurs]) {
            if ($erreurs) {
                $refusees[] = 'Ligne '.$numero.' : '.implode(' ', $erreurs);

                continue;
            }
            $cle = $this->cle($donnees['matricule'], $donnees['annee']);
            if (isset($vues[$cle])) {
                $refusees[] = 'Ligne '.$numero.' : le matricule '.$donnees['matricule'].' figure déjà ligne '.$vues[$cle].' pour l’année '.$donnees['annee'].'.';

                continue;
            }
            if ($existants->has($cle)) {
                $refusees[] = 'Ligne '.$numero.' : le matricule '.$donnees['matricule'].' figure déjà pour l’année '.$donnees['annee']
                    .' dans la liste « '.$existants[$cle].' » '.$portee.' (retirez-la de l’historique pour la remplacer).';

                continue;
            }
            $vues[$cle] = $numero;
            $aEnregistrer[] = $donnees;
        }

        if (! $aEnregistrer) {
            return ['import' => null, 'ajoutees' => 0, 'refusees' => $refusees];
        }

        $import = DB::transaction(function () use ($aEnregistrer, $fichier, $titre, $campagneIds, $admin) {
            $import = ProcesVerbalImport::create([
                'titre' => $titre,
                'fichier' => mb_substr($fichier->getClientOriginalName(), 0, 255),
                'importe_par' => $admin,
            ]);
            $import->campagnes()->attach($campagneIds);
            $maintenant = now();
            foreach (array_chunk($aEnregistrer, 500) as $paquet) {
                ProcesVerbal::insert(array_map(fn (array $donnees) => $donnees + [
                    'id_proces_verbal' => (string) Str::uuid(),
                    'import_id' => $import->id_import,
                    'created_at' => $maintenant,
                    'updated_at' => $maintenant,
                ], $paquet));
            }

            return $import;
        });

        return ['import' => $import, 'ajoutees' => count($aEnregistrer), 'refusees' => $refusees];
    }

    /**
     * Lignes du fichier, normalisées et contrôlées.
     *
     * @return list<array{numero: int, donnees: array<string, mixed>, erreurs: list<string>}>
     */
    private function lire(UploadedFile $fichier): array
    {
        try {
            $lignes = SimpleXlsx::read($fichier);
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw ValidationException::withMessages(['fichier' => UserFacingErrors::caught($e)]);
        }
        if (! $lignes) {
            throw ValidationException::withMessages(['fichier' => 'Le fichier ne contient aucune ligne de données.']);
        }
        if (count($lignes) > self::MAX_LIGNES) {
            throw ValidationException::withMessages(['fichier' => 'Le fichier dépasse '.number_format(self::MAX_LIGNES, 0, ',', ' ').' lignes : découpez-le en plusieurs fichiers.']);
        }

        $alias = self::ALIAS;
        foreach (self::COLONNES as $cle => $entete) {
            $alias[self::slug($entete)] = $cle;
        }
        $correspondance = [];
        foreach (array_keys($lignes[0]) as $entete) {
            $slug = self::slug((string) $entete);
            if (isset($alias[$slug])) {
                $correspondance[$entete] = $alias[$slug];
            }
        }
        $manquantes = array_diff_key(self::COLONNES, array_flip($correspondance));
        if ($manquantes) {
            throw ValidationException::withMessages(['fichier' => 'Colonne(s) manquante(s) : '.implode(', ', $manquantes).'. Téléchargez le modèle et conservez ses en-têtes.']);
        }

        $resultat = [];
        foreach ($lignes as $index => $ligne) {
            $brut = [];
            foreach ($correspondance as $entete => $cle) {
                $brut[$cle] = trim((string) ($ligne[$entete] ?? ''));
            }
            // Ligne 1 = en-têtes.
            $resultat[] = ['numero' => $index + 2] + $this->controler($brut);
        }

        return $resultat;
    }

    /**
     * @param  array<string, string>  $brut
     * @return array{donnees: array<string, mixed>, erreurs: list<string>}
     */
    private function controler(array $brut): array
    {
        $erreurs = [];
        $donnees = [];

        $donnees['matricule'] = mb_strtoupper((string) preg_replace('/\s+/u', '', $brut['matricule']));
        if ($donnees['matricule'] === '') {
            $erreurs[] = 'Le matricule est obligatoire.';
        } elseif (mb_strlen($donnees['matricule']) > 50) {
            $erreurs[] = 'Le matricule ne doit pas dépasser 50 caractères.';
        }

        $donnees['civilite'] = self::civilite($brut['civilite']);
        if ($brut['civilite'] === '') {
            $erreurs[] = 'La civilité est obligatoire.';
        } elseif ($donnees['civilite'] === null) {
            $erreurs[] = 'La civilité doit être Homme ou Femme (M., Mme et Mlle acceptés).';
        }

        foreach (['nom' => ['le nom', 100], 'prenoms' => ['les prénoms', 150], 'filiere' => ['la filière', 150], 'niveau' => ['le niveau', 100]] as $cle => [$libelle, $max]) {
            $valeur = $cle === 'nom' ? NomEtudiant::normaliserNom($brut[$cle]) : NomEtudiant::nettoyer($brut[$cle]);
            if ($valeur === '') {
                $erreurs[] = 'Renseignez '.$libelle.'.';
            } elseif (mb_strlen($valeur) > $max) {
                $erreurs[] = Str::ucfirst($libelle).' ne doit pas dépasser '.$max.' caractères.';
            }
            $donnees[$cle] = $valeur;
        }

        // Rang : « 3 », « 3e », « 1er », « 2 ex » acceptés ; facultatif.
        $donnees['rang'] = null;
        if ($brut['rang'] !== '') {
            if (preg_match('/^(\d+)(?:[.,]0+)?\s*(?:er|ère|re|e|ème|eme|ex|ex aequo|ex-aequo)?\.?$/iu', $brut['rang'], $m) && (int) $m[1] >= 1) {
                $donnees['rang'] = (int) $m[1];
            } else {
                $erreurs[] = 'Le rang doit être un nombre entier supérieur ou égal à 1.';
            }
        }

        $moyenne = self::nombre($brut['moyenne']);
        if ($brut['moyenne'] === '') {
            $erreurs[] = 'La moyenne est obligatoire.';
        } elseif ($moyenne === null || $moyenne < 0 || $moyenne > 20) {
            $erreurs[] = 'La moyenne doit être un nombre compris entre 0 et 20.';
        }
        $donnees['moyenne'] = $moyenne === null ? null : round($moyenne, 2);

        // % d'UE validées : « 85 », « 85 % », ou 0,85 (cellule Excel au format pourcentage).
        $pourcentage = self::nombre(str_replace('%', '', $brut['pourcentage_ue']));
        if ($pourcentage !== null && ! str_contains($brut['pourcentage_ue'], '%') && $pourcentage > 0 && $pourcentage < 1) {
            $pourcentage *= 100;
        }
        if ($brut['pourcentage_ue'] === '') {
            $erreurs[] = 'Le % d’UE validées est obligatoire.';
        } elseif ($pourcentage === null || $pourcentage < 0 || $pourcentage > 100) {
            $erreurs[] = 'Le % d’UE validées doit être compris entre 0 et 100.';
        }
        $donnees['pourcentage_ue'] = $pourcentage === null ? null : round($pourcentage, 2);

        // Crédits validés : « 48 » ou « 48/60 », entier entre 0 et 60.
        $credits = self::nombre((string) preg_replace('/\s*\/\s*'.self::CREDITS_ANNUELS.'\s*$/', '', $brut['credits_valides']));
        if ($brut['credits_valides'] === '') {
            $erreurs[] = 'Le nombre de crédits validés est obligatoire.';
        } elseif ($credits === null || $credits < 0 || $credits > self::CREDITS_ANNUELS || floor($credits) !== $credits) {
            $erreurs[] = 'Le nombre de crédits validés doit être un entier compris entre 0 et '.self::CREDITS_ANNUELS.'.';
        }
        $donnees['credits_valides'] = $credits === null ? null : (int) $credits;

        $donnees['annee'] = self::annee($brut['annee']);
        if ($brut['annee'] === '') {
            $erreurs[] = 'L’année est obligatoire.';
        } elseif ($donnees['annee'] === null) {
            $erreurs[] = 'L’année doit être une année académique au format 2025-2026.';
        }

        return ['donnees' => $donnees, 'erreurs' => $erreurs];
    }

    /** « Homme », « M. », « Monsieur », « Masculin » → Homme ; « Femme », « Mme », « Mlle », « Féminin » → Femme ; sinon null. */
    public static function civilite(?string $valeur): ?string
    {
        $valeur = Str::slug((string) $valeur, '');

        return collect(self::CIVILITES)->search(fn (array $valeurs) => in_array($valeur, $valeurs, true)) ?: null;
    }

    /** Nombre saisi avec une virgule ou un point décimal, ou null. */
    private static function nombre(string $valeur): ?float
    {
        $valeur = str_replace([' ', "\u{00A0}", "\u{202F}", ','], ['', '', '', '.'], trim($valeur));

        return is_numeric($valeur) ? (float) $valeur : null;
    }

    /** « 2025-2026 », « 2025/2026 » ou « 2025 - 2026 » → « 2025-2026 » (années consécutives), sinon null. */
    public static function annee(string $valeur): ?string
    {
        if (! preg_match('/^\s*(\d{4})\s*[-\/–]\s*(\d{4})\s*$/u', $valeur, $m) || (int) $m[2] !== (int) $m[1] + 1) {
            return null;
        }

        return $m[1].'-'.$m[2];
    }

    private static function slug(string $entete): string
    {
        $entete = preg_replace('/^\xEF\xBB\xBF/', '', $entete);

        return Str::slug(str_replace(['%', '’', "'"], ['', ' ', ' '], $entete), '_');
    }

    private function cle(?string $matricule, ?string $annee): string
    {
        return mb_strtoupper((string) $matricule).'|'.$annee;
    }
}
