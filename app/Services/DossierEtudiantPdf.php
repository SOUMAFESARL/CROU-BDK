<?php

namespace App\Services;

use App\Http\Services\DossierWorkflow;
use App\Models\Etudiant;
use App\Models\User;
use Barryvdh\DomPDF\Facade\Pdf;
use Barryvdh\DomPDF\PDF as DocumentPdf;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Dossier complet d'un étudiant en PDF (vue `pdf.dossier-etudiant`) : mêmes données et mêmes droits que la page
 * `VieEtudiante/Show`. Un bloc que l'agent ne peut pas consulter n'est pas imprimé.
 *
 * Une cellule est un texte, ou un couple [texte, précision affichée en dessous].
 */
class DossierEtudiantPdf
{
    public function __construct(private DossierEtudiant $dossier) {}

    public function pdf(Etudiant $etudiant, User $admin): DocumentPdf
    {
        return Pdf::loadView('pdf.dossier-etudiant', $this->donnees($etudiant, $admin))
            ->setPaper('a4', 'landscape')
            ->setOptions(['isRemoteEnabled' => false, 'isPhpEnabled' => false]);
    }

    public function nomFichier(Etudiant $etudiant): string
    {
        return 'dossier-etudiant-'.(Str::slug($etudiant->matricule ?: $etudiant->name) ?: 'sans-nom').'.pdf';
    }

    /** Contenu du document : indicateurs, puis une section par bloc consultable (fiche et tableaux). */
    public function donnees(Etudiant $etudiant, User $admin): array
    {
        $props = $this->dossier->props($etudiant, $admin);
        $identifiant = $props['etudiant'];
        $sections = [];
        foreach ($props['blocs'] as $cle => $bloc) {
            if ($bloc !== null) {
                $sections[$cle] = $cle === 'identite' ? $this->identite($identifiant, $bloc) : $this->{$cle}($bloc);
            }
        }

        return [
            'nom' => trim($identifiant['nom'].' '.$identifiant['prenoms']),
            'reference' => match (true) {
                filled($identifiant['matricule']) => 'Matricule '.$identifiant['matricule'],
                filled($identifiant['num_table_bac']) => 'N° de table au bac '.$identifiant['num_table_bac'],
                default => null,
            },
            'indicateurs' => $this->indicateurs($props['blocs']),
            'sections' => $sections,
        ];
    }

    /** Mêmes indicateurs que les cartes de la page. */
    private function indicateurs(array $blocs): array
    {
        $indicateurs = [];
        if ($blocs['demandes'] !== null) {
            $indicateurs['Demandes déposées'] = count($blocs['demandes']);
        }
        if ($blocs['sejours'] !== null) {
            $indicateurs['Séjours'] = collect($blocs['sejours'])->whereIn('statut.libelle', ['En cours', 'Terminé', 'Expulsion'])->count();
        }
        if ($blocs['loyers'] !== null) {
            $indicateurs['Loyers restant à payer'] = formatSystemAmount($blocs['loyers']['reste']);
        }
        if ($blocs['discipline'] !== null) {
            $indicateurs['Note de conduite'] = $this->nombre($blocs['discipline']['note']).'/'.$this->nombre($blocs['discipline']['initiale']);
        }

        return $indicateurs;
    }

