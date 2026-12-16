<?php

namespace App\Http\Requests;

use App\Http\Services\Eligibilite\CriteresCampagne;
use App\Http\Services\NouvelleDemandeService;
use App\Http\Services\PiecesIdentiteDemande;
use App\Models\Campagne;
use App\Models\DemandeEtudiant;
use App\Models\Etudiant;
use App\Models\NiveauEtude;
use App\Support\NomEtudiant;
use App\Support\ReleveNotesBac;
use App\Support\TypeBac;
use Illuminate\Validation\Rule;

/**
 * Formulaire public de demande d'hébergement (/register, frontedController::postRegister) : mêmes règles qu'EtudiantRequest,
 * mais un étudiant qui a déjà un compte peut déposer une demande à chaque nouvelle campagne s'il saisit
 * l'e-mail et le matricule de son compte.
 */
class DemandeHebergementRequest extends EtudiantRequest
{
    private Etudiant|false|null $compteExistant = false;

    /** Compte existant reconnu par son e-mail et son matricule, ou null pour une première inscription. */
    public function compteExistant(): ?Etudiant
    {
        if ($this->compteExistant === false) {
            $identifiants = array_map(
                fn ($champ) => is_string($valeur = $this->input($champ)) ? $valeur : null,
                ['email', 'matricule', 'telephone'],
            );
            $this->compteExistant = app(NouvelleDemandeService::class)->compteExistant(...$identifiants);
        }

        return $this->compteExistant;
    }

    private ?bool $apresTerminale = null;

    /** Vrai si le niveau précédent saisi est la Terminale (nouveau bachelier). */
    public function apresTerminale(): bool
    {
        return $this->apresTerminale ??= self::estTerminale((string) $this->input('niveau_precedent', ''));
    }

    /**
     * Redoublant si le niveau précédent est le niveau actuel (plus de case à cocher) ;
     * après la Terminale, ni crédits ni matricule : le type de bac (général ou technique), la note au bac (sur 400 ou 480 selon le
     * type, `TypeBac`), la ville et le numéro de table du bac sont demandés ; sinon, aucune de ces informations du bac n'est demandée.
     * L'année académique précédente n'est plus saisie : elle se déduit de celle de la campagne (2026-2027 → 2025-2026).
     */
    protected function prepareForValidation(): void
    {
        parent::prepareForValidation();
        $precedent = (string) $this->input('niveau_precedent', '');
        $donnees = ['redoublement' => $precedent !== '' && $precedent === (string) $this->input('niveau', '') ? 1 : 0];
        // Nom et prénoms saisis séparément ; `name` (« NOM Prénoms ») reste attendu par EtudiantRequest et EtudiantService.
        $nom = NomEtudiant::normaliserNom(is_string($this->input('nom')) ? $this->input('nom') : '');
        $prenoms = NomEtudiant::nettoyer(is_string($this->input('prenoms')) ? $this->input('prenoms') : '');
        $donnees += ['nom' => $nom, 'prenoms' => $prenoms, 'name' => NomEtudiant::composer($nom, $prenoms)];
        $anneeCampagne = $this->campagne()?->annee_campagne;
        if ($anneeCampagne) {
            $donnees['annee_academique_actuel'] = $anneeCampagne;
        }
        if (preg_match('/^(\d{4})-(\d{4})$/', (string) ($anneeCampagne ?? $this->input('annee_academique_actuel', '')), $annee)) {
            $donnees['annee_academique_precedent'] = ($annee[1] - 1).'-'.($annee[2] - 1);
        }
        if ($this->apresTerminale()) {
            $donnees['credit_valider'] = null;
            $donnees['matricule'] = null;
            if (is_string($this->input('num_table_bac'))) {
                $donnees['num_table_bac'] = mb_strtoupper(trim($this->input('num_table_bac')));
            }
        } else {
            $donnees['ville_bac'] = null;
            $donnees['num_table_bac'] = null;
            $donnees['type_bac'] = null;
            // Le relevé de notes du bac n'est demandé qu'à un nouveau bachelier : un fichier envoyé sinon n'est pas enregistré.
            $this->files->remove(ReleveNotesBac::SLUG);
            $this->convertedFiles = null; // cache de allFiles()
        }
        $this->merge($donnees);
    }

    private Campagne|false|null $campagne = false;

    /** Campagne de la demande (champ `id_campagne`). */
    private function campagne(): ?Campagne
    {
        if ($this->campagne === false) {
            $id = $this->input('id_campagne');
            $this->campagne = is_string($id) && $id !== '' ? Campagne::find($id) : null;
        }

        return $this->campagne;
    }

