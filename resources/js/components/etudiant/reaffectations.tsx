import { zodResolver } from '@hookform/resolvers/zod';
import { ArrowLeftRight, Check, Eye, Inbox, Loader2, Plus, X, XCircle } from 'lucide-react';
import { useState } from 'react';
import { useForm } from 'react-hook-form';
import { RowAction, RowActions } from '@/components/data-table/row-action';
import { DemandeReaffectation, type FormulaireReaffectation } from '@/components/etudiant/demande-reaffectation';
import { Vide } from '@/components/etudiant/panneau';
import { ICON } from '@/components/layout/app-sidebar';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Dialog, DialogBody, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Field } from '@/components/ui/field';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { Textarea } from '@/components/ui/textarea';
import { envoyer } from '@/lib/inertia-form';
import { cn } from '@/lib/utils';
import { reponsePermutationSchema, type ReponsePermutation } from '@/schemas/reaffectation';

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
    urls: { annuler: string | null; repondre: string | null };
};

export type ReaffectationProps = {
    /** Historique des demandes (en attente comprises), la plus récente d'abord, hors permutations reçues à traiter. */
    demandes: Reaffectation[];
    /** Demandes de permutation reçues, en attente de la réponse de l'étudiant connecté. */
    recues: Reaffectation[];
    /** Formulaire de nouvelle demande (null si aucune demande n'est possible). */
    formulaire: FormulaireReaffectation | null;
    /** Raison pour laquelle aucune demande ne peut être déposée. */
    blocage: string | null;
};

/**
 * Onglet « Réaffectation / permutation » : tableau des demandes (permutations reçues à traiter en tête), détail et
 * réponse au clic sur une ligne, formulaire en fenêtre modale.
 */
