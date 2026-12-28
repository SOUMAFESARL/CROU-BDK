import { router } from '@inertiajs/react';
import { Building2, ChevronDown, CircleCheck, ClipboardList, Eye, Flag, Pencil, Plus, Search, Tag, UserPlus, Wrench, X } from 'lucide-react';
import { useEffect, useState } from 'react';
import { DataTable, type DataTableColumn } from '@/components/data-table/data-table';
import { MenuExport, type ExportsListe } from '@/components/data-table/menu-export';
import { RowAction, RowActions } from '@/components/data-table/row-action';
import { ChoixFiltre, FiltresListe, type OptionFiltre } from '@/components/data-table/tiroir-filtres';
import { AdminLayout } from '@/components/layout/admin-layout';
import { ICON } from '@/components/layout/app-sidebar';
import { MaintenancierDialog } from '@/components/maintenance/maintenancier-dialog';
import { OrdreDialog } from '@/components/maintenance/ordre-dialog';
import { fcfa, PRIORITES, PrioriteBadge, StatutOtBadge, type Maintenancier } from '@/components/maintenance/shared';
import { Button } from '@/components/ui/button';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { Input } from '@/components/ui/input';
import { PageHeader } from '@/components/ui/page-header';
import { StatCard } from '@/components/ui/stat-card';
import { dateHeure, type Structure } from '@/components/vie-residentielle/shared';
import { colonnesNomPrenoms } from '@/components/etudiant/colonnes-nom';
import { nombre } from '@/lib/text';
import type { Paginated } from '@/types/global';

type Ordre = {
    id: string;
    numero: string;
    titre: string | null;
    residence: string | null;
    batiment: string | null;
    chambre: string | null;
    demandeur: string | null;
    nom: string | null;
    prenoms: string | null;
    telephone: string | null;
    categorie: string;
    categorie_label: string;
    description: string | null;
    priorite: string;
    priorite_label: string;
    statut: string;
    statut_label: string;
    technicien: string | null;
    date_creation: string | null;
    date_resolution: string | null;
    urls: { show: string | null; edit: string | null };
};

type Filtres = { search: string; cite_id: string; priorite: string; categorie: string; etat: string };

type Props = {
    ordres: Paginated<Ordre>;
    stats: {
        total: number;
        en_attente: number;
        en_cours: number;
        en_attente_pieces: number;
        termine: number;
        urgent: number;
        cout_total: number;
        temps_moyen: number;
    };
    filters: Filtres;
    /** Liens Excel et PDF, filtres en cours appliqués ; null sans le droit d'exporter. */
    exports: ExportsListe | null;
    categories: { value: string; label: string }[];
    specialites: string[];
    maintenanciers: Maintenancier[];
    structure: Structure;
    urls: { index: string; store: string | null; storeMaintenancier: string | null };
};

const SANS_FILTRE = { cite_id: '', etat: '', priorite: '', categorie: '' };

const ETATS: OptionFiltre[] = [
    { id: 'ouverts', name: 'Non terminés' },
    { id: 'termines', name: 'Terminés' },
];

const enOptions = (choix: readonly { value: string; label: string }[]): OptionFiltre[] => choix.map((c) => ({ id: c.value, name: c.label }));

