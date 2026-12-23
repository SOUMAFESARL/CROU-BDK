import { router } from '@inertiajs/react';
import { ArrowLeftRight, ArrowRight, ChevronDown, Download, Eye, FileSpreadsheet, HourglassCog, Plus, Printer, Search, X } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { DataTable, type DataTableColumn } from '@/components/data-table/data-table';
import { RowAction, RowActions } from '@/components/data-table/row-action';
import { AdminLayout } from '@/components/layout/admin-layout';
import { ICON } from '@/components/layout/app-sidebar';
import { DetailsDialog, libelleMotif, NouvelleDialog, TraiterDialog, TYPES, type ChambreLibre, type ReaffectationLigne, type Resident } from '@/components/reaffectations/shared';
import { LienPdf } from '@/components/pdf/lien-pdf';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { Input } from '@/components/ui/input';
import { PageHeader } from '@/components/ui/page-header';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { StatCard } from '@/components/ui/stat-card';
import { dateFr, nombre } from '@/lib/text';
import { cn } from '@/lib/utils';
import type { Paginated } from '@/types/global';

type Onglet = '' | 'a_traiter' | 'acceptees' | 'refusees';
type Filtres = { onglet: Onglet; type: string; statut: string; motif: string; cite: string; annee: number | null; q: string };

type Props = {
    reaffectations: Paginated<ReaffectationLigne>;
    compteurs: Record<Onglet, number>;
    filters: Filtres;
    types: Record<string, string>;
    motifs: Record<string, string>;
    statuts: Record<string, string>;
    chambres: ChambreLibre[];
    residents: Resident[];
    urls: { index: string; store: string | null; export: { csv: string; pdf: string } | null };
};

const TOUS = 'tous';

/** Indicateurs du haut de page : chacun filtre le tableau sur ses demandes. */
const INDICATEURS: { cle: Onglet; label: string; tone: 'blue' | 'amber' | 'green' | 'red' }[] = [
    { cle: '', label: 'Toutes les demandes', tone: 'blue' },
    { cle: 'a_traiter', label: 'À traiter', tone: 'amber' },
    { cle: 'acceptees', label: 'Demandes acceptées', tone: 'green' },
    { cle: 'refusees', label: 'Demandes refusées', tone: 'red' },
];

