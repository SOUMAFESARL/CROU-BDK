import { DoorOpen, Eye, Plus } from 'lucide-react';
import { useState } from 'react';
import { RowAction, RowActions } from '@/components/data-table/row-action';
import { DemandeSortie, type FormulaireSortie } from '@/components/etudiant/demande-sortie';
import { Vide } from '@/components/etudiant/panneau';
import { ICON } from '@/components/layout/app-sidebar';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Dialog, DialogBody, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { cn } from '@/lib/utils';

type Ton = 'success' | 'warning' | 'danger' | 'neutral' | 'info';

/** Données de l'onglet « Sortie de chambre » (App\Services\EtudiantDemandes::sortie). */
export type SortieProps = {
    enCours: {
        id: string;
        chambre: string | null;
        residence: string | null;
        date: string | null;
        motif: string;
        deposeeLe: string | null;
        approuvee: boolean;
        decideeLe: string | null;
    } | null;
    historique: {
        id: string;
        chambre: string | null;
        residence: string | null;
        date: string | null;
        motif: string | null;
        deposeeLe: string | null;
        decideeLe: string | null;
        statut: { libelle: string; ton: Ton };
        motifDecision: string | null;
    }[];
    formulaire: FormulaireSortie | null;
};

/** Ligne du tableau : la demande en cours et les demandes passées partagent la même forme. */
type LigneSortie = {
    id: string;
    chambre: string | null;
    residence: string | null;
    date: string | null;
    motif: string | null;
    deposeeLe: string | null;
    decideeLe: string | null;
    statut: { libelle: string; ton: Ton };
    motifDecision: string | null;
    enCours: boolean;
    approuvee: boolean;
};

type Etape = { titre: string; detail: string | null; etat: 'fait' | 'en_cours' | 'a_venir' | 'rejete' };

/**
 * Onglet « Sortie de chambre » : tableau des demandes (la demande en cours en tête), détail au clic sur une ligne,
 * formulaire de nouvelle demande en fenêtre modale.
 */
