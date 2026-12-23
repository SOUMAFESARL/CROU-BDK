import { Link } from '@inertiajs/react';
import type { DataTableColumn } from '@/components/data-table/data-table';
import { EtatDossierBadge } from '@/components/dossier/etat-dossier-badge';
import { fcfa, libelleLogement, TypePaiementBadge } from '@/components/paiements/shared';
import { Badge } from '@/components/ui/badge';
import { BadgeStatut, Cellule, LienDocument } from '@/components/vie-etudiante/elements';
import type {
    Absence,
    Deliberation,
    Demande,
    DocumentDepose,
    Incident,
    LigneLoyer,
    ReaffectationDossier,
    Reclamation,
    Remboursement,
    SanctionDossier,
    Sejour,
    Signalement,
    Sorties,
    Statut,
} from '@/components/vie-etudiante/types';
import { dateFr, nombre } from '@/lib/text';

const DROITE = { headClassName: 'text-right', className: 'text-right whitespace-nowrap tabular-nums' };

const statut = <T extends { statut: Statut }>(): DataTableColumn<T> => ({ key: 'statut', header: 'Statut', cell: (ligne) => <BadgeStatut statut={ligne.statut} /> });

export const COLONNES_DEMANDES: DataTableColumn<Demande>[] = [
    { key: 'numero', header: 'Demande', cell: (d) => <Cellule sous={d.volet}>{d.numero}</Cellule> },
    { key: 'campagne', header: 'Campagne', cell: (d) => d.campagne ?? '—' },
    { key: 'date', header: 'Déposée le', cell: (d) => dateFr(d.date) },
    { key: 'niveau', header: 'Niveau demandé', cell: (d) => d.niveau ?? '—' },
    { key: 'statut', header: 'Statut', cell: (d) => (d.statut ? <BadgeStatut statut={d.statut} /> : <EtatDossierBadge etat={d.etat} />) },
    { key: 'fiche', header: '', className: 'text-right', cell: (d) => <LienDocument href={d.fiche} titre="Fiche de demande">Consulter la fiche</LienDocument> },
];

export const COLONNES_DOCUMENTS: DataTableColumn<DocumentDepose>[] = [
    { key: 'type', header: 'Document', cell: (d) => <Cellule sous={d.motif && `Motif du rejet : ${d.motif}`}>{d.type}</Cellule> },
    { key: 'demande', header: 'Demande', cell: (d) => d.demande ?? '—' },
    { key: 'date', header: 'Déposé le', cell: (d) => dateFr(d.date) },
    statut(),
    { key: 'url', header: '', className: 'text-right', cell: (d) => <LienDocument href={d.url} titre={d.type} fichierDepose>Ouvrir</LienDocument> },
];

export const COLONNES_RECLAMATIONS: DataTableColumn<Reclamation>[] = [
    { key: 'numero', header: 'Réclamation', cell: (r) => <Cellule sous={r.campagne && `Campagne ${r.campagne}`}>{r.numero}</Cellule> },
    { key: 'date', header: 'Déposée le', cell: (r) => dateFr(r.date) },
    { key: 'motif', header: 'Motif', cell: (r) => <div className="max-w-80 min-w-44 whitespace-normal">{r.motif ?? '—'}</div> },
    statut(),
    { key: 'reponse', header: 'Réponse', cell: (r) => <div className="max-w-80 min-w-44 whitespace-normal"><Cellule sous={r.traitee_le && `Le ${dateFr(r.traitee_le)}`}>{r.reponse}</Cellule></div> },
];

export const COLONNES_DELIBERATIONS: DataTableColumn<Deliberation>[] = [
    { key: 'annee', header: 'Année', cell: (d) => d.annee ?? '—' },
    { key: 'filiere', header: 'Filière', cell: (d) => <Cellule sous={d.niveau}>{d.filiere}</Cellule> },
    { key: 'moyenne', header: 'Moyenne', ...DROITE, cell: (d) => (d.moyenne !== null ? `${nombre(d.moyenne, 2)}/20` : '—') },
    { key: 'credits', header: 'Crédits validés', ...DROITE, cell: (d) => d.credits ?? '—' },
    { key: 'rang', header: 'Rang', ...DROITE, cell: (d) => d.rang ?? '—' },
];

/** Logement du séjour ; après une réaffectation ou une permutation, chaque chambre occupée, de la première à la dernière. */
function LogementSejour({ sejour }: { sejour: Sejour }) {
    if (sejour.chambres.length === 0) {
        return (
            <div className="max-w-72 min-w-44">
                <Cellule sous={sejour.type_chambre}>{libelleLogement(sejour.logement)}</Cellule>
            </div>
        );
    }

    return (
        <ol className="max-w-80 min-w-56 space-y-2">
            {sejour.chambres.map((chambre, index) => (
                <li key={index}>
                    <p className="text-xs font-medium text-primary">
                        {index === 0 ? '1re' : `${index + 1}e`} chambre
                        {chambre.changement && ` · ${chambre.changement} le ${dateFr(chambre.date)}`}
                    </p>
                    <Cellule sous={chambre.type_chambre}>{libelleLogement(chambre.logement)}</Cellule>
                </li>
            ))}
        </ol>
    );
}

