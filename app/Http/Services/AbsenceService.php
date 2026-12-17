<?php

namespace App\Http\Services;

use App\Models\AbsenceEtudiant;
use App\Models\AssignationChambre;
use App\Models\Cite;
use App\Models\Etudiant;
use App\Models\User;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Demandes d'autorisation d'absence hors de Bondoukou (docs/notes/absences-etudiants.md) : dépôt et annulation par le
 * résident, décision signée du gestionnaire de cité (2 semaines au plus) ou du chef de service (au-delà), fiche PDF.
 */
class AbsenceService
{
    /** Droit nécessaire pour décider, selon le type d'absence. */
    public const DROITS = [
        AbsenceEtudiant::COURTE => 'hebergement.absences.traiter_courte',
        AbsenceEtudiant::LONGUE => 'hebergement.absences.traiter_longue',
    ];

    private const DOSSIER_SIGNATURES = 'absences/signatures';

    private const SIGNATURE_OCTETS_MAX = 1024 * 1024;

    // -------------------------------------------------------------------------
    // Espace étudiant
    // -------------------------------------------------------------------------

    /** Séjour en cours de l'étudiant : une absence ne se demande que pour un résident. */
    public function sejour(string $etudiantId): ?AssignationChambre
    {
        return AssignationChambre::with(['chambre.cite', 'chambre.batiment'])->actives()
            ->where('etudiant_id', $etudiantId)->latest('date_assignation')->first();
    }

    /** @param  array{type: string, date_depart: string, date_retour: string, motif: string}  $donnees */
    public function demander(Etudiant $etudiant, array $donnees): AbsenceEtudiant
    {
        $depart = Carbon::parse($donnees['date_depart']);
        $retour = Carbon::parse($donnees['date_retour']);
        // Le type désigne le décideur : il doit correspondre aux dates.
        $type = AbsenceEtudiant::typePour($depart, $retour);
        if ($donnees['type'] !== $type) {
            throw ValidationException::withMessages(['date_retour' => $type === AbsenceEtudiant::LONGUE
                ? 'Ces dates dépassent 2 semaines : avancez le retour ou choisissez « Plus de 2 semaines ».'
                : 'Ces dates ne dépassent pas 2 semaines : reculez le retour ou choisissez « Moins de 2 semaines ».']);
        }

        return DB::transaction(function () use ($etudiant, $donnees, $depart, $retour, $type) {
            // Verrou sur l'étudiant : deux envois simultanés ne créent pas deux absences sur les mêmes dates.
            Etudiant::whereKey($etudiant->getKey())->lockForUpdate()->firstOrFail();
            $sejour = $this->sejour((string) $etudiant->getKey());
            if (! $sejour) {
                throw ValidationException::withMessages(['absence' => 'Seul un étudiant logé en cité peut demander une autorisation d’absence.']);
            }
            $autre = AbsenceEtudiant::where('etudiant_id', $etudiant->getKey())
                ->whereIn('statut', [AbsenceEtudiant::EN_ATTENTE, AbsenceEtudiant::ACCORDEE])
                ->where('date_depart', '<', $retour)->where('date_retour', '>', $depart)
                ->first();
            if ($autre) {
                throw ValidationException::withMessages(['date_depart' => sprintf('Ces dates chevauchent votre demande %s (du %s au %s).',
                    $autre->numero, $autre->date_depart->format('d/m/Y'), $autre->date_retour->format('d/m/Y'))]);
            }

            return AbsenceEtudiant::create([
                'etudiant_id' => $etudiant->getKey(),
                'assignation_id' => $sejour->getKey(),
                'chambre_id' => $sejour->chambre_id,
                'cite_id' => $sejour->chambre?->cite_id,
                'type' => $type,
                'date_depart' => $depart,
                'date_retour' => $retour,
                'motif' => trim($donnees['motif']),
                'statut' => AbsenceEtudiant::EN_ATTENTE,
            ]);
        });
    }

    /** Annulation par l'étudiant, tant que la demande n'a pas reçu de décision. */
    public function annuler(AbsenceEtudiant $absence): void
    {
        DB::transaction(function () use ($absence) {
            $this->enAttente($absence, 'Cette demande a déjà reçu une décision : elle ne peut plus être annulée.')
                ->update(['statut' => AbsenceEtudiant::ANNULEE]);
        });
    }

    // -------------------------------------------------------------------------
    // Administration
    // -------------------------------------------------------------------------

    /**
     * Cités dont l'administrateur est le responsable (fiche de la cité), null s'il n'est rattaché à aucune ou s'il est
     * super-administrateur : ses décisions ne sont alors limitées que par ses droits.
     *
     * @return list<string>|null
     */
    public function citesGerees(User $admin): ?array
    {
        if ((int) $admin->role_id === 1) {
            return null;
        }

        return Cite::where('responsable_id', $admin->getKey())->pluck('id_cite')->map(fn ($id) => (string) $id)->all() ?: null;
    }

    /** Droit du type d'absence et, pour une absence courte, cité du gestionnaire. */
    public function peutDecider(User $admin, AbsenceEtudiant $absence, ?array $citesGerees): bool
    {
        return $admin->hasPermission(self::DROITS[$absence->type])
            && ($absence->type !== AbsenceEtudiant::COURTE || $citesGerees === null || in_array((string) $absence->cite_id, $citesGerees, true));
    }