    /** Barème de la note au bac du type choisi ; type absent ou inconnu (refusé par la validation) : le plus grand barème. */
    private function baremeBac(): int
    {
        $type = $this->input('type_bac');

        return in_array($type, TypeBac::valeurs(), true) ? TypeBac::bareme($type) : max(TypeBac::BAREMES);
    }

    /**
     * Note au bac ramenée sur 20 (barème du type de bac) avant l'enregistrement, type de pièce choisi (document obligatoire de la campagne)
     * rattaché au référentiel `type_piece`, puis traitement des saisies libres.
     */
    protected function passedValidation(): void
    {
        if ($this->apresTerminale() && is_numeric($this->input('moyenne'))) {
            $this->merge(['moyenne' => TypeBac::versVingt((float) $this->input('moyenne'), $this->input('type_bac'))]);
        }
        $this->merge(['type_piece_id' => app(PiecesIdentiteDemande::class)->typePieceId($this->campagne(), (string) $this->input('type_piece'))]);
        parent::passedValidation();
    }

    /** Vrai si l'identifiant désigne le niveau Terminale (libellé ou abréviation). */
    public static function estTerminale(?string $niveauId): bool
    {
        $niveau = $niveauId ? NiveauEtude::find($niveauId) : null;

        return $niveau !== null && CriteresCampagne::niveauSansAgeMax($niveau->name, $niveau->abreviation ?? null);
    }

    public function rules()
    {
        $rules = parent::rules();
        $rules['nom'] = ['required', 'string', 'max:100'];
        $rules['prenoms'] = ['required', 'string', 'max:150'];
        // Matricule universitaire obligatoire, sauf après la Terminale (un nouveau bachelier n'en a pas encore : numéro de table au bac).
        // Le champ n'est affiché qu'une fois le niveau précédent choisi.
        $rules['matricule'] = [$this->filled('niveau_precedent') && ! $this->apresTerminale() ? 'required' : 'nullable', 'string', 'max:50', 'unique:etudiants,matricule'];
        // La Terminale n'est pas un niveau d'études « actuel » possible, et le niveau actuel ne peut pas être inférieur au précédent.
        $rules['niveau'] = ['bail', 'required', 'string', 'exists:niveau_etude,id_niveau_etude', function ($attribut, $valeur, $echec) {
            if (self::estTerminale((string) $valeur)) {
                $echec('La Terminale ne peut pas être votre niveau d’étude actuel.');

                return;
            }
            $rangs = NiveauEtude::ordonnes()->pluck('id_niveau_etude')->map(fn ($id) => (string) $id)->flip();
            $actuel = $rangs[(string) $valeur] ?? null;
            $precedent = $rangs[(string) $this->input('niveau_precedent', '')] ?? null;
            if ($actuel !== null && $precedent !== null && $actuel < $precedent) {
                $echec('Le niveau d’étude actuel ne peut pas être inférieur au niveau d’étude précédent.');
            }
        }];
        $rules['niveau_precedent'] = ['required', 'string', 'exists:niveau_etude,id_niveau_etude'];
        // Type de pièce : un des choix proposés par le formulaire (documents obligatoires de la campagne, ou types de pièce).
        $rules['type_piece'] = ['required', 'string', Rule::in(app(PiecesIdentiteDemande::class)->valeursAcceptees($this->campagne()))];
        // Après la Terminale : type de bac obligatoire, note au bac sur son barème (400 en enseignement général, 480 en
        // enseignement technique) et ville du bac obligatoire ; sinon moyenne générale sur 20.
        $rules['type_bac'] = $this->apresTerminale() ? ['required', 'string', Rule::in(TypeBac::valeurs())] : ['nullable'];
        $rules['moyenne'] = $this->apresTerminale()
            ? ['nullable', 'numeric', 'min:1', 'max:'.$this->baremeBac()]
            : ['nullable', 'numeric', 'min:1', 'max:20'];
        $rules['ville_bac'] = $this->apresTerminale() ? ['required', 'string', 'max:150'] : ['nullable'];
        $rules['num_table_bac'] = $this->apresTerminale() ? ['required', 'string', 'max:50'] : ['nullable'];
        // Relevé de notes du bac : obligatoire après la Terminale (document du référentiel, s'il est actif), même si la
        // campagne ne l'a pas retenu ; jamais exigé sinon, même si la campagne le retient.
        unset($rules[ReleveNotesBac::SLUG]);
        if ($releve = ReleveNotesBac::document()) {
            $rules[ReleveNotesBac::SLUG] = $this->apresTerminale()
                ? ['required', 'file', 'max:2048', 'mimes:'.implode(',', ReleveNotesBac::formats($releve))]
                : ['exclude'];
        }
        // Nombre de crédits validés sur l'année précédente (60 crédits par an), pas un pourcentage.
        $rules['credit_valider'] = ['nullable', 'integer', 'min:0', 'max:'.DemandeEtudiant::CREDITS_PAR_AN];
        if ($this->compteExistant()) {
            // Identifiants du compte existant : pas de contrôle d'unicité, le compte est réutilisé tel quel.
            foreach (['telephone', 'email', 'num_piece', 'matricule'] as $champ) {
                $rules[$champ] = collect(is_array($rules[$champ]) ? $rules[$champ] : explode('|', $rules[$champ]))
                    ->reject(fn ($regle) => is_string($regle) && str_starts_with($regle, 'unique:'))
                    ->values()->all();
            }
        }

        return $rules;
    }