export const COLONNES_SEJOURS: DataTableColumn<Sejour>[] = [
    { key: 'campagne', header: 'Campagne', cell: (s) => <Cellule sous={s.attribution && `Attribution : ${s.attribution}`}>{s.campagne}</Cellule> },
    { key: 'logement', header: 'Logement', cell: (s) => <LogementSejour sejour={s} /> },
    { key: 'debut', header: 'Du', cell: (s) => dateFr(s.debut) },
    { key: 'fin', header: 'Au', cell: (s) => dateFr(s.fin) },
    statut(),
    {
        key: 'contrat',
        header: 'Contrat et entrée',
        cell: (s) => (
            <Cellule sous={s.rendez_vous && `Rendez-vous d’entrée : ${s.rendez_vous}`}>
                {s.contrat_approuve_le ? `Approuvé le ${dateFr(s.contrat_approuve_le)}` : <span className="text-muted">Non approuvé</span>}
                {s.contrat && (
                    <span className="mt-1 block">
                        <LienDocument href={s.contrat} titre="Contrat de logement">Contrat</LienDocument>
                    </span>
                )}
            </Cellule>
        ),
    },
];

export const COLONNES_LOYERS: DataTableColumn<LigneLoyer>[] = [
    { key: 'numero', header: 'Paiement', cell: (l) => <Cellule sous={l.methode}>{l.numero}</Cellule> },
    { key: 'date', header: 'Date', cell: (l) => <Cellule sous={!l.paye && l.date && 'Échéance'}>{dateFr(l.date)}</Cellule> },
    { key: 'type', header: 'Type', cell: (l) => <Cellule sous={l.mois}><TypePaiementBadge code={l.type.code} label={l.type.libelle} /></Cellule> },
    { key: 'montant', header: 'Montant', ...DROITE, cell: (l) => (l.montant !== null ? fcfa(l.montant) : '—') },
    {
        key: 'statut',
        header: 'Statut',
        cell: (l) => (
            <Cellule sous={l.paye && l.date && `Le ${dateFr(l.date)}`}>
                <Badge variant={l.paye ? 'success' : 'danger'}>{l.paye ? 'Payé' : 'Impayé'}</Badge>
            </Cellule>
        ),
    },
    { key: 'recu', header: '', className: 'text-right', cell: (l) => <LienDocument href={l.recu} titre="Reçu de paiement">Reçu</LienDocument> },
];

export const COLONNES_REMBOURSEMENTS: DataTableColumn<Remboursement>[] = [
    { key: 'reference', header: 'Dossier', cell: (r) => <Cellule sous={`Du ${dateFr(r.date)}`}>{r.reference}</Cellule> },
    { key: 'du', header: 'À rembourser', ...DROITE, cell: (r) => fcfa(r.du) },
    { key: 'verse', header: 'Versé', ...DROITE, cell: (r) => (r.verse !== null ? <Cellule sous={dateFr(r.verse_le)}>{fcfa(r.verse)}</Cellule> : '—') },
    { key: 'statut', header: 'Statut', cell: (r) => <Cellule sous={r.motif_rejet}><BadgeStatut statut={r.statut} /></Cellule> },
    { key: 'recu', header: '', className: 'text-right', cell: (r) => <LienDocument href={r.recu} titre="Reçu de remboursement">Reçu</LienDocument> },
];

export const COLONNES_SANCTIONS: DataTableColumn<SanctionDossier>[] = [
    { key: 'type', header: 'Sanction', cell: (s) => <Cellule sous={[s.numero, s.portee].filter(Boolean).join(' · ')}>{s.type}</Cellule> },
    { key: 'date', header: 'Décision', cell: (s) => dateFr(s.date) },
    { key: 'motif', header: 'Motif', cell: (s) => <div className="max-w-80 min-w-44 whitespace-normal"><Cellule sous={s.faits !== s.motif && s.faits}>{s.motif}</Cellule></div> },
    { key: 'periode', header: 'Effet', cell: (s) => (s.debut ? `${dateFr(s.debut)}${s.fin ? ` au ${dateFr(s.fin)}` : ''}` : '—') },
    { key: 'points', header: 'Points retirés', ...DROITE, cell: (s) => (s.points === null ? '—' : nombre(s.points, 2)) },
    statut(),
];

export const COLONNES_INCIDENTS: DataTableColumn<Incident>[] = [
    {
        key: 'nature',
        header: 'Incident',
        cell: (i) => (
            <div className="max-w-96 min-w-44">
                <Cellule sous={i.description}>
                    <span className="flex flex-wrap items-center gap-2">
                        {i.nature ?? '—'} {i.confidentiel && <Badge>Confidentiel</Badge>}
                    </span>
                </Cellule>
            </div>
        ),
    },
    { key: 'date', header: 'Date et lieu', cell: (i) => <Cellule sous={i.lieu}>{dateFr(i.date)}</Cellule> },
    { key: 'role', header: 'Rôle', cell: (i) => (i.declarant ? 'Déclarant' : 'Mis en cause') },
    { key: 'gravite', header: 'Gravité', cell: (i) => <BadgeStatut statut={i.gravite} /> },
    { key: 'statut', header: 'Statut', cell: (i) => <Cellule sous={i.decision}><BadgeStatut statut={i.statut} /></Cellule> },
];