export function SortiesChambreEtudiant({ sortie }: { sortie: SortieProps }) {
    const { enCours, historique, formulaire } = sortie;
    const [nouvelle, setNouvelle] = useState(false);
    const [suivi, setSuivi] = useState<LigneSortie | null>(null);

    const lignes: LigneSortie[] = [
        ...(enCours
            ? [
                  {
                      ...enCours,
                      statut: enCours.approuvee ? { libelle: 'Approuvée', ton: 'success' as Ton } : { libelle: 'En attente', ton: 'warning' as Ton },
                      motifDecision: null,
                      enCours: true,
                  },
              ]
            : []),
        ...historique.map((item) => ({ ...item, enCours: false, approuvee: item.statut.ton === 'success' })),
    ];
    const blocage = formulaire
        ? null
        : enCours
          ? 'Une demande de sortie est déjà en cours de traitement.'
          : 'Une chambre active est nécessaire pour déposer une demande de sortie.';

    return (
        <div className="flex flex-col gap-4">
            <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                <div className="min-w-0">
                    <h3 className="text-sm font-medium text-gray-900">Demandes de sortie de chambre</h3>
                    {blocage && <p className="mt-0.5 text-xs text-muted">{blocage}</p>}
                </div>
                <Button onClick={() => setNouvelle(true)} disabled={!formulaire} className="w-full font-medium sm:w-auto">
                    <Plus {...ICON} />
                    Nouvelle demande
                </Button>
            </div>

            {lignes.length === 0 ? (
                <Vide icone={DoorOpen}>Vous n’avez déposé aucune demande de sortie de chambre.</Vide>
            ) : (
                <div className="overflow-hidden rounded-brand border">
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>Chambre</TableHead>
                                <TableHead>Motif</TableHead>
                                <TableHead>Sortie prévue</TableHead>
                                <TableHead>Déposée le</TableHead>
                                <TableHead>Statut</TableHead>
                                <TableHead className="text-right">
                                    <span className="sr-only">Actions</span>
                                </TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {lignes.map((item) => (
                                <TableRow key={item.id} onClick={() => setSuivi(item)} className="cursor-pointer">
                                    <TableCell>
                                        <p className="font-medium whitespace-nowrap text-gray-900">Chambre {item.chambre ?? '—'}</p>
                                        {item.residence && <p className="text-xs whitespace-nowrap text-muted">{item.residence}</p>}
                                    </TableCell>
                                    <TableCell className="min-w-40 whitespace-normal">{item.motif ?? '—'}</TableCell>
                                    <TableCell className="whitespace-nowrap tabular-nums">{item.date ?? '—'}</TableCell>
                                    <TableCell className="whitespace-nowrap tabular-nums">{item.deposeeLe ?? '—'}</TableCell>
                                    <TableCell className="min-w-40 whitespace-normal">
                                        <Badge variant={item.statut.ton}>{item.statut.libelle}</Badge>
                                        {item.motifDecision && item.statut.ton === 'danger' && <p className="mt-1 text-xs text-red-700">Motif : {item.motifDecision}</p>}
                                    </TableCell>
                                    <TableCell className="text-right" onClick={(e) => e.stopPropagation()}>
                                        <RowActions>
                                            <RowAction label="Voir le détail de la demande" icon={Eye} tone="view" onClick={() => setSuivi(item)} />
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
                            <DialogTitle>Demande de sortie de chambre</DialogTitle>
                            <DialogDescription>Les champs marqués d’un astérisque (*) sont obligatoires.</DialogDescription>
                        </DialogHeader>
                        <DemandeSortie formulaire={formulaire} dansModale onEnvoyee={() => setNouvelle(false)} />
                    </DialogContent>
                </Dialog>
            )}
            <SuiviDialog demande={suivi} fermer={() => setSuivi(null)} />
        </div>
    );
}

/** Étapes affichées dans le détail, selon l'avancement de la demande. */
function etapes(demande: LigneSortie): Etape[] {
    const depot: Etape = { titre: 'Demande déposée', detail: demande.deposeeLe, etat: 'fait' };
    if (demande.enCours) {
        return [
            depot,
            demande.approuvee
                ? { titre: 'Demande approuvée', detail: demande.decideeLe, etat: 'fait' }
                : { titre: 'En attente de validation', detail: 'En cours', etat: 'en_cours' },
            {
                titre: 'État des lieux et clôture',
                detail: demande.approuvee ? 'À réaliser avec le service Logement' : 'À venir',
                etat: demande.approuvee ? 'en_cours' : 'a_venir',
            },
        ];
    }
    if (demande.statut.ton === 'success') {
        return [depot, { titre: 'Demande approuvée', detail: demande.decideeLe, etat: 'fait' }, { titre: 'État des lieux et clôture', detail: null, etat: 'fait' }];
    }

    return [depot, { titre: demande.statut.ton === 'danger' ? 'Demande refusée' : 'Demande annulée', detail: demande.decideeLe, etat: 'rejete' }];
}

function SuiviDialog({ demande, fermer }: { demande: LigneSortie | null; fermer: () => void }) {
    return (
        <Dialog open={!!demande} onOpenChange={(ouvert) => !ouvert && fermer()}>
            <DialogContent className="max-w-2xl">
                <DialogHeader>
                    <DialogTitle>Sortie de chambre · Chambre {demande?.chambre ?? '—'}</DialogTitle>
                    <DialogDescription>{demande?.deposeeLe ? `Déposée le ${demande.deposeeLe}` : 'Suivi de la demande'}</DialogDescription>
                </DialogHeader>
                {demande && (
                    <DialogBody className="flex flex-col gap-4">
                        <div>
                            <Badge variant={demande.statut.ton}>{demande.statut.libelle}</Badge>
                        </div>
                        <dl className="grid grid-cols-1 gap-x-6 gap-y-2 rounded-brand bg-surface p-3 text-sm sm:grid-cols-2">
                            <Info libelle="Chambre" valeur={demande.chambre ? `Chambre ${demande.chambre}` : null} />
                            <Info libelle="Résidence" valeur={demande.residence} />
                            <Info libelle="Sortie souhaitée" valeur={demande.date} />
                            <Info libelle="Motif" valeur={demande.motif} />
                            <Info libelle="Référence" valeur={demande.id} />
                        </dl>
                        {demande.motifDecision && (
                            <div>
                                <p className="mb-1.5 text-sm font-medium text-gray-800">Motif de la décision</p>
                                <p className="rounded-brand border p-3 text-sm break-words whitespace-pre-line text-gray-900">{demande.motifDecision}</p>
                            </div>
                        )}
                        <div>
                            <p className="mb-1.5 text-sm font-medium text-gray-800">Étapes</p>
                            <ol className="flex flex-col gap-3 border-l border-gray-200 py-1 pl-4">
                                {etapes(demande).map((etape) => (
                                    <li key={etape.titre} className="relative">
                                        <span
                                            aria-hidden
                                            className={cn(
                                                'absolute top-1.5 -left-[21px] size-2.5 rounded-full border-2 border-white',
                                                etape.etat === 'fait' ? 'bg-secondary' : etape.etat === 'en_cours' ? 'bg-accent' : etape.etat === 'rejete' ? 'bg-red-500' : 'bg-gray-300',
                                            )}
                                        />
                                        <p className={cn('text-sm', etape.etat === 'a_venir' ? 'text-muted' : 'font-medium text-gray-900', etape.etat === 'rejete' && 'text-red-700')}>
                                            {etape.titre}
                                        </p>
                                        {etape.detail && <p className="text-xs text-muted tabular-nums">{etape.detail}</p>}
                                    </li>
                                ))}
                            </ol>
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

function Info({ libelle, valeur }: { libelle: string; valeur: string | null | undefined }) {
    return (
        <div className="min-w-0">
            <dt className="text-xs text-muted">{libelle}</dt>
            <dd className={cn('break-words', valeur ? 'text-gray-900' : 'text-gray-400')}>{valeur || 'Non renseigné'}</dd>
        </div>
    );
}
