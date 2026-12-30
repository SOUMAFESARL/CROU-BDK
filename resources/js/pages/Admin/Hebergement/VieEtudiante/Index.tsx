import { Link, router } from '@inertiajs/react';
import { ChevronDown, Download, EllipsisVertical, FileSpreadsheet, FolderOpen, Printer, Search, UserCheck, UserX, X } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { DataTable, type DataTableColumn } from '@/components/data-table/data-table';
import { EtatDossierBadge } from '@/components/dossier/etat-dossier-badge';
import { colonnesNomPrenoms, nomComplet, type NomPrenoms } from '@/components/etudiant/colonnes-nom';
import { AdminLayout } from '@/components/layout/admin-layout';
import { ICON } from '@/components/layout/app-sidebar';
import { ConfirmDialog } from '@/components/feedback/confirm-dialog';
import { LienPdf } from '@/components/pdf/lien-pdf';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { Input } from '@/components/ui/input';
import { PageHeader } from '@/components/ui/page-header';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { StatCard, type KpiTone } from '@/components/ui/stat-card';
import { BadgeStatut } from '@/components/vie-etudiante/elements';
import type { Statut } from '@/components/vie-etudiante/types';
import { envoyer } from '@/lib/inertia-form';
import { nombre } from '@/lib/text';
import type { Paginated } from '@/types/global';

type Etudiant = NomPrenoms & {
    id: string;
    /** N° de ligne, continu d'une page à l'autre. */
    numero: number;
    /** Matricule, ou n° de table au bac d'un nouveau bachelier. */
    identifiant: string | null;
    situation: Statut;
    /** Note de conduite (« 18/20 ») ; null sans le droit de consulter la discipline. */
    conduite: Statut | null;
    /** Le compte ne peut plus se connecter (web et mobile). */
    compte_suspendu: boolean;
    /** Motif d'une suspension automatique (« Caution remboursée ») ; null si un agent l'a décidée. */
    motif_suspension: string | null;
    nombre_demandes: number;
    derniere_demande: { campagne: string | null; etat: string | null; statut: Statut | null } | null;
    url: string;
    /** Suspension / réactivation du compte ; null sans le droit. */
    compte_url: string | null;
};

type Filtres = { recherche: string; situation: string; statut: string };

type Props = {
    etudiants: Paginated<Etudiant>;
    /** Nombre d'étudiants par situation (clé vide : tous), pour la recherche et le statut en cours. */
    compteurs: Record<string, number>;
    filters: Filtres;
    /** Statuts de la dernière demande ; vide sans l'historique des demandes. */
    statuts: { value: string; label: string }[];
    /** L'agent peut consulter l'historique des demandes. */
    historique: boolean;
    /** L'agent peut consulter la note de conduite (discipline). */
    conduite: boolean;
    /** Liste à télécharger, filtres en cours appliqués (null : rien à exporter) ; `pdf` null au-delà de `limite_pdf` étudiants. */
    exports: { excel: string; pdf: string | null; limite_pdf: number } | null;
    urls: { index: string };
};

/** Valeur « sans filtre » des listes déroulantes (Radix refuse une valeur vide). */
const TOUS = 'tous';

const SITUATIONS: { cle: string; libelle: string; ton: KpiTone }[] = [
    { cle: '', libelle: 'Tous les étudiants', ton: 'blue' },
    { cle: 'resident', libelle: 'Résidents', ton: 'green' },
    { cle: 'ancien', libelle: 'Anciens résidents', ton: 'amber' },
    { cle: 'jamais_loge', libelle: 'Jamais logés', ton: 'plum' },
];

type Options = { historique: boolean; conduite: boolean; suspendre: (e: Etudiant) => void };