/** Maintenance et suivi des ordres de travail (remplace `vie_residentielle/maintenance/index.blade.php`). */
export default function MaintenanceIndex({ ordres, stats, filters, exports, categories, specialites, maintenanciers, structure, urls }: Props) {
    const [nouvelOrdre, setNouvelOrdre] = useState(false);
    const [nouveauMaintenancier, setNouveauMaintenancier] = useState(false);
    const [recherche, setRecherche] = useState(filters.search);
    const ouverts = stats.en_attente + stats.en_cours + stats.en_attente_pieces;
    const tauxResolution = stats.total > 0 ? Math.round((stats.termine / stats.total) * 100) : 0;
    const termines = filters.etat === 'termines';

    const filtrer = (suivants: Partial<Filtres>) => {
        const valeurs = { ...filters, ...suivants };
        router.get(urls.index, Object.fromEntries(Object.entries(valeurs).filter(([, v]) => v)), { preserveState: true, preserveScroll: true, replace: true });
    };

    // Recherche appliquée après une courte pause de frappe.
    useEffect(() => {
        if (recherche === filters.search) return;
        const minuterie = window.setTimeout(() => filtrer({ search: recherche.trim() }), 400);
        return () => window.clearTimeout(minuterie);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [recherche]);

    // Filtres du tiroir (hors recherche).
    const nombreFiltres = [filters.cite_id, filters.etat, filters.priorite, filters.categorie].filter(Boolean).length;
    const filtreActif = Boolean(filters.search) || nombreFiltres > 0;

    const colonnes: DataTableColumn<Ordre>[] = [
        {
            key: 'numero',
            header: 'Ordre',
            cell: (o) => (
                <div className="min-w-36">
                    <p className="font-medium whitespace-nowrap text-gray-900">{o.numero}</p>
                    {o.titre && <p className="line-clamp-1 text-xs text-muted">{o.titre}</p>}
                </div>
            ),
        },
        {
            key: 'lieu',
            header: 'Emplacement',
            cell: (o) => (
                <div className="min-w-32">
                    <p>{o.residence ?? 'Toute la cité'}</p>
                    <p className="text-xs text-muted">{[o.batiment, o.chambre ? `Ch. ${o.chambre}` : null].filter(Boolean).join(' · ') || 'Parties communes'}</p>
                </div>
            ),
        },
        // Demandeur : l'étudiant (nom et prénoms), sinon l'administration.
        ...colonnesNomPrenoms<Ordre>((o) => (o.demandeur ? o : null), { sous: (o) => o.telephone, absent: 'Administration' }),
        {
            key: 'categorie',
            header: 'Type',
            cell: (o) => (
                <div className="max-w-56">
                    <p>{o.categorie_label}</p>
                    {o.description && <p className="line-clamp-1 text-xs text-muted">{o.description}</p>}
                </div>
            ),
        },
        { key: 'priorite', header: 'Priorité', cell: (o) => <PrioriteBadge priorite={o.priorite} label={o.priorite_label} /> },
        { key: 'statut', header: 'Statut', cell: (o) => <StatutOtBadge statut={o.statut} label={o.statut_label} /> },
        {
            key: 'date',
            header: termines ? 'Terminé le' : 'Créé le',
            className: 'whitespace-nowrap',
            cell: (o) => dateHeure(termines ? o.date_resolution : o.date_creation),
        },
        {
            key: 'actions',
            header: <span className="sr-only">Actions</span>,
            className: 'text-right',
            cell: (o) => (
                <RowActions>
                    {o.urls.show && <RowAction label="Voir la fiche" icon={Eye} href={o.urls.show} tone="view" />}
                    {o.urls.edit && <RowAction label="Modifier" icon={Pencil} href={o.urls.edit} tone="edit" />}
                </RowActions>
            ),
        },
    ];

    const barreFiltres = (
        <>
            <div className="w-full sm:max-w-72">
                <Input
                    value={recherche}
                    onChange={(event) => setRecherche(event.target.value)}
                    placeholder="N° d’OT, titre, description…"
                    aria-label="Rechercher un ordre de travail"
                    icon={<Search />}
                    className="h-10"
                />
            </div>
            <FiltresListe
                sujet="Ordres de travail"
                actifs={nombreFiltres}
                onEffacer={() => filtrer(SANS_FILTRE)}
                voir={`Voir ${nombre(ordres.total)} ordre${ordres.total > 1 ? 's' : ''}`}
            >
                <ChoixFiltre id="filtre-etat" valeur={filters.etat} onChange={(etat) => filtrer({ etat })} label="État" tous="Tous les états" options={ETATS} icone={CircleCheck} />
                <ChoixFiltre id="filtre-cite" valeur={filters.cite_id} onChange={(cite_id) => filtrer({ cite_id })} label="Cité" tous="Toutes les cités" options={structure.cites} icone={Building2} />
                <ChoixFiltre id="filtre-priorite" valeur={filters.priorite} onChange={(priorite) => filtrer({ priorite })} label="Priorité" tous="Toutes les priorités" options={enOptions(PRIORITES)} icone={Flag} />
                <ChoixFiltre id="filtre-type" valeur={filters.categorie} onChange={(categorie) => filtrer({ categorie })} label="Type d’intervention" tous="Tous les types" options={enOptions(categories)} icone={Tag} />
            </FiltresListe>
            {filtreActif && (
                <Button
                    variant="ghost"
                    size="sm"
                    className="h-10"
                    onClick={() => {
                        setRecherche('');
                        router.get(urls.index, {}, { preserveScroll: true });
                    }}
                >
                    <X className="size-4" aria-hidden /> Réinitialiser
                </Button>
            )}
            {exports && (
                <div className="sm:ml-auto">
                    <MenuExport exports={exports} vide={ordres.total === 0} />
                </div>
            )}
        </>
    );

    return (
        <AdminLayout title="Maintenance">
            <PageHeader
                title="Maintenance et suivi"
                aside={
                    (urls.storeMaintenancier || urls.store) && (
                        // Non modal : la fenêtre de création s'ouvre dès la fermeture du menu.
                        <DropdownMenu modal={false}>
                            <DropdownMenuTrigger asChild>
                                <Button size="sm" className="h-10 px-4">
                                    <Plus {...ICON} aria-hidden /> Ajouter <ChevronDown {...ICON} aria-hidden />
                                </Button>
                            </DropdownMenuTrigger>
                            <DropdownMenuContent align="end" className="w-60">
                                {urls.store && (
                                    <DropdownMenuItem className="cursor-pointer" onSelect={() => setNouvelOrdre(true)}>
                                        <ClipboardList {...ICON} aria-hidden className="text-primary" /> Nouvel ordre de travail
                                    </DropdownMenuItem>
                                )}
                                {urls.storeMaintenancier && (
                                    <DropdownMenuItem className="cursor-pointer" onSelect={() => setNouveauMaintenancier(true)}>
                                        <UserPlus {...ICON} aria-hidden className="text-primary" /> Nouveau maintenancier
                                    </DropdownMenuItem>
                                )}
                            </DropdownMenuContent>
                        </DropdownMenu>
                    )
                }
            />

            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-5">
                <StatCard tone="blue" label="OT ouverts" value={nombre(ouverts)} extra={`${nombre(stats.en_cours)} en cours`} />
                <StatCard tone="green" label="OT résolus" value={nombre(stats.termine)} extra={`${tauxResolution} % résolus`} />
                <StatCard tone="amber" label="Temps moyen de résolution" value={`${nombre(stats.temps_moyen, 1)} j`} extra="Objectif < 3 j" highlight={stats.temps_moyen > 3} />
                <StatCard tone="plum" label="OT critiques" value={nombre(stats.urgent)} extra={stats.urgent > 0 ? 'À traiter' : 'Aucun'} highlight={stats.urgent > 0} />
                <StatCard tone="blue" label="Coût de maintenance" value={fcfa(stats.cout_total)} extra="Coût réel cumulé" />
            </div>

            <section className="mt-6">
                <DataTable
                    columns={colonnes}
                    data={ordres}
                    rowKey={(o) => o.id}
                    toolbar={barreFiltres}
                    emptyMessage={
                        <span className="flex flex-col items-center gap-2">
                            <Wrench {...ICON} aria-hidden />
                            {filtreActif ? 'Aucun ordre de travail ne correspond à ces filtres.' : 'Aucun ordre de travail.'}
                        </span>
                    }
                />
            </section>

            {urls.store && (
                <OrdreDialog open={nouvelOrdre} onClose={() => setNouvelOrdre(false)} url={urls.store} structure={structure} categories={categories} maintenanciers={maintenanciers} />
            )}
            {urls.storeMaintenancier && (
                <MaintenancierDialog open={nouveauMaintenancier} onClose={() => setNouveauMaintenancier(false)} url={urls.storeMaintenancier} specialites={specialites} cites={structure.cites} />
            )}
        </AdminLayout>
    );
}
