import { router } from '@inertiajs/react';
import { ArrowLeftRight, ArrowRight, ChartColumn, Download, Eye, History, PenLine, Plus, Search, X } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { DataTable, type DataTableColumn } from '@/components/data-table/data-table';
import { RowAction, RowActions } from '@/components/data-table/row-action';
import { AdminLayout } from '@/components/layout/admin-layout';
import { ICON } from '@/components/layout/app-sidebar';
import { DetailsDialog, libelleMotif, NouvelleDialog, TraiterDialog, TYPES, type ChambreLibre, type ReaffectationLigne, type Resident } from '@/components/reaffectations/shared';
import { Badge } from '@/components/ui/badge';
import { Button, buttonVariants } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { PageHeader } from '@/components/ui/page-header';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { StatCard } from '@/components/ui/stat-card';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { Tabs, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { dateFr, nombre } from '@/lib/text';
import { cn } from '@/lib/utils';
import type { Paginated } from '@/types/global';

type Onglet = '' | 'a_traiter' | 'attente_accord' | 'executees' | 'closes';
type Filtres = { onglet: Onglet; type: string; motif: string; cite: string; annee: number | null; q: string };

type Bilan = {
    annee: number;
    total: number;
    types: Record<'reaffectation' | 'permutation', number>;
    motifs: Record<string, number>;
    cites: { id: string; cite: string; total: number; motifs: Record<string, number> }[];
};

type Props = {
    reaffectations: Paginated<ReaffectationLigne>;
    compteurs: Record<Onglet, number>;
    filters: Filtres;
    bilan: Bilan;
    annees: number[];
    cites: { id: string; nom: string }[];
    types: Record<string, string>;
    motifs: Record<string, string>;
    chambres: ChambreLibre[];
    residents: Resident[];
    urls: { index: string; store: string | null; export: string | null };
};

const TOUS = 'tous';

const ONGLETS: { cle: Onglet; label: string }[] = [
    { cle: '', label: 'Toutes' },
    { cle: 'a_traiter', label: 'À traiter' },
    { cle: 'attente_accord', label: 'Accord attendu' },
    { cle: 'executees', label: 'Exécutées' },
    { cle: 'closes', label: 'Rejetées ou annulées' },
];

/** Réaffectations dans une nouvelle chambre et permutations : demandes à traiter, décisions du service, historique et bilan annuel. */
export default function ReaffectationsIndex({ reaffectations, compteurs, filters, bilan, annees, cites, motifs, chambres, residents, urls }: Props) {
    const [vue, setVue] = useState<'historique' | 'bilan'>(() =>
        typeof window !== 'undefined' && new URL(window.location.href).searchParams.get('vue') === 'bilan' ? 'bilan' : 'historique',
    );
    const [aTraiter, setATraiter] = useState<ReaffectationLigne | null>(null);
    const [details, setDetails] = useState<ReaffectationLigne | null>(null);
    const [nouvelle, setNouvelle] = useState(false);
    const [recherche, setRecherche] = useState(filters.q);
    const premierRendu = useRef(true);

    const filtrer = (valeurs: Partial<Filtres>) => {
        const suivants = { ...filters, q: recherche.trim(), ...valeurs, vue: vue === 'bilan' ? 'bilan' : '' };
        router.get(urls.index, Object.fromEntries(Object.entries(suivants).filter(([, valeur]) => valeur)), { preserveState: true, preserveScroll: true, replace: true });
    };
    const filtreActif = Boolean(filters.type || filters.motif || filters.cite || filters.annee || filters.q);

    // Recherche lancée 350 ms après la dernière frappe.
    useEffect(() => {
        if (premierRendu.current) {
            premierRendu.current = false;
            return;
        }
        if (recherche.trim() === filters.q) return;
        const minuteur = window.setTimeout(() => filtrer({}), 350);
        return () => window.clearTimeout(minuteur);
    }, [recherche]);

    const changerVue = (valeur: string) => {
        setVue(valeur as 'historique' | 'bilan');
        const url = new URL(window.location.href);
        if (valeur === 'bilan') url.searchParams.set('vue', 'bilan');
        else url.searchParams.delete('vue');
        window.history.replaceState(window.history.state, '', url);
    };

    const colonnes: DataTableColumn<ReaffectationLigne>[] = [
        {
            key: 'demande',
            header: 'Demande',
            cell: (r) => (
                <div className="whitespace-nowrap">
                    <p className="font-medium text-gray-900">{r.numero}</p>
                    <p className="text-xs text-muted">{dateFr(r.date)}</p>
                </div>
            ),
        },
        {
            key: 'etudiants',
            header: 'Résident(s)',
            cell: (r) => (
                <div className="min-w-44">
                    <p className="font-medium text-gray-900">{r.etudiant?.nom ?? 'Étudiant supprimé'}</p>
                    {r.etudiant?.matricule && <p className="text-xs text-muted">{r.etudiant.matricule}</p>}
                    {r.tiers && (
                        <p className="mt-1 flex items-center gap-1 text-xs text-gray-900">
                            <ArrowLeftRight className="size-3.5 text-muted" aria-hidden /> {r.tiers.nom}
                            {r.tiers.matricule && <span className="text-muted"> · {r.tiers.matricule}</span>}
                        </p>
                    )}
                </div>
            ),
        },
        {
            key: 'type',
            header: 'Type',
            cell: (r) => <Badge variant={r.type === 'permutation' ? 'info' : 'success'}>{TYPES[r.type]}</Badge>,
        },
        {
            key: 'motif',
            header: 'Motif',
            cell: (r) => <span className="text-sm text-gray-900">{libelleMotif(r, motifs)}</span>,
        },
        {
            key: 'chambres',
            header: 'Chambres',
            cell: (r) => {
                const arrivee = r.numero_chambre_destination ?? r.numero_chambre_tiers;
                return (
                    <div className="text-sm whitespace-nowrap">
                        <p className="text-gray-900" title={r.chambre_origine ?? undefined}>
                            {r.numero_chambre_origine ?? '—'}
                        </p>
                        {arrivee && (
                            <p
                                className={cn('flex items-center gap-1 text-xs', r.numero_chambre_destination ? 'text-primary' : 'text-muted')}
                                title={(r.chambre_destination ?? r.chambre_tiers) ?? undefined}
                            >
                                <ArrowRight className="size-3.5" aria-hidden />
                                {arrivee}
                            </p>
                        )}
                    </div>
                );
            },
        },
        {
            key: 'statut',
            header: 'Statut',
            cell: (r) => (
                <div className="flex flex-col gap-1">
                    <Badge variant={r.statut.ton}>{r.statut.libelle}</Badge>
                    {r.traite_at && <p className="text-xs whitespace-nowrap text-muted">{[r.traite_par, dateFr(r.traite_at)].filter(Boolean).join(' · ')}</p>}
                </div>
            ),
        },
        {
            key: 'actions',
            header: <span className="sr-only">Actions</span>,
            className: 'text-right',
            cell: (r) => (
                <RowActions>
                    <RowAction label="Voir le détail et l’historique" icon={Eye} tone="view" onClick={() => setDetails(r)} />
                    {r.url_traiter && <RowAction label="Traiter la demande" icon={PenLine} tone="edit" onClick={() => setATraiter(r)} />}
                </RowActions>
            ),
        },
    ];

    return (
        <AdminLayout title="Réaffectations et permutations">
            <PageHeader
                title="Réaffectations et permutations"
                description="Changements de chambre pour raison de santé ou conflit entre colocataires : demandes des étudiants, décisions du service et bilan annuel."
                actions={
                    <>
                        {urls.export && (
                            <a href={urls.export} className={cn(buttonVariants({ variant: 'outline', size: 'sm' }), 'h-10 px-4')}>
                                <Download {...ICON} aria-hidden /> Exporter (CSV)
                            </a>
                        )}
                        {urls.store && (
                            <Button size="sm" className="h-10 px-4" onClick={() => setNouvelle(true)}>
                                <Plus {...ICON} aria-hidden /> Nouvelle réaffectation
                            </Button>
                        )}
                    </>
                }
            />

            <div className="mb-5 grid grid-cols-2 gap-3 lg:grid-cols-4">
                <StatCard label="À traiter" value={nombre(compteurs.a_traiter)} tone="amber" highlight={compteurs.a_traiter > 0} extra={compteurs.a_traiter > 0 ? 'Décision attendue' : undefined} />
                <StatCard label="Accord de l’autre étudiant attendu" value={nombre(compteurs.attente_accord)} tone="blue" />
                <StatCard label={`Exécutées en ${bilan.annee}`} value={nombre(bilan.total)} tone="green" />
                <StatCard label={`Permutations en ${bilan.annee}`} value={nombre(bilan.types.permutation)} tone="plum" extra={`${nombre(bilan.types.reaffectation)} réaffectation(s)`} />
            </div>

            <Tabs value={vue} onValueChange={changerVue} className="mb-4">
                <TabsList aria-label="Vues">
                    <TabsTrigger value="historique">
                        <History {...ICON} aria-hidden /> Historique
                    </TabsTrigger>
                    <TabsTrigger value="bilan">
                        <ChartColumn {...ICON} aria-hidden /> Bilan par motif et par cité
                    </TabsTrigger>
                </TabsList>
            </Tabs>

            {vue === 'historique' ? (
                <>
                    <Tabs value={filters.onglet || TOUS} onValueChange={(valeur) => filtrer({ onglet: valeur === TOUS ? '' : (valeur as Onglet) })} className="mb-4">
                        <TabsList aria-label="Demandes par statut">
                            {ONGLETS.map((onglet) => (
                                <TabsTrigger key={onglet.cle || TOUS} value={onglet.cle || TOUS} className="focus-visible:ring-0">
                                    {onglet.label}
                                    <span className="rounded-sm bg-surface px-1.5 text-xs text-muted tabular-nums">{nombre(compteurs[onglet.cle] ?? 0)}</span>
                                </TabsTrigger>
                            ))}
                        </TabsList>
                    </Tabs>

                    <div className="rounded-brand border bg-white">
                        <DataTable
                            columns={colonnes}
                            data={reaffectations}
                            rowKey={(r) => r.id}
                            toolbar={
                                <>
                                    <div className="grid flex-1 grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-5">
                                        <Input
                                            type="search"
                                            aria-label="Rechercher"
                                            placeholder="Nom, matricule ou n° de demande"
                                            icon={<Search />}
                                            value={recherche}
                                            onChange={(event) => setRecherche(event.target.value)}
                                            className="h-10"
                                        />
                                        <Filtre libelle="Tous les types" aria="Filtrer par type" valeur={filters.type} options={TYPES} onChange={(type) => filtrer({ type })} />
                                        <Filtre libelle="Tous les motifs" aria="Filtrer par motif" valeur={filters.motif} options={motifs} onChange={(motif) => filtrer({ motif })} />
                                        <Filtre
                                            libelle="Toutes les cités"
                                            aria="Filtrer par cité de départ"
                                            valeur={filters.cite}
                                            options={Object.fromEntries(cites.map((c) => [c.id, c.nom]))}
                                            onChange={(cite) => filtrer({ cite })}
                                        />
                                        <Filtre
                                            libelle="Toutes les années"
                                            aria="Filtrer par année de la demande"
                                            valeur={filters.annee ? String(filters.annee) : ''}
                                            options={Object.fromEntries(annees.map((a) => [String(a), String(a)]))}
                                            onChange={(annee) => filtrer({ annee: annee ? Number(annee) : null })}
                                        />
                                    </div>
                                    {filtreActif && (
                                        <Button
                                            variant="ghost"
                                            size="sm"
                                            className="h-10"
                                            onClick={() => {
                                                setRecherche('');
                                                filtrer({ type: '', motif: '', cite: '', annee: null, q: '' });
                                            }}
                                        >
                                            <X className="size-4" aria-hidden /> Réinitialiser
                                        </Button>
                                    )}
                                </>
                            }
                            emptyMessage={
                                <span className="flex flex-col items-center gap-2">
                                    <ArrowLeftRight {...ICON} aria-hidden />
                                    {filtreActif ? 'Aucune demande ne correspond à ces filtres.' : 'Aucune réaffectation ni permutation pour ce statut.'}
                                </span>
                            }
                        />
                    </div>
                </>
            ) : (
                <BilanAnnuel bilan={bilan} annees={annees} motifs={motifs} onAnnee={(annee) => filtrer({ annee })} />
            )}

            <TraiterDialog ligne={aTraiter} chambres={chambres} motifs={motifs} onClose={() => setATraiter(null)} />
            <DetailsDialog ligne={details} motifs={motifs} onClose={() => setDetails(null)} />
            {urls.store && <NouvelleDialog ouvert={nouvelle} url={urls.store} residents={residents} chambres={chambres} motifs={motifs} onClose={() => setNouvelle(false)} />}
        </AdminLayout>
    );
}

function Filtre({ libelle, aria, valeur, options, onChange }: { libelle: string; aria: string; valeur: string; options: Record<string, string>; onChange: (valeur: string) => void }) {
    return (
        <Select value={valeur || TOUS} onValueChange={(v) => onChange(v === TOUS ? '' : v)}>
            <SelectTrigger className="h-10" aria-label={aria}>
                <SelectValue />
            </SelectTrigger>
            <SelectContent>
                <SelectItem value={TOUS}>{libelle}</SelectItem>
                {Object.entries(options).map(([cle, texte]) => (
                    <SelectItem key={cle} value={cle}>
                        {texte}
                    </SelectItem>
                ))}
            </SelectContent>
        </Select>
    );
}

/** Réaffectations exécutées pendant l'année : nombre par motif et par cité de départ (bilan annuel du S/DAL). */
function BilanAnnuel({ bilan, annees, motifs, onAnnee }: { bilan: Bilan; annees: number[]; motifs: Record<string, string>; onAnnee: (annee: number) => void }) {
    const codes = Object.keys(motifs);

    return (
        <div className="flex flex-col gap-4">
            <div className="flex flex-wrap items-end justify-between gap-3">
                <div className="w-48">
                    <label htmlFor="bilan-annee" className="mb-1.5 block text-sm font-medium text-gray-800">
                        Année d’exécution
                    </label>
                    <Select value={String(bilan.annee)} onValueChange={(valeur) => onAnnee(Number(valeur))}>
                        <SelectTrigger id="bilan-annee" className="h-10">
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            {annees.map((annee) => (
                                <SelectItem key={annee} value={String(annee)}>
                                    {annee}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>
                </div>
            </div>

            <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
                <StatCard label="Total exécuté" value={nombre(bilan.total)} tone="green" />
                {codes.map((code, index) => (
                    <StatCard key={code} label={motifs[code]} value={nombre(bilan.motifs[code] ?? 0)} tone={(['amber', 'blue', 'plum'] as const)[index % 3]} />
                ))}
            </div>

            <div className="overflow-x-auto rounded-brand border bg-white">
                <Table>
                    <TableHeader>
                        <TableRow>
                            <TableHead>Cité de départ</TableHead>
                            {codes.map((code) => (
                                <TableHead key={code} className="text-right">
                                    {motifs[code]}
                                </TableHead>
                            ))}
                            <TableHead className="text-right">Total</TableHead>
                        </TableRow>
                    </TableHeader>
                    <TableBody>
                        {bilan.cites.length === 0 ? (
                            <TableRow>
                                <TableCell colSpan={codes.length + 2} className="py-8 text-center text-sm text-muted">
                                    Aucune réaffectation ni permutation exécutée en {bilan.annee}.
                                </TableCell>
                            </TableRow>
                        ) : (
                            <>
                                {bilan.cites.map((ligne) => (
                                    <TableRow key={ligne.id || 'sans-cite'}>
                                        <TableCell className="font-medium text-gray-900">{ligne.cite}</TableCell>
                                        {codes.map((code) => (
                                            <TableCell key={code} className="text-right tabular-nums">
                                                {nombre(ligne.motifs[code] ?? 0)}
                                            </TableCell>
                                        ))}
                                        <TableCell className="text-right font-medium tabular-nums">{nombre(ligne.total)}</TableCell>
                                    </TableRow>
                                ))}
                                <TableRow className="bg-surface">
                                    <TableCell className="font-medium text-gray-900">Total</TableCell>
                                    {codes.map((code) => (
                                        <TableCell key={code} className="text-right font-medium tabular-nums">
                                            {nombre(bilan.motifs[code] ?? 0)}
                                        </TableCell>
                                    ))}
                                    <TableCell className="text-right font-medium tabular-nums">{nombre(bilan.total)}</TableCell>
                                </TableRow>
                            </>
                        )}
                    </TableBody>
                </Table>
            </div>
            <p className="text-xs text-muted">
                Une permutation compte pour une opération, rattachée à la cité du demandeur. Réaffectations : {nombre(bilan.types.reaffectation)} · permutations : {nombre(bilan.types.permutation)}.
            </p>
        </div>
    );
}
