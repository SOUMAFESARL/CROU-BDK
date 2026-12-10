import { ArrowLeftRight, Eye, Inbox, Loader2, Plus, XCircle } from 'lucide-react';
import { useState } from 'react';
import { RowAction, RowActions } from '@/components/data-table/row-action';
import { DemandeReaffectation, type FormulaireReaffectation } from '@/components/etudiant/demande-reaffectation';
import { Vide } from '@/components/etudiant/panneau';
import { ICON } from '@/components/layout/app-sidebar';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Dialog, DialogBody, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { envoyer } from '@/lib/inertia-form';
import { cn } from '@/lib/utils';

type Ton = 'success' | 'warning' | 'danger' | 'neutral' | 'info';

/** Demande vue par l'étudiant connecté (App\Services\EtudiantReaffectations::presenter). */
export type Reaffectation = {
    id: string;
    numero: string;
    type: 'reaffectation' | 'permutation';
    typeLibelle: string;
    motif: string;
    /** « Dans l’immédiat » ou « À partir du … » (null pour une décision du service). */
    priseEnCharge: string | null;
    /** Précisions saisies (visibles du seul demandeur). */
    details: string | null;
    origine: 'etudiant' | 'admin';
    /** L'étudiant connecté est le demandeur (sinon : le second étudiant d'une permutation). */
    demandeur: boolean;
    /** Statut simplifié : En attente, Acceptée, Rejetée ou Annulée, avec le détail de l'étape. */
    statut: { code: string; libelle: string; ton: Ton; detail: string | null };
    deposeeLe: string | null;
    chambreActuelle: string | null;
    chambreProposee: string | null;
    chambreAttribuee: string | null;
    autreEtudiant: { nom: string | null; matricule: string | null } | null;
    commentaireDecision: string | null;
    executeeLe: string | null;
    etapes: { id: number; libelle: string; date: string | null; auteur: string; commentaire: string | null }[];
    urls: { annuler: string | null };
};

export type ReaffectationProps = {
    /** Historique de toutes les demandes (en attente comprises), la plus récente d'abord. */
    demandes: Reaffectation[];
    /** Formulaire de nouvelle demande (null si aucune demande n'est possible). */
    formulaire: FormulaireReaffectation | null;
    /** Raison pour laquelle aucune demande ne peut être déposée. */
    blocage: string | null;
};