/** Réaffectations dans une nouvelle chambre et permutations : demandes à traiter, décisions du service et historique. */
export default function ReaffectationsIndex({ reaffectations, compteurs, filters, motifs, statuts, chambres, residents, urls }: Props) {
    const [aTraiter, setATraiter] = useState<ReaffectationLigne | null>(null);
    const [details, setDetails] = useState<ReaffectationLigne | null>(null);
    const [nouvelle, setNouvelle] = useState(false);
    const [recherche, setRecherche] = useState(filters.q);
    const premierRendu = useRef(true);
    // Rechargement du tableau en cours (indicateur, recherche, type) : le tableau s'estompe le temps de la réponse.
    const [chargement, setChargement] = useState(false);

    const filtrer = (valeurs: Partial<Filtres>) => {
        const suivants = { ...filters, q: recherche.trim(), ...valeurs, motif: '', cite: '', annee: null };
        router.get(urls.index, Object.fromEntries(Object.entries(suivants).filter(([, valeur]) => valeur)), {
            preserveState: true,
            preserveScroll: true,
            replace: true,
            onStart: () => setChargement(true),
            onFinish: () => setChargement(false),
        });
    };
    const filtreActif = Boolean(filters.type || filters.statut || filters.q);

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
                    {r.url_traiter && <RowAction label="Traiter la demande" icon={HourglassCog} tone="edit" onClick={() => setATraiter(r)} />}
                </RowActions>
            ),
        },
    ];

    return (
        <AdminLayout title="Réaffectations et permutations">
            <PageHeader
                title="Réaffectations et permutations"
                // Sur la ligne du titre, séparateur conservé sous l'en-tête.
                aside={
                    urls.store && (
                        <Button size="sm" className="h-10 px-4" onClick={() => setNouvelle(true)}>
                            <Plus {...ICON} aria-hidden /> Nouvelle réaffectation
                        </Button>
                    )
                }
            />

            <div className="mb-5 grid grid-cols-2 gap-3 lg:grid-cols-4">
                {INDICATEURS.map(({ cle, label, tone }) => (
                    <StatCard
                        key={cle || 'toutes'}
                        label={label}
                        value={nombre(compteurs[cle] ?? 0)}
                        tone={tone}
                        // Clic sur un indicateur : le tableau n'affiche plus que ses demandes.
                        selected={filters.onglet === cle}
                        onClick={() => filtrer({ onglet: cle })}
                        highlight={cle === 'a_traiter' && compteurs.a_traiter > 0}
                        extra={cle === 'a_traiter' && compteurs.a_traiter > 0 ? 'Décision attendue' : undefined}
                    />
                ))}
            </div>

            <div
                aria-busy={chargement}
                className={cn('lignes-en-fondu rounded-brand border bg-white [&_table]:transition-opacity [&_table]:duration-200', chargement && '[&_table]:opacity-50')}
            >
                <DataTable
                    columns={colonnes}
                    data={reaffectations}
                    rowKey={(r) => r.id}
                    toolbar={
                        <>
                            <div className="flex w-full flex-wrap items-center gap-3 sm:w-auto">
                                <div className="w-full sm:w-64">
                                    <Input
                                        type="search"
                                        aria-label="Rechercher"
                                        placeholder="Nom, matricule ou n° de demande"
                                        icon={<Search />}
                                        value={recherche}
                                        onChange={(event) => setRecherche(event.target.value)}
                                        className="h-10"
                                    />
                                </div>
                                <Filtre libelle="Tous les types" aria="Filtrer par type" valeur={filters.type} options={TYPES} onChange={(type) => filtrer({ type })} className="w-full sm:w-44" />
                                <Filtre
                                    libelle="Tous les statuts"
                                    aria="Filtrer par statut"
                                    valeur={filters.statut}
                                    options={statuts}
                                    onChange={(statut) => filtrer({ statut })}
                                    className="w-full sm:w-64"
                                />
                            </div>
                            {filtreActif && (
                                <Button
                                    variant="ghost"
                                    size="sm"
                                    className="h-10"
                                    onClick={() => {
                                        setRecherche('');
                                        filtrer({ type: '', statut: '', q: '' });
                                    }}
                                >
                                    <X className="size-4" aria-hidden /> Réinitialiser
                                </Button>
                            )}
                            {urls.export && (
                                <DropdownMenu>
                                    <DropdownMenuTrigger asChild>
                                        <Button variant="secondary" size="sm" className="h-10 px-4 sm:ml-auto">
                                            <Download {...ICON} aria-hidden /> Exporter <ChevronDown {...ICON} aria-hidden />
                                        </Button>
                                    </DropdownMenuTrigger>
                                    <DropdownMenuContent align="end" className="w-52">
                                        <DropdownMenuItem asChild className="cursor-pointer">
                                            <a href={urls.export.csv} download>
                                                <FileSpreadsheet aria-hidden /> Exporter (CSV)
                                            </a>
                                        </DropdownMenuItem>
                                        <DropdownMenuItem asChild className="cursor-pointer">
                                            <LienPdf href={urls.export.pdf} titre="Historique des réaffectations">
                                                <Printer aria-hidden /> Imprimer / PDF
                                            </LienPdf>
                                        </DropdownMenuItem>
                                    </DropdownMenuContent>
                                </DropdownMenu>
                            )}
                        </>
                    }
                    emptyMessage={
                        <span className="flex flex-col items-center gap-2">
                            <ArrowLeftRight {...ICON} aria-hidden />
                            {filtreActif || filters.onglet ? 'Aucune demande ne correspond à ces critères.' : 'Aucune réaffectation ni permutation enregistrée.'}
                        </span>
                    }
                />
            </div>

            <TraiterDialog ligne={aTraiter} chambres={chambres} motifs={motifs} onClose={() => setATraiter(null)} />
            <DetailsDialog ligne={details} motifs={motifs} onClose={() => setDetails(null)} />
            {urls.store && <NouvelleDialog ouvert={nouvelle} url={urls.store} residents={residents} chambres={chambres} motifs={motifs} onClose={() => setNouvelle(false)} />}
        </AdminLayout>
    );
}

function Filtre({
    libelle,
    aria,
    valeur,
    options,
    onChange,
    className,
}: {
    libelle: string;
    aria: string;
    valeur: string;
    options: Record<string, string>;
    onChange: (valeur: string) => void;
    className?: string;
}) {
    return (
        <Select value={valeur || TOUS} onValueChange={(v) => onChange(v === TOUS ? '' : v)}>
            <SelectTrigger className={cn('h-10', className)} aria-label={aria}>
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