const colonnes = ({ historique, conduite, suspendre }: Options): DataTableColumn<Etudiant>[] => [
    { key: 'numero', header: 'N°', className: 'w-12 text-muted tabular-nums', cell: (e) => e.numero },
    ...colonnesNomPrenoms<Etudiant>((e) => e, { sous: (e) => e.identifiant ?? 'Sans matricule' }),
    ...(conduite ? ([{ key: 'conduite', header: 'Conduite', cell: (e) => (e.conduite ? <BadgeStatut statut={e.conduite} /> : '—') }] as DataTableColumn<Etudiant>[]) : []),
    ...(historique
        ? ([
              { key: 'nombre', header: 'Demandes', cell: (e) => nombre(e.nombre_demandes) },
              {
                  key: 'derniere',
                  header: 'Dernière demande',
                  cell: (e) =>
                      e.derniere_demande ? (
                          <div className="flex flex-wrap items-center gap-2">
                              <span className="text-gray-900">{e.derniere_demande.campagne ?? '—'}</span>
                              {/* Demande sans décision : état du dossier (brouillon, annulée…). */}
                              {e.derniere_demande.statut ? <BadgeStatut statut={e.derniere_demande.statut} /> : <EtatDossierBadge etat={e.derniere_demande.etat} />}
                          </div>
                      ) : (
                          '—'
                      ),
              },
          ] as DataTableColumn<Etudiant>[])
        : []),
    {
        key: 'situation',
        header: 'Situation',
        cell: (e) => (
            <div className="flex flex-wrap items-center gap-2">
                <BadgeStatut statut={e.situation} />
                {e.compte_suspendu && <Badge variant="danger">Compte suspendu</Badge>}
                {e.compte_suspendu && e.motif_suspension && <span className="text-xs text-muted">{e.motif_suspension}</span>}
            </div>
        ),
    },
    {
        key: 'actions',
        header: '',
        className: 'w-12 text-right',
        cell: (e) => (
            // Non modal : la fenêtre de confirmation s'ouvre dès la fermeture du menu.
            <DropdownMenu modal={false}>
                <DropdownMenuTrigger asChild>
                    <Button variant="ghost" size="icon" aria-label={`Actions pour ${nomComplet(e)}`} title="Actions">
                        <EllipsisVertical {...ICON} aria-hidden />
                    </Button>
                </DropdownMenuTrigger>
                <DropdownMenuContent align="end" className="w-56">
                    <DropdownMenuItem asChild className="cursor-pointer">
                        <Link href={e.url}>
                            <FolderOpen {...ICON} aria-hidden className="text-primary" /> Ouvrir le dossier
                        </Link>
                    </DropdownMenuItem>
                    {e.compte_url &&
                        (e.compte_suspendu ? (
                            <DropdownMenuItem className="cursor-pointer" onSelect={() => suspendre(e)}>
                                <UserCheck {...ICON} aria-hidden className="text-primary" /> Réactiver le compte
                            </DropdownMenuItem>
                        ) : (
                            <DropdownMenuItem variant="destructive" className="cursor-pointer" onSelect={() => suspendre(e)}>
                                <UserX {...ICON} aria-hidden /> Suspendre le compte
                            </DropdownMenuItem>
                        ))}
                </DropdownMenuContent>
            </DropdownMenu>
        ),
    },
];

/** Confirmation de la suspension (ou de la réactivation) du compte de connexion d'un étudiant. */
function CompteDialog({ etudiant, onClose }: { etudiant: Etudiant | null; onClose: () => void }) {
    const [envoi, setEnvoi] = useState(false);
    const suspendre = !etudiant?.compte_suspendu;
    const nom = etudiant ? nomComplet(etudiant) : '';

    const confirmer = async () => {
        if (!etudiant?.compte_url) return;
        setEnvoi(true);
        await envoyer(etudiant.compte_url, { suspendu: suspendre }, { method: 'patch', onSuccess: onClose });
        setEnvoi(false);
    };

    return (
        <ConfirmDialog
            open={etudiant !== null}
            onOpenChange={(ouvert) => !ouvert && onClose()}
            title={suspendre ? 'Suspendre le compte de cet étudiant ?' : 'Réactiver le compte de cet étudiant ?'}
            description={
                suspendre
                    ? `${nom} ne pourra plus se connecter, ni à l’espace étudiant ni à l’application mobile ; sa session en cours sera fermée. Son dossier, ses demandes et son logement ne changent pas.`
                    : `${nom} pourra de nouveau se connecter à l’espace étudiant et à l’application mobile.`
            }
            confirmLabel={suspendre ? 'Suspendre le compte' : 'Réactiver le compte'}
            confirmIcon={suspendre ? <UserX className="size-4" aria-hidden /> : <UserCheck className="size-4" aria-hidden />}
            onConfirm={() => void confirmer()}
            processing={envoi}
            danger={suspendre}
        />
    );
}