/** Onglet « Réaffectation / permutation » : historique des demandes avec leur statut, formulaire en fenêtre modale. */
export function ReaffectationsEtudiant({ reaffectation }: { reaffectation: ReaffectationProps }) {
    const { demandes, formulaire, blocage } = reaffectation;
    const [aAnnuler, setAAnnuler] = useState<Reaffectation | null>(null);
    const [nouvelle, setNouvelle] = useState(false);
    const [suivi, setSuivi] = useState<Reaffectation | null>(null);

    return (
        <div className="flex flex-col gap-4">
            <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                <div className="min-w-0">
                    <h3 className="text-sm font-medium text-gray-900">Historique de mes demandes</h3>
                    {!formulaire && blocage && <p className="mt-0.5 text-xs text-muted">{blocage}</p>}
                </div>
                <Button onClick={() => setNouvelle(true)} disabled={!formulaire} className="w-full font-medium sm:w-auto">
                    <Plus {...ICON} />
                    Nouvelle demande
                </Button>
            </div>

            {demandes.length === 0 ? (
                <Vide icone={ArrowLeftRight}>Vous n’avez fait aucune demande de réaffectation ou de permutation.</Vide>
            ) : (
                <div className="overflow-hidden rounded-brand border">
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>Demande</TableHead>
                                <TableHead>Motif</TableHead>
                                <TableHead>Déposée le</TableHead>
                                <TableHead>Statut</TableHead>
                                <TableHead className="text-right">
                                    <span className="sr-only">Actions</span>
                                </TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {demandes.map((item) => (
                                <TableRow key={item.id}>
                                    <TableCell>
                                        <p className="font-medium whitespace-nowrap text-gray-900">{item.typeLibelle}</p>
                                        <p className="text-xs whitespace-nowrap text-muted">
                                            {item.numero}
                                            {item.origine === 'admin' && ' · décidée par le service'}
                                        </p>
                                    </TableCell>
                                    <TableCell className="min-w-40">{item.motif}</TableCell>
                                    <TableCell className="whitespace-nowrap tabular-nums">{item.deposeeLe ?? '—'}</TableCell>
                                    <TableCell className="min-w-44">
                                        <Badge variant={item.statut.ton}>{item.statut.libelle}</Badge>
                                        {item.statut.detail && <p className="mt-1 text-xs text-muted">{item.statut.detail}</p>}
                                        {item.chambreAttribuee && <p className="mt-1 text-xs text-primary">Nouvelle chambre : {item.chambreAttribuee}</p>}
                                        {item.commentaireDecision && item.statut.ton === 'danger' && <p className="mt-1 text-xs text-red-700">Motif : {item.commentaireDecision}</p>}
                                    </TableCell>
                                    <TableCell className="text-right">
                                        <RowActions>
                                            <RowAction label="Voir le suivi de la demande" icon={Eye} tone="view" onClick={() => setSuivi(item)} />
                                            {item.urls.annuler && <RowAction label="Annuler la demande" icon={XCircle} tone="danger" onClick={() => setAAnnuler(item)} />}
                                        </RowActions>
                                    </TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                </div>
            )}

            {formulaire && (
                <Dialog open={nouvelle} onOpenChange={setNouvelle}>
                    <DialogContent className="max-w-2xl">
                        <DialogHeader>
                            <DialogTitle>Demande de réaffectation ou de permutation</DialogTitle>
                            <DialogDescription>Les champs marqués d’un astérisque (*) sont obligatoires.</DialogDescription>
                        </DialogHeader>
                        <DemandeReaffectation formulaire={formulaire} dansModale onEnvoyee={() => setNouvelle(false)} />
                    </DialogContent>
                </Dialog>
            )}
            <SuiviDialog demande={suivi} fermer={() => setSuivi(null)} />
            <AnnulationDialog demande={aAnnuler} fermer={() => setAAnnuler(null)} />
        </div>
    );
}

function Etapes({ etapes }: { etapes: Reaffectation['etapes'] }) {
    if (!etapes.length) return null;

    return (
        <ol className="flex flex-col gap-3 border-l border-gray-200 py-1 pl-4">
            {etapes.map((etape) => (
                <li key={etape.id} className="relative">
                    <span aria-hidden className="absolute top-1.5 -left-[21px] size-2.5 rounded-full border-2 border-white bg-secondary" />
                    <p className="text-sm text-gray-900">
                        <span className="font-medium">{etape.libelle}</span>
                        <span className="text-muted"> · {etape.auteur}</span>
                    </p>
                    <p className="text-xs text-muted tabular-nums">{etape.date}</p>
                    {etape.commentaire && <p className="mt-1 rounded-brand bg-surface p-2 text-sm break-words whitespace-pre-line text-gray-900">{etape.commentaire}</p>}
                </li>
            ))}
        </ol>
    );
}

/** Suivi d'une demande : chambres, explications et étapes. */
function SuiviDialog({ demande, fermer }: { demande: Reaffectation | null; fermer: () => void }) {
    return (
        <Dialog open={!!demande} onOpenChange={(ouvert) => !ouvert && fermer()}>
            <DialogContent className="max-w-2xl">
                <DialogHeader>
                    <DialogTitle>
                        {demande?.typeLibelle} · {demande?.numero}
                    </DialogTitle>
                    <DialogDescription>{demande?.deposeeLe ? `Déposée le ${demande.deposeeLe}` : 'Suivi de la demande'}</DialogDescription>
                </DialogHeader>
                {demande && (
                    <DialogBody className="flex flex-col gap-4">
                        <div>
                            <Badge variant={demande.statut.ton}>{demande.statut.libelle}</Badge>
                            {demande.statut.detail && <p className="mt-1 text-sm text-muted">{demande.statut.detail}</p>}
                        </div>
                        <dl className="grid grid-cols-1 gap-x-6 gap-y-2 rounded-brand bg-surface p-3 text-sm sm:grid-cols-2">
                            <Info libelle="Chambre de départ" valeur={demande.chambreActuelle} />
                            <Info libelle="Prise en charge souhaitée" valeur={demande.priseEnCharge} />
                            {demande.type === 'permutation' && (
                                <>
                                    <Info libelle="Chambre demandée" valeur={demande.chambreProposee} />
                                    <Info
                                        libelle={demande.demandeur ? 'Étudiant sollicité' : 'Demandeur'}
                                        valeur={[demande.autreEtudiant?.nom, demande.autreEtudiant?.matricule].filter(Boolean).join(' · ')}
                                    />
                                </>
                            )}
                            {demande.chambreAttribuee && <Info libelle="Nouvelle chambre" valeur={`${demande.chambreAttribuee}${demande.executeeLe ? ` (depuis le ${demande.executeeLe})` : ''}`} />}
                        </dl>
                        <div>
                            <p className="mb-1.5 text-sm font-medium text-gray-800">Motif</p>
                            <p className="rounded-brand border p-3 text-sm break-words text-gray-900">{demande.motif}</p>
                        </div>
                        {demande.details && (
                            <div>
                                <p className="mb-1.5 text-sm font-medium text-gray-800">Explications</p>
                                <p className="rounded-brand border p-3 text-sm break-words whitespace-pre-line text-gray-900">{demande.details}</p>
                            </div>
                        )}
                        {demande.commentaireDecision && (
                            <div>
                                <p className="mb-1.5 text-sm font-medium text-gray-800">Commentaire du service</p>
                                <p className="rounded-brand border p-3 text-sm break-words whitespace-pre-line text-gray-900">{demande.commentaireDecision}</p>
                            </div>
                        )}
                        <div>
                            <p className="mb-1.5 text-sm font-medium text-gray-800">Étapes</p>
                            <Etapes etapes={demande.etapes} />
                        </div>
                    </DialogBody>
                )}
                <DialogFooter>
                    <Button variant="outline" onClick={fermer}>
                        Fermer
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

function AnnulationDialog({ demande, fermer }: { demande: Reaffectation | null; fermer: () => void }) {
    const [envoi, setEnvoi] = useState(false);

    const confirmer = async () => {
        if (!demande?.urls.annuler) return;
        setEnvoi(true);
        const ok = await envoyer(demande.urls.annuler, {});
        setEnvoi(false);
        if (ok) fermer();
    };

    return (
        <Dialog open={!!demande} onOpenChange={(ouvert) => !ouvert && !envoi && fermer()}>
            <DialogContent className="max-w-lg">
                <DialogHeader>
                    <DialogTitle>Annuler ma demande</DialogTitle>
                    <DialogDescription>La demande {demande?.numero} ne sera plus étudiée. Vous pourrez en déposer une nouvelle.</DialogDescription>
                </DialogHeader>
                <DialogBody>
                    <p className="flex items-center gap-2 text-sm text-muted">
                        <Inbox {...ICON} aria-hidden />
                        {demande?.typeLibelle} · {demande?.motif}
                    </p>
                </DialogBody>
                <DialogFooter>
                    <Button variant="outline" onClick={fermer} disabled={envoi}>
                        Retour
                    </Button>
                    <Button onClick={confirmer} disabled={envoi} className="bg-red-700 font-medium hover:bg-red-800">
                        {envoi ? <Loader2 {...ICON} className="animate-spin" /> : <XCircle {...ICON} />}
                        Confirmer l’annulation
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

function Info({ libelle, valeur }: { libelle: string; valeur: string | null | undefined }) {
    return (
        <div className="min-w-0">
            <dt className="text-xs text-muted">{libelle}</dt>
            <dd className={cn('break-words', valeur ? 'text-gray-900' : 'text-gray-400')}>{valeur || 'Non renseigné'}</dd>
        </div>
    );
}