export function ReaffectationsEtudiant({ reaffectation }: { reaffectation: ReaffectationProps }) {
    const { demandes, recues, formulaire, blocage } = reaffectation;
    const [reponse, setReponse] = useState<{ demande: Reaffectation; accepte: boolean } | null>(null);
    const [aAnnuler, setAAnnuler] = useState<Reaffectation | null>(null);
    const [nouvelle, setNouvelle] = useState(false);
    const [suivi, setSuivi] = useState<Reaffectation | null>(null);
    // Permutations reçues d'abord : elles attendent une réponse de l'étudiant.
    const lignes = [...recues, ...demandes];

    const repondre = (demande: Reaffectation, accepte: boolean) => {
        setSuivi(null);
        setReponse({ demande, accepte });
    };

    return (
        <div className="flex flex-col gap-4">
            <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                <div className="min-w-0">
                    <h3 className="text-sm font-medium text-gray-900">Demandes de réaffectation et de permutation</h3>
                    {!formulaire && blocage && <p className="mt-0.5 text-xs text-muted">{blocage}</p>}
                </div>
                <Button onClick={() => setNouvelle(true)} disabled={!formulaire} className="w-full font-medium sm:w-auto">
                    <Plus {...ICON} />
                    Nouvelle demande
                </Button>
            </div>

            {lignes.length === 0 ? (
                <Vide icone={ArrowLeftRight}>Vous n’avez ni déposé ni reçu de demande de réaffectation ou de permutation.</Vide>
            ) : (
                <div className="overflow-hidden rounded-brand border">
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>Demande</TableHead>
                                <TableHead>Demandeur</TableHead>
                                <TableHead>Motif</TableHead>
                                <TableHead>Déposée le</TableHead>
                                <TableHead>Statut</TableHead>
                                <TableHead className="text-right">
                                    <span className="sr-only">Actions</span>
                                </TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {lignes.map((item) => (
                                <TableRow key={item.id} onClick={() => setSuivi(item)} className={cn('cursor-pointer', item.urls.repondre && 'bg-accent/10 hover:bg-accent/20')}>
                                    <TableCell>
                                        <p className="font-medium whitespace-nowrap text-gray-900">{item.typeLibelle}</p>
                                        <p className="text-xs whitespace-nowrap text-muted">{item.numero}</p>
                                    </TableCell>
                                    <TableCell className="min-w-44 whitespace-normal">
                                        <Demandeur demande={item} />
                                    </TableCell>
                                    <TableCell className="min-w-40 whitespace-normal">{item.motif}</TableCell>
                                    <TableCell className="whitespace-nowrap tabular-nums">{item.deposeeLe ?? '—'}</TableCell>
                                    <TableCell className="min-w-44 whitespace-normal">
                                        <Statut demande={item} />
                                        {item.chambreAttribuee && <p className="mt-1 text-xs text-primary">Nouvelle chambre : {item.chambreAttribuee}</p>}
                                        {item.commentaireDecision && item.statut.ton === 'danger' && <p className="mt-1 text-xs text-red-700">Motif : {item.commentaireDecision}</p>}
                                    </TableCell>
                                    <TableCell className="text-right" onClick={(e) => e.stopPropagation()}>
                                        <RowActions>
                                            <RowAction label={item.urls.repondre ? 'Voir la demande et répondre' : 'Voir le détail de la demande'} icon={Eye} tone="view" onClick={() => setSuivi(item)} />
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
            <SuiviDialog demande={suivi} fermer={() => setSuivi(null)} repondre={repondre} />
            <ReponseDialog reponse={reponse} fermer={() => setReponse(null)} />
            <AnnulationDialog demande={aAnnuler} fermer={() => setAAnnuler(null)} />
        </div>
    );
}

/** Auteur de la demande : l'étudiant connecté, l'autre étudiant de la permutation ou le service. */
function Demandeur({ demande }: { demande: Reaffectation }) {
    if (demande.origine === 'admin') return <p className="text-gray-900">Service Accueil et Logements</p>;
    if (demande.demandeur) return <p className="text-gray-900">Vous</p>;

    return (
        <>
            <p className="text-gray-900">{demande.autreEtudiant?.nom ?? 'Un étudiant'}</p>
            {demande.autreEtudiant?.matricule && <p className="text-xs text-muted">{demande.autreEtudiant.matricule}</p>}
        </>
    );
}

/** Statut de la demande ; une permutation reçue attend la réponse de l'étudiant connecté. */
function Statut({ demande }: { demande: Reaffectation }) {
    if (demande.urls.repondre) return <Badge variant="warning">Réponse attendue</Badge>;

    return (
        <>
            <Badge variant={demande.statut.ton}>{demande.statut.libelle}</Badge>
            {demande.statut.detail && <p className="mt-1 text-xs text-muted">{demande.statut.detail}</p>}
        </>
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

/** Détail d'une demande : demandeur, chambres, explications et étapes, avec la réponse à une permutation reçue. */
function SuiviDialog({
    demande,
    fermer,
    repondre,
}: {
    demande: Reaffectation | null;
    fermer: () => void;
    repondre: (demande: Reaffectation, accepte: boolean) => void;
}) {
    const aRepondre = !!demande?.urls.repondre;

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
                            <Statut demande={demande} />
                            {aRepondre && (
                                <p className="mt-2 text-sm text-gray-900">
                                    Cet étudiant souhaite échanger sa chambre avec la vôtre. Si vous acceptez, le service Accueil et Logements décidera ensuite.
                                </p>
                            )}
                        </div>
                        <dl className="grid grid-cols-1 gap-x-6 gap-y-2 rounded-brand bg-surface p-3 text-sm sm:grid-cols-2">
                            <div className="min-w-0">
                                <dt className="text-xs text-muted">Demandeur</dt>
                                <dd className="break-words">
                                    <Demandeur demande={demande} />
                                </dd>
                            </div>
                            <Info libelle="Prise en charge souhaitée" valeur={demande.priseEnCharge} />
                            {demande.type === 'permutation' && (demande.demandeur || demande.origine === 'admin') && (
                                <Info
                                    libelle={demande.origine === 'admin' ? 'Autre étudiant' : 'Étudiant sollicité'}
                                    valeur={[demande.autreEtudiant?.nom, demande.autreEtudiant?.matricule].filter(Boolean).join(' · ')}
                                />
                            )}
                            <Info libelle={aRepondre ? 'Votre chambre' : 'Chambre de départ'} valeur={demande.chambreActuelle} />
                            {demande.type === 'permutation' && (
                                <Info libelle={demande.demandeur ? 'Chambre demandée' : 'Chambre proposée en échange'} valeur={demande.chambreProposee} />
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
                    {demande && aRepondre ? (
                        <>
                            <Button variant="outline" onClick={() => repondre(demande, false)} className="font-medium text-red-700 hover:bg-red-50">
                                <X {...ICON} />
                                Refuser
                            </Button>
                            <Button onClick={() => repondre(demande, true)} className="font-medium">
                                <Check {...ICON} />
                                Accepter la permutation
                            </Button>
                        </>
                    ) : (
                        <Button variant="outline" onClick={fermer}>
                            Fermer
                        </Button>
                    )}
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

/** Accord ou refus du second étudiant, avec un commentaire facultatif. */
function ReponseDialog({ reponse, fermer }: { reponse: { demande: Reaffectation; accepte: boolean } | null; fermer: () => void }) {
    const {
        register,
        handleSubmit,
        reset,
        setError,
        formState: { errors, isSubmitting },
    } = useForm<ReponsePermutation>({ resolver: zodResolver(reponsePermutationSchema), defaultValues: { commentaire: '' } });
    const accepte = reponse?.accepte ?? true;

    const valider = handleSubmit(async ({ commentaire }) => {
        if (!reponse?.demande.urls.repondre) return;
        const ok = await envoyer<ReponsePermutation>(reponse.demande.urls.repondre, { decision: accepte ? 'accepter' : 'refuser', commentaire }, { setError, champs: ['commentaire'] });
        if (ok) {
            reset();
            fermer();
        }
    });

    return (
        <Dialog open={!!reponse} onOpenChange={(ouvert) => !ouvert && !isSubmitting && fermer()}>
            <DialogContent className="max-w-lg">
                <form onSubmit={valider} noValidate className="flex min-h-0 flex-col">
                    <DialogHeader>
                        <DialogTitle>{accepte ? 'Accepter la permutation' : 'Refuser la permutation'}</DialogTitle>
                        <DialogDescription>
                            {accepte
                                ? 'La demande sera transmise au service Accueil et Logements. Vous changerez de chambre seulement si elle est validée.'
                                : 'La demande de permutation sera close. L’étudiant demandeur en sera informé dans son espace.'}
                        </DialogDescription>
                    </DialogHeader>
                    <DialogBody>
                        <Field id="reponse-commentaire" label="Commentaire" error={errors.commentaire?.message} hint="Facultatif · 1 000 caractères au plus">
                            <Textarea id="reponse-commentaire" rows={3} maxLength={1000} invalid={!!errors.commentaire} {...register('commentaire')} />
                        </Field>
                    </DialogBody>
                    <DialogFooter>
                        <Button variant="outline" onClick={fermer} disabled={isSubmitting}>
                            Retour
                        </Button>
                        <Button type="submit" disabled={isSubmitting} className={cn('font-medium', !accepte && 'bg-red-700 hover:bg-red-800')}>
                            {isSubmitting ? <Loader2 {...ICON} className="animate-spin" /> : accepte ? <Check {...ICON} /> : <X {...ICON} />}
                            {accepte ? 'Accepter' : 'Confirmer le refus'}
                        </Button>
                    </DialogFooter>
                </form>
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