    private function identite(array $etudiant, array $identite): array
    {
        return ['titre' => 'Identité et coordonnées', 'fiche' => [
            'Nom' => $etudiant['nom'],
            'Prénoms' => $etudiant['prenoms'],
            ...(! $etudiant['matricule'] && $etudiant['num_table_bac'] ? ['N° de table au bac' => $etudiant['num_table_bac']] : ['Matricule' => $etudiant['matricule']]),
            'Civilité' => $identite['civilite'],
            'Naissance' => $this->joindre([$identite['date_naissance'] ? $this->date($identite['date_naissance']) : null, $identite['lieu_naissance']]),
            'Nationalité' => $identite['nationalite'],
            'Pièce d’identité' => $this->joindre([$identite['piece'], $identite['expiration_piece'] ? 'expire le '.$this->date($identite['expiration_piece']) : null]),
            'Téléphone' => $identite['telephones'],
            'E-mail' => $identite['emails'],
            'Groupe sanguin' => $identite['groupe_sanguin'],
            'Région' => $identite['region'],
            'Ville' => $identite['ville'],
            'Adresse' => $this->joindre([$identite['adresse'], $identite['distance'] !== null ? $this->nombre($identite['distance'], 1).' km' : null]),
            // Rarement renseignés : imprimés seulement s'ils existent.
            ...array_filter(['Santé' => $identite['sante'], 'Tuteur' => $identite['tuteur']]),
        ]];
    }

    private function demandes(array $demandes): array
    {
        return ['titre' => 'Demandes d’admission et de réadmission', 'tableaux' => [
            $this->tableau(['Demande', 'Campagne', 'Déposée le', 'Niveau demandé', 'Statut'], $demandes, fn (array $d) => [
                [$d['numero'], $d['volet']], $d['campagne'], $this->date($d['date']), $d['niveau'],
                // L'état « Soumis » (simple dépôt) n'est pas affiché, comme sur la page.
                $d['statut']['libelle'] ?? ($d['etat'] === 'soumis' ? null : (DossierWorkflow::LABELS[$d['etat']] ?? 'À vérifier')),
            ], 'Aucune demande enregistrée.'),
        ]];
    }

    private function documents(array $documents): array
    {
        return ['titre' => 'Documents déposés', 'tableaux' => [
            $this->tableau(['Document', 'Demande', 'Déposé le', 'Statut'], $documents, fn (array $d) => [
                [$d['type'], $d['motif'] ? 'Motif du rejet : '.$d['motif'] : null], $d['demande'], $this->date($d['date']), $d['statut']['libelle'],
            ], 'Aucun document déposé.'),
        ]];
    }

    private function reclamations(array $reclamations): array
    {
        return ['titre' => 'Réclamations', 'tableaux' => [
            $this->tableau(['Réclamation', 'Déposée le', 'Motif', 'Statut', 'Réponse'], $reclamations, fn (array $r) => [
                [$r['numero'], $r['campagne'] ? 'Campagne '.$r['campagne'] : null], $this->date($r['date']), $r['motif'], $r['statut']['libelle'],
                [$r['reponse'], $r['traitee_le'] ? 'Le '.$this->date($r['traitee_le']) : null],
            ], 'Aucune réclamation sur ses résultats.'),
        ]];
    }

    private function deliberations(array $deliberations): array
    {
        return ['titre' => 'Résultats universitaires', 'tableaux' => [
            $this->tableau(['Année', 'Filière', 'Moyenne', 'Crédits validés', 'Rang'], $deliberations, fn (array $d) => [
                $d['annee'], [$d['filiere'], $d['niveau']], $d['moyenne'] !== null ? $this->nombre($d['moyenne']).'/20' : null, $d['credits'], $d['rang'],
            ], 'Aucun résultat universitaire retrouvé.'),
        ]];
    }

    private function sejours(array $sejours): array
    {
        return ['titre' => 'Séjours et chambres', 'tableaux' => [
            $this->tableau(['Campagne', 'Logement', 'Du', 'Au', 'Statut', 'Contrat et entrée'], $sejours, fn (array $s) => [
                [$s['campagne'], $s['attribution'] ? 'Attribution : '.$s['attribution'] : null],
                $s['chambres'] === [] ? [$this->logement($s['logement']), $s['type_chambre']] : $this->chambres($s['chambres']),
                $this->date($s['debut']), $this->date($s['fin']), $s['statut']['libelle'],
                [$s['contrat_approuve_le'] ? 'Approuvé le '.$this->date($s['contrat_approuve_le']) : 'Non approuvé',
                    $s['rendez_vous'] ? 'Rendez-vous d’entrée : '.$s['rendez_vous'] : null],
            ], 'Aucune chambre ne lui a été attribuée.'),
        ]];
    }