/** Vie résidentielle › Vie étudiante : retrouver un étudiant, logé ou non, pour ouvrir son dossier complet. */
export default function VieEtudianteIndex({ etudiants, compteurs, filters, statuts, historique, conduite, exports, urls }: Props) {
    const [recherche, setRecherche] = useState(filters.recherche);
    const [compte, setCompte] = useState<Etudiant | null>(null);
    const minuterie = useRef<number | undefined>(undefined);
    /** Derniers filtres demandés : une saisie et un choix de situation rapprochés ne s'annulent pas. */
    const demandes = useRef(filters);

    const appliquer = (valeurs: Partial<Filtres>) => {
        window.clearTimeout(minuterie.current);
        minuterie.current = undefined;
        demandes.current = { ...demandes.current, recherche: recherche.trim(), ...valeurs };
        router.get(urls.index, Object.fromEntries(Object.entries(demandes.current).filter(([, v]) => v)), { preserveState: true, preserveScroll: true, replace: true });
    };

    // Recherche côté serveur, lancée 400 ms après la dernière frappe.
    const rechercher = (valeur: string) => {
        setRecherche(valeur);
        window.clearTimeout(minuterie.current);
        minuterie.current = window.setTimeout(() => appliquer({ recherche: valeur.trim() }), 400);
    };
    useEffect(() => () => window.clearTimeout(minuterie.current), []);

    // Le champ suit les filtres renvoyés par le serveur, sauf pendant une saisie.
    useEffect(() => {
        demandes.current = filters;
        if (minuterie.current === undefined) setRecherche((saisie) => (saisie.trim() === filters.recherche ? saisie : filters.recherche));
    }, [filters]);

    const filtreActif = Boolean(filters.recherche || filters.situation || filters.statut);
    const reinitialiser = () => {
        setRecherche('');
        appliquer({ recherche: '', situation: '', statut: '' });
    };

    return (
        <AdminLayout title="Vie étudiante">
            <PageHeader
                title="Vie étudiante"
            />

            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-4">
                {SITUATIONS.map(({ cle, libelle, ton }) => (
                    <StatCard key={cle} tone={ton} label={libelle} value={nombre(compteurs[cle])} selected={filters.situation === cle} onClick={() => appliquer({ situation: cle })} />
                ))}
            </div>

            <section className="mt-6">
                <div className="mb-3 flex items-baseline justify-between gap-3">
                    <h2 className="text-base font-medium text-gray-900">{SITUATIONS.find(({ cle }) => cle === filters.situation)?.libelle}</h2>
                    <span className="text-sm text-muted">{nombre(etudiants.total)} étudiant(s)</span>
                </div>
                <DataTable
                    columns={colonnes({ historique, conduite, suspendre: setCompte })}
                    data={etudiants}
                    rowKey={(e) => e.id}
                    rowHref={(e) => e.url}
                    toolbar={
                        <>
                            <div className="w-full sm:w-80">
                                <Input
                                    type="search"
                                    value={recherche}
                                    onChange={(event) => rechercher(event.target.value)}
                                    placeholder={historique ? 'Nom, matricule, n° de demande…' : 'Nom, matricule…'}
                                    aria-label="Rechercher un étudiant"
                                    maxLength={100}
                                    icon={<Search />}
                                    className="h-9 text-[13px]"
                                />
                            </div>
                            <div className="w-full sm:w-48">
                                <Select value={filters.situation || TOUS} onValueChange={(valeur) => appliquer({ situation: valeur === TOUS ? '' : valeur })}>
                                    <SelectTrigger className="h-9 text-[13px]" aria-label="Filtrer par situation">
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {SITUATIONS.map(({ cle, libelle }) => (
                                            <SelectItem key={cle || TOUS} value={cle || TOUS}>
                                                {cle ? libelle : 'Toutes les situations'}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                            </div>
                            {statuts.length > 0 && (
                                <div className="w-full sm:w-60">
                                    <Select value={filters.statut || TOUS} onValueChange={(valeur) => appliquer({ statut: valeur === TOUS ? '' : valeur })}>
                                        <SelectTrigger className="h-9 text-[13px]" aria-label="Filtrer par statut de la dernière demande">
                                            <SelectValue />
                                        </SelectTrigger>
                                        <SelectContent>
                                            <SelectItem value={TOUS}>Dernière demande : toutes</SelectItem>
                                            {statuts.map(({ value, label }) => (
                                                <SelectItem key={value} value={value}>
                                                    {label}
                                                </SelectItem>
                                            ))}
                                        </SelectContent>
                                    </Select>
                                </div>
                            )}
                            <div className="flex shrink-0 items-center gap-2 sm:ml-auto">
                                {filtreActif && (
                                    <Button variant="ghost" size="sm" className="h-9" onClick={reinitialiser}>
                                        <X className="size-4" aria-hidden /> Réinitialiser
                                    </Button>
                                )}
                                {exports && (
                                    <DropdownMenu modal={false}>
                                        <DropdownMenuTrigger asChild>
                                            <Button variant="secondary" size="sm" className="h-10 px-4">
                                                <Download {...ICON} aria-hidden /> Exporter <ChevronDown {...ICON} aria-hidden />
                                            </Button>
                                        </DropdownMenuTrigger>
                                        <DropdownMenuContent align="end" className="w-56">
                                            <DropdownMenuItem asChild className="cursor-pointer">
                                                <a href={exports.excel}>
                                                    <FileSpreadsheet {...ICON} aria-hidden /> Excel (.xlsx)
                                                </a>
                                            </DropdownMenuItem>
                                            {exports.pdf ? (
                                                <DropdownMenuItem asChild className="cursor-pointer">
                                                    <LienPdf href={exports.pdf} titre="Liste des étudiants">
                                                        <Printer {...ICON} aria-hidden /> Imprimer (PDF)
                                                    </LienPdf>
                                                </DropdownMenuItem>
                                            ) : (
                                                <DropdownMenuItem disabled>
                                                    <Printer {...ICON} aria-hidden /> PDF : {nombre(exports.limite_pdf)} étudiants au plus
                                                </DropdownMenuItem>
                                            )}
                                        </DropdownMenuContent>
                                    </DropdownMenu>
                                )}
                            </div>
                        </>
                    }
                    emptyMessage={filtreActif ? 'Aucun étudiant ne correspond à ces critères.' : 'Aucun étudiant enregistré.'}
                />
            </section>

            <CompteDialog etudiant={compte} onClose={() => setCompte(null)} />
        </AdminLayout>
    );
}