export const COLONNES_ABSENCES: DataTableColumn<Absence>[] = [
    { key: 'numero', header: 'Demande', cell: (a) => <Cellule sous={a.duree}>{a.numero}</Cellule> },
    { key: 'depart', header: 'Départ', cell: (a) => a.depart },
    { key: 'retour', header: 'Retour', cell: (a) => a.retour },
    { key: 'motif', header: 'Motif', cell: (a) => <div className="max-w-72 min-w-40 whitespace-normal">{a.motif ?? '—'}</div> },
    { key: 'statut', header: 'Statut', cell: (a) => <Cellule sous={a.commentaire}><BadgeStatut statut={a.statut} /></Cellule> },
    { key: 'fiche', header: '', className: 'text-right', cell: (a) => <LienDocument href={a.fiche} titre="Demande d’absence">Fiche</LienDocument> },
];

export const COLONNES_REAFFECTATIONS: DataTableColumn<ReaffectationDossier>[] = [
    { key: 'numero', header: 'Demande', cell: (r) => <Cellule sous={`${r.type} · ${dateFr(r.date)}`}>{r.numero}</Cellule> },
    { key: 'motif', header: 'Motif', cell: (r) => <div className="max-w-72 min-w-40 whitespace-normal">{r.motif ?? '—'}</div> },
    { key: 'depart', header: 'Chambre quittée', cell: (r) => r.depart ?? '—' },
    { key: 'arrivee', header: 'Nouvelle chambre', cell: (r) => <Cellule sous={r.avec && `Avec ${r.avec}`}>{r.arrivee}</Cellule> },
    { key: 'statut', header: 'Statut', cell: (r) => <Cellule sous={r.commentaire}><BadgeStatut statut={r.statut} /></Cellule> },
];

export const COLONNES_MAINTENANCE: DataTableColumn<Signalement>[] = [
    {
        key: 'titre',
        header: 'Signalement',
        cell: (s) => (
            <Cellule sous={[s.numero, s.categorie !== s.titre && s.categorie].filter(Boolean).join(' · ')}>
                {s.url ? (
                    <Link href={s.url} className="font-medium text-primary hover:underline">
                        {s.titre}
                    </Link>
                ) : (
                    s.titre
                )}
            </Cellule>
        ),
    },
    { key: 'date', header: 'Signalé le', cell: (s) => dateFr(s.date) },
    { key: 'priorite', header: 'Priorité', cell: (s) => <BadgeStatut statut={s.priorite} /> },
    statut(),
    { key: 'resolu_le', header: 'Résolu le', cell: (s) => dateFr(s.resolu_le) },
];

export const COLONNES_ETATS_DES_LIEUX: DataTableColumn<Sorties['etats'][number]>[] = [
    { key: 'type', header: 'État des lieux', cell: (e) => e.type },
    { key: 'date', header: 'Date', cell: (e) => dateFr(e.date) },
    { key: 'logement', header: 'Logement', cell: (e) => <div className="max-w-72 min-w-44">{libelleLogement(e.logement) ?? '—'}</div> },
    { key: 'observation', header: 'Observation', cell: (e) => <div className="max-w-80 min-w-40 whitespace-normal">{e.observation ?? '—'}</div> },
    { key: 'pdf', header: '', className: 'text-right', cell: (e) => <LienDocument href={e.pdf} titre="État des lieux">PDF</LienDocument> },
];

export const COLONNES_SORTIES: DataTableColumn<Sorties['demandes'][number]>[] = [
    { key: 'date', header: 'Demande de sortie', cell: (d) => <Cellule sous={d.motif}>{dateFr(d.date)}</Cellule> },
    { key: 'sortie', header: 'Sortie prévue', cell: (d) => dateFr(d.sortie) },
    { key: 'logement', header: 'Logement', cell: (d) => <div className="max-w-72 min-w-44">{libelleLogement(d.logement) ?? '—'}</div> },
    { key: 'statut', header: 'Statut', cell: (d) => <Cellule sous={d.motif_decision}><BadgeStatut statut={d.statut} /></Cellule> },
    {
        key: 'decompte',
        header: 'Décompte',
        cell: (d) =>
            d.decompte ? (
                <Cellule
                    sous={
                        <>
                            Retenues : {fcfa(d.decompte.retenues)}
                            {d.decompte.solde_debiteur > 0 && ` · reste dû : ${fcfa(d.decompte.solde_debiteur)}`}
                        </>
                    }
                >
                    À restituer : {fcfa(d.decompte.a_restituer)}
                    <span className="mt-1 block">
                        <LienDocument href={d.decompte.pdf} titre="Décompte de sortie">Décompte</LienDocument>
                    </span>
                </Cellule>
            ) : (
                '—'
            ),
    },
];
