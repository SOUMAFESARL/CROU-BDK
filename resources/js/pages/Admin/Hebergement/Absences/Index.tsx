import { router } from '@inertiajs/react';
import { CalendarOff, Download, Eye, FileSpreadsheet, FileText, PenLine, Printer, Search, Trash2, X } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { AbsenceDetailsSheet } from '@/components/absences/details-sheet';
import { TraiterAbsenceDialog, type AbsenceLigne } from '@/components/absences/traiter-dialog';
import { DataTable, type DataTableColumn } from '@/components/data-table/data-table';
import { RowAction, RowActions } from '@/components/data-table/row-action';
import { ConfirmDialog } from '@/components/feedback/confirm-dialog';
import { AdminLayout } from '@/components/layout/admin-layout';
import { ICON } from '@/components/layout/app-sidebar';
import { ApercuPdfDialog } from '@/components/pdf/apercu-pdf-dialog';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { Input } from '@/components/ui/input';
import { PageHeader } from '@/components/ui/page-header';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { StatCard } from '@/components/ui/stat-card';
import { envoyer } from '@/lib/inertia-form';
import { dateFr, nombre } from '@/lib/text';
import { cn } from '@/lib/utils';
import type { TypeAbsence } from '@/schemas/absence';
import type { Paginated } from '@/types/global';

type Filtres = { statut: string; type: string; cite: string; q: string };

type Props = {
    absences: Paginated<AbsenceLigne>;
    /** Nombre de demandes par statut (clé vide : toutes). */
    compteurs: Record<string, number>;
    filters: Filtres;
    types: Record<TypeAbsence, string>;
    decideurs: Record<TypeAbsence, string>;
    cites: Record<string, string>;
    urls: { index: string; export: { csv: string; pdf: string } | null };
};

const TOUS = 'tous';

/** Marges réduites : les sept colonnes, actions comprises, tiennent sur un écran de 1366 px. */
const SERRE = 'px-3';

/** Indicateurs du haut de page : chacun filtre le tableau sur ses demandes. */
const INDICATEURS = [
    { statut: '', label: 'Toutes les demandes', tone: 'blue' },
    { statut: 'en_attente', label: 'En attente', tone: 'amber' },
    { statut: 'accordee', label: 'Accordées', tone: 'green' },
    { statut: 'rejetee', label: 'Rejetées', tone: 'red' },
] as const;