    /** Chambres successives d'un séjour, une par ligne, de la première à la dernière. */
    private function chambres(array $chambres): string
    {
        return collect($chambres)->map(fn (array $c, int $index) => ($index === 0 ? '1re' : ($index + 1).'e').' chambre'
            .($c['changement'] ? ' ('.$c['changement'].' le '.$this->date($c['date']).')' : '').' : '
            .$this->joindre([$this->logement($c['logement']), $c['type_chambre']]))->implode("\n");
    }

    private function loyers(array $loyers): array
    {
        return ['titre' => 'Loyers et paiements', 'tableaux' => [
            $this->tableau(['Paiement', 'Date', 'Type', 'Montant', 'Statut'], $loyers['lignes'], fn (array $l) => [
                [$l['numero'], $l['methode']], [$this->date($l['date']), ! $l['paye'] && $l['date'] ? 'Échéance' : null], [$l['type']['libelle'], $l['mois']],
                $l['montant'] !== null ? formatSystemAmount($l['montant']) : null,
                $l['paye'] ? ['Payé', $l['date'] ? 'Le '.$this->date($l['date']) : null] : 'Impayé',
            ], 'Aucun loyer ni paiement.', 'Total payé, tous types : '.formatSystemAmount($loyers['encaisse'])),
        ]];
    }

    private function caution(array $caution): array
    {
        return [
            'titre' => 'Caution et remboursements',
            'fiche' => [
                'Caution versée' => formatSystemAmount($caution['versee']),
                'Caution détenue par le CROU' => formatSystemAmount($caution['detenue']),
                'Caution remboursée' => formatSystemAmount($caution['remboursee']),
            ],
            'tableaux' => $caution['remboursements'] === null ? [] : [
                $this->tableau(['Dossier', 'À rembourser', 'Versé', 'Statut'], $caution['remboursements'], fn (array $r) => [
                    [$r['reference'], 'Du '.$this->date($r['date'])], formatSystemAmount($r['du']),
                    $r['verse'] !== null ? [formatSystemAmount($r['verse']), $this->date($r['verse_le'])] : null,
                    [$r['statut']['libelle'], $r['motif_rejet']],
                ], 'Aucun dossier de remboursement.', 'Dossiers de remboursement'),
            ],
        ];
    }

    private function discipline(array $discipline): array
    {
        return ['titre' => 'Discipline et sanctions', 'tableaux' => [
            $this->tableau(['Sanction', 'Décision', 'Motif', 'Effet', 'Points retirés', 'Statut'], $discipline['sanctions'], fn (array $s) => [
                [$s['type'], $this->joindre([$s['numero'], $s['portee']])], $this->date($s['date']),
                [$s['motif'], $s['faits'] !== $s['motif'] ? $s['faits'] : null],
                $s['debut'] ? $this->date($s['debut']).($s['fin'] ? ' au '.$this->date($s['fin']) : '') : null,
                $s['points'] !== null ? $this->nombre($s['points']) : null, $s['statut']['libelle'],
            ], 'Aucune sanction.', 'Sanctions'),
            $this->tableau(['Incident', 'Date et lieu', 'Rôle', 'Gravité', 'Statut'], $discipline['incidents'], fn (array $i) => [
                [($i['nature'] ?? '—').($i['confidentiel'] ? ' (confidentiel)' : ''), $i['description']], [$this->date($i['date']), $i['lieu']],
                $i['declarant'] ? 'Déclarant' : 'Mis en cause', $i['gravite']['libelle'], [$i['statut']['libelle'], $i['decision']],
            ], 'Aucun incident signalé.', 'Incidents disciplinaires'),
        ]];
    }