    /** Compte reconnu : pas de contrôle d'identité existante (téléphone, pièce) d'EtudiantRequest. */
    public function withValidator($validator): void
    {
        if (! $this->compteExistant()) {
            parent::withValidator($validator);
        }
    }

    /** Messages du relevé de notes du bac (nom du document du référentiel). */
    private function messagesReleve(): array
    {
        $nom = ReleveNotesBac::document()?->name ?? ReleveNotesBac::NOM;
        $slug = ReleveNotesBac::SLUG;

        return [
            $slug.'.required' => "Le document {$nom} est obligatoire pour un nouveau bachelier.",
            $slug.'.file' => "Le document {$nom} n’a pas été reçu correctement. Sélectionnez-le de nouveau.",
            $slug.'.uploaded' => "Le document {$nom} n’a pas pu être envoyé (2 Mo maximum).",
            $slug.'.max' => "Le document {$nom} ne doit pas dépasser 2 Mo.",
            $slug.'.mimes' => "Le document {$nom} doit être au format :values.",
        ];
    }

    private function messageMoyenne(): string
    {
        return $this->apresTerminale()
            ? 'La note au bac doit être comprise entre 1 et '.$this->baremeBac().'.'
            : 'La moyenne doit être comprise entre 1 et 20.';
    }

    public function messages()
    {
        $existant = 'Un compte existe déjà avec cette information. Pour une nouvelle demande, saisissez l’e-mail et le matricule de votre compte (si votre compte n’a pas d’e-mail : votre matricule et le téléphone enregistré).';

        return array_merge(parent::messages(), [
            'email.unique' => $existant,
            'telephone.unique' => $existant,
            'num_piece.unique' => $existant,
            'matricule.unique' => $existant,
            'nom.required' => 'Le nom est obligatoire.',
            'nom.max' => 'Le nom ne doit pas dépasser 100 caractères.',
            'prenoms.required' => 'Les prénoms sont obligatoires.',
            'prenoms.max' => 'Les prénoms ne doivent pas dépasser 150 caractères.',
            'niveau.required' => 'Choisissez votre niveau d’étude actuel.',
            'type_piece.required' => 'Choisissez le type de pièce.',
            'type_piece.in' => 'Choisissez un type de pièce parmi ceux proposés.',
            'niveau_precedent.required' => 'Choisissez votre niveau d’étude précédent.',
            'ville_bac.required' => 'La ville/commune d’obtention du bac est obligatoire.',
            'ville_bac.max' => 'La ville/commune d’obtention du bac ne doit pas dépasser 150 caractères.',
            'num_table_bac.required' => 'Le numéro de table au bac est obligatoire.',
            'num_table_bac.max' => 'Le numéro de table au bac ne doit pas dépasser 50 caractères.',
            'matricule.required' => 'Le matricule universitaire est obligatoire.',
            'matricule.max' => 'Le matricule ne doit pas dépasser 50 caractères.',
            'moyenne.numeric' => 'La note doit être un nombre.',
            ...$this->messagesReleve(),
            'type_bac.required' => 'Choisissez le type de baccalauréat.',
            'type_bac.in' => 'Choisissez le type de baccalauréat : enseignement général ou enseignement technique.',
            'moyenne.min' => $this->messageMoyenne(),
            'moyenne.max' => $this->messageMoyenne(),
            'credit_valider.integer' => 'Le nombre de crédits validés doit être un nombre entier.',
            'credit_valider.min' => 'Le nombre de crédits validés doit être compris entre 0 et '.DemandeEtudiant::CREDITS_PAR_AN.'.',
            'credit_valider.max' => 'Le nombre de crédits validés doit être compris entre 0 et '.DemandeEtudiant::CREDITS_PAR_AN.'.',
        ]);
    }
}