/** Demandes d'autorisation d'absence des résidents : décision signée, fiche PDF, suppression et export. */
export default function AbsencesIndex({ absences, compteurs, filters, types, decideurs, cites, urls }: Props) {
    const [aTraiter, setATraiter] = useState<AbsenceLigne | null>(null);
    const [detail, setDetail] = useState<AbsenceLigne | null>(null);
    const [apercu, setApercu] = useState<AbsenceLigne | null>(null);
    const [aSupprimer, setASupprimer] = useState<AbsenceLigne | null>(null);
    const [suppression, setSuppression] = useState(false);
    const [recherche, setRecherche] = useState(filters.q);
    const premierRendu = useRef(true);
    const [chargement, setChargement] = useState(false);

    const filtrer = (valeurs: Partial<Filtres>) => {
        const suivants = { ...filters, q: recherche.trim(), ...valeurs };
        router.get(urls.index, Object.fromEntries(Object.entries(suivants).filter(([, valeur]) => valeur)), {
            preserveState: true,
            preserveScroll: true,
            replace: true,
            onStart: () => setChargement(true),
            onFinish: () => setChargement(false),
        });
    };
    const filtreActif = Boolean(filters.type || filters.cite || filters.q);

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

    const supprimer = async () => {
        if (!aSupprimer?.urls.supprimer) return;
        setSuppression(true);
        await envoyer(aSupprimer.urls.supprimer, {}, { method: 'delete' });
        setSuppression(false);
        setASupprimer(null);
    };

    const colonnes: DataTableColumn<AbsenceLigne>[] = [
        {
            key: 'demande',
            header: 'Demande',
            className: SERRE,
            headClassName: SERRE,
            cell: (a) => (
                <div className="whitespace-nowrap">
                    <p className="font-medium text-gray-900">{a.numero}</p>
                    <p className="text-xs text-muted">{dateFr(a.date)}</p>
                </div>
            ),
        },
        {
            key: 'etudiant',
            header: 'Étudiant',
            className: SERRE,
            headClassName: SERRE,
            cell: (a) => <p className="min-w-40 font-medium whitespace-normal text-gray-900">{a.etudiant ?? 'Étudiant supprimé'}</p>,
        },
        {
            key: 'depart',
            header: 'Départ',
            className: SERRE,
            headClassName: SERRE,
            cell: (a) => <span className="text-sm whitespace-nowrap text-gray-900 tabular-nums">{a.depart}</span>,
        },
        {
            key: 'retour',
            header: 'Retour',
            className: SERRE,
            headClassName: SERRE,
            cell: (a) => <span className="text-sm whitespace-nowrap text-gray-900 tabular-nums">{a.retour}</span>,
        },
        {
            key: 'type',
            header: 'Durée',
            className: SERRE,
            headClassName: SERRE,
            cell: (a) => (
                <div className="whitespace-nowrap">
                    <p className="text-gray-900">{a.duree}</p>
                    <p className={cn('text-xs', a.type === 'longue' ? 'text-primary' : 'text-muted')}>{types[a.type]}</p>
                </div>
            ),
        },
        {
            key: 'statut',
            header: 'Statut',
            className: SERRE,
            headClassName: SERRE,
            cell: (a) => <Badge variant={a.statut.ton}>{a.statut.libelle}</Badge>,
        },
        {
            key: 'actions',
            header: <span className="sr-only">Actions</span>,
            className: 'px-2 text-right',
            cell: (a) => (
                <RowActions>
                    <RowAction label="Voir les détails" icon={Eye} tone="view" onClick={() => setDetail(a)} />
                    <RowAction label="Voir la fiche PDF" icon={FileText} onClick={() => setApercu(a)} />
                    {a.urls.traiter && <RowAction label="Accorder ou rejeter" icon={PenLine} tone="edit" onClick={() => setATraiter(a)} />}
                    {a.urls.supprimer && <RowAction label="Supprimer la demande" icon={Trash2} tone="danger" onClick={() => setASupprimer(a)} />}
                </RowActions>
            ),
        },
    ];

    return (
        <AdminLayout title="Autorisations d’absence">
            <PageHeader title="Autorisations d’absence" separator />

            <div className="mb-5 grid grid-cols-2 gap-3 lg:grid-cols-4">
                {INDICATEURS.map(({ statut, label, tone }) => (
                    <StatCard
                        key={statut || 'toutes'}
                        label={label}
                        value={nombre(compteurs[statut] ?? 0)}
                        tone={tone}
                        selected={filters.statut === statut}
                        onClick={() => filtrer({ statut })}
                        highlight={statut === 'en_attente' && compteurs.en_attente > 0}
                        extra={statut === 'en_attente' && compteurs.en_attente > 0 ? 'Décision attendue' : undefined}
                    />
                ))}
            </div>

            <div
                aria-busy={chargement}
                className={cn('lignes-en-fondu rounded-brand border bg-white [&_table]:transition-opacity [&_table]:duration-200', chargement && '[&_table]:opacity-50')}
            >
                <DataTable
                    columns={colonnes}
                    data={absences}
                    rowKey={(a) => a.id}
                    toolbar={
                        <>
                            <div className="flex w-full flex-wrap items-center gap-3 sm:w-auto">
                                <div className="w-full sm:w-80">
                                    <Input
                                        type="search"
                                        aria-label="Rechercher"
                                        placeholder="Nom, matricule, n° de table ou de demande"
                                        icon={<Search />}
                                        value={recherche}
                                        onChange={(event) => setRecherche(event.target.value)}
                                        className="h-10"
                                    />
                                </div>
                                <Filtre libelle="Toutes les durées" aria="Filtrer par durée" valeur={filters.type} options={types} onChange={(type) => filtrer({ type })} />
                                {Object.keys(cites).length > 1 && (
                                    <Filtre libelle="Toutes les cités" aria="Filtrer par cité" valeur={filters.cite} options={cites} onChange={(cite) => filtrer({ cite })} />
                                )}
                            </div>
                            {filtreActif && (
                                <Button
                                    variant="ghost"
                                    size="sm"
                                    className="h-10"
                                    onClick={() => {
                                        setRecherche('');
                                        filtrer({ type: '', cite: '', q: '' });
                                    }}
                                >
                                    <X className="size-4" aria-hidden /> Réinitialiser
                                </Button>
                            )}
                            {urls.export && (
                                <DropdownMenu>
                                    <DropdownMenuTrigger asChild>
                                        <Button variant="outline" size="sm" className="h-10 px-4 sm:ml-auto">
                                            <Download {...ICON} aria-hidden /> Exporter
                                        </Button>
                                    </DropdownMenuTrigger>
                                    <DropdownMenuContent align="end" className="w-52">
                                        <DropdownMenuItem asChild className="cursor-pointer">
                                            <a href={urls.export.csv} download>
                                                <FileSpreadsheet aria-hidden /> Exporter (CSV)
                                            </a>
                                        </DropdownMenuItem>
                                        <DropdownMenuItem asChild className="cursor-pointer">
                                            <a href={urls.export.pdf} target="_blank" rel="noopener">
                                                <Printer aria-hidden /> Imprimer / PDF
                                            </a>
                                        </DropdownMenuItem>
                                    </DropdownMenuContent>
                                </DropdownMenu>
                            )}
                        </>
                    }
                    emptyMessage={
                        <span className="flex flex-col items-center gap-2">
                            <CalendarOff {...ICON} aria-hidden />
                            {filtreActif || filters.statut ? 'Aucune demande ne correspond à ces critères.' : 'Aucune demande d’absence enregistrée.'}
                        </span>
                    }
                />
            </div>

            <TraiterAbsenceDialog ligne={aTraiter} decideurs={decideurs} onClose={() => setATraiter(null)} />
            <AbsenceDetailsSheet ligne={detail} types={types} onClose={() => setDetail(null)} />
            <ApercuPdfDialog
                url={apercu?.urls.fiche ?? null}
                titre={`Demande d’absence ${apercu?.numero ?? ''}`}
                description={apercu?.etudiant ?? undefined}
                chargement="Préparation de la fiche…"
                onClose={() => setApercu(null)}
            />
            <ConfirmDialog
                open={!!aSupprimer}
                onOpenChange={(ouvert) => !ouvert && setASupprimer(null)}
                title="Supprimer cette demande d’absence ?"
                description={`La demande ${aSupprimer?.numero ?? ''} de ${aSupprimer?.etudiant ?? 'l’étudiant'} ne sera plus visible, ni ici ni dans l’espace de l’étudiant.`}
                confirmLabel="Supprimer"
                confirmIcon={<Trash2 className="size-4" aria-hidden />}
                onConfirm={supprimer}
                processing={suppression}
                danger
            />
        </AdminLayout>
    );
}

function Filtre({ libelle, aria, valeur, options, onChange }: { libelle: string; aria: string; valeur: string; options: Record<string, string>; onChange: (valeur: string) => void }) {
    return (
        <Select value={valeur || TOUS} onValueChange={(v) => onChange(v === TOUS ? '' : v)}>
            <SelectTrigger className="h-10 w-full sm:w-48" aria-label={aria}>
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