    private function absences(array $absences): array
    {
        return ['titre' => 'Autorisations d’absence', 'tableaux' => [
            $this->tableau(['Demande', 'Départ', 'Retour', 'Motif', 'Statut'], $absences, fn (array $a) => [
                [$a['numero'], $a['duree']], $a['depart'], $a['retour'], $a['motif'], [$a['statut']['libelle'], $a['commentaire']],
            ], 'Aucune demande d’absence.'),
        ]];
    }

    private function reaffectations(array $reaffectations): array
    {
        return ['titre' => 'Réaffectations et permutations', 'tableaux' => [
            $this->tableau(['Demande', 'Motif', 'Chambre quittée', 'Nouvelle chambre', 'Statut'], $reaffectations, fn (array $r) => [
                [$r['numero'], $r['type'].' · '.$this->date($r['date'])], $r['motif'], $r['depart'],
                [$r['arrivee'], $r['avec'] ? 'Avec '.$r['avec'] : null], [$r['statut']['libelle'], $r['commentaire']],
            ], 'Aucun changement de chambre demandé.'),
        ]];
    }

    private function maintenance(array $signalements): array
    {
        return ['titre' => 'Signalements de maintenance', 'tableaux' => [
            $this->tableau(['Signalement', 'Signalé le', 'Priorité', 'Statut', 'Résolu le'], $signalements, fn (array $s) => [
                [$s['titre'], $this->joindre([$s['numero'], $s['categorie'] !== $s['titre'] ? $s['categorie'] : null])],
                $this->date($s['date']), $s['priorite']['libelle'], $s['statut']['libelle'], $this->date($s['resolu_le']),
            ], 'Aucun problème signalé.'),
        ]];
    }

    private function sorties(array $sorties): array
    {
        return ['titre' => 'États des lieux et départs', 'tableaux' => [
            $this->tableau(['État des lieux', 'Date', 'Logement', 'Observation'], $sorties['etats'], fn (array $e) => [
                $e['type'], $this->date($e['date']), $this->logement($e['logement']), $e['observation'],
            ], 'Aucun état des lieux.', 'États des lieux'),
            $this->tableau(['Demande de sortie', 'Sortie prévue', 'Logement', 'Statut', 'Décompte'], $sorties['demandes'], fn (array $d) => [
                [$this->date($d['date']), $d['motif']], $this->date($d['sortie']), $this->logement($d['logement']), [$d['statut']['libelle'], $d['motif_decision']],
                $d['decompte'] ? ['À restituer : '.formatSystemAmount($d['decompte']['a_restituer']), $this->joindre([
                    'Retenues : '.formatSystemAmount($d['decompte']['retenues']),
                    $d['decompte']['solde_debiteur'] > 0 ? 'reste dû : '.formatSystemAmount($d['decompte']['solde_debiteur']) : null,
                ])] : null,
            ], 'Aucune demande de sortie.', 'Demandes de sortie'),
        ]];
    }

    private function tableau(array $entetes, array $lignes, callable $presenter, string $vide, ?string $titre = null): array
    {
        return ['titre' => $titre, 'entetes' => $entetes, 'lignes' => array_map($presenter, $lignes), 'vide' => $vide];
    }

    private function logement(array $logement): ?string
    {
        return $this->joindre([
            $logement['residence'], $logement['batiment'],
            $logement['chambre'] ? 'Chambre '.$logement['chambre'] : null, $logement['lit'] ? 'Lit '.$logement['lit'] : null,
        ], ' > ');
    }

    private function joindre(array $valeurs, string $separateur = ' · '): ?string
    {
        return collect($valeurs)->filter()->implode($separateur) ?: null;
    }

    private function date(?string $date): string
    {
        return $date ? Carbon::parse($date)->format('d/m/Y') : '—';
    }

    /** 12.50 → « 12,5 » ; 20.0 → « 20 ». */
    private function nombre(float|int|string $valeur, int $decimales = 2): string
    {
        return rtrim(rtrim(number_format((float) $valeur, $decimales, ',', ' '), '0'), ',');
    }
}