    /** @param  array{decision: string, commentaire?: ?string, signature?: ?string}  $donnees */
    public function traiter(AbsenceEtudiant $absence, array $donnees, User $admin): AbsenceEtudiant
    {
        abort_unless($this->peutDecider($admin, $absence, $this->citesGerees($admin)), 403,
            'Cette demande relève d’un autre responsable : '.mb_strtolower(AbsenceEtudiant::DECIDEURS[$absence->type]).'.');
        $accorder = $donnees['decision'] === 'accorder';
        $signature = $accorder ? $this->enregistrerSignature((string) ($donnees['signature'] ?? '')) : null;

        try {
            return DB::transaction(function () use ($absence, $donnees, $admin, $accorder, $signature) {
                $absence = $this->enAttente($absence, 'Cette demande n’est plus en attente : elle a déjà été traitée ou annulée.');
                $absence->update([
                    'statut' => $accorder ? AbsenceEtudiant::ACCORDEE : AbsenceEtudiant::REJETEE,
                    'commentaire_decision' => filled($donnees['commentaire'] ?? null) ? trim($donnees['commentaire']) : null,
                    'decide_par' => $admin->getKey(),
                    'decideur_nom' => $admin->name,
                    'decide_at' => now(),
                    'signature' => $signature,
                ]);

                return $absence;
            });
        } catch (\Throwable $erreur) {
            if ($signature) {
                Storage::disk('local')->delete($signature);
            }
            throw $erreur;
        }
    }

    /** Suppression douce : la demande disparaît de l'administration mais reste visible par l'étudiant et en base, avec l'auteur et le motif de la suppression. */
    public function supprimer(AbsenceEtudiant $absence, User $admin, string $motif): void
    {
        DB::transaction(function () use ($absence, $admin, $motif) {
            $absence->update(['supprime_par' => $admin->getKey(), 'motif_suppression' => trim($motif)]);
            $absence->delete();
        });
    }

    // -------------------------------------------------------------------------
    // Présentation
    // -------------------------------------------------------------------------

    /** Libellé et ton du badge d'un statut. */
    public static function statut(string $statut): array
    {
        return [
            'code' => $statut,
            'libelle' => AbsenceEtudiant::STATUTS[$statut] ?? $statut,
            'ton' => match ($statut) {
                AbsenceEtudiant::ACCORDEE => 'success',
                AbsenceEtudiant::REJETEE => 'danger',
                AbsenceEtudiant::ANNULEE => 'neutral',
                default => 'warning',
            },
        ];
    }

    /**
     * Matricule de l'étudiant, à défaut son numéro de table au bac.
     *
     * @return array{matricule: ?string, numero_table: ?string}
     */
    public static function identifiants(?Etudiant $etudiant): array
    {
        $matricule = $etudiant?->matricule ?: null;

        return ['matricule' => $matricule, 'numero_table' => $matricule ? null : $etudiant?->numeroTableBac()];
    }

    /** Fiche de demande (PDF), disponible quelle que soit la décision. */
    public function fiche(AbsenceEtudiant $absence, bool $telecharger): Response
    {
        $absence->loadMissing(['etudiant', 'chambre.batiment', 'cite', 'assignation.lit']);
        $pdf = Pdf::loadView('pdf.fiche-absence', ['absence' => $absence, 'signature' => $this->imageSignature($absence)])
            ->setPaper('a4')->setOptions(['isRemoteEnabled' => false, 'isPhpEnabled' => false]);
        $fichier = 'demande-absence-'.$absence->numero.'.pdf';

        return ($telecharger ? $pdf->download($fichier) : $pdf->stream($fichier))->header('Cache-Control', 'private, no-store');
    }

    private function imageSignature(AbsenceEtudiant $absence): ?string
    {
        $contenu = $absence->signature ? Storage::disk('local')->get($absence->signature) : null;

        return $contenu ? 'data:image/png;base64,'.base64_encode($contenu) : null;
    }

    /** Image PNG dessinée à l'écran (SignaturePad), contrôlée puis gardée sur le disque privé. */
    private function enregistrerSignature(string $image): string
    {
        $octets = preg_match('#^data:image/png;base64,(.+)$#s', $image, $correspondance) ? base64_decode($correspondance[1], true) : false;
        $infos = $octets !== false && strlen($octets) <= self::SIGNATURE_OCTETS_MAX ? @getimagesizefromstring($octets) : false;
        if (! $infos || $infos['mime'] !== 'image/png') {
            throw ValidationException::withMessages(['signature' => 'La signature n’est pas valide : effacez-la et signez à nouveau.']);
        }
        $chemin = self::DOSSIER_SIGNATURES.'/'.Str::uuid().'.png';
        if (! Storage::disk('local')->put($chemin, $octets)) {
            throw ValidationException::withMessages(['signature' => 'La signature n’a pas pu être enregistrée. Réessayez.']);
        }

        return $chemin;
    }

    private function enAttente(AbsenceEtudiant $absence, string $message): AbsenceEtudiant
    {
        $absence = AbsenceEtudiant::whereKey($absence->getKey())->lockForUpdate()->firstOrFail();
        if ($absence->statut !== AbsenceEtudiant::EN_ATTENTE) {
            throw ValidationException::withMessages(['absence' => $message]);
        }

        return $absence;
    }
}
