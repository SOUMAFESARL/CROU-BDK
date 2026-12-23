import { Link, router, usePage } from '@inertiajs/react';
import {
    AlertTriangle,
    ArrowRight,
    BarChart3,
    BedDouble,
    Building2,
    ClipboardList,
    KeyRound,
    LayoutGrid,
    Package,
    Search,
    Settings2,
    Users,
    Wallet,
    ShieldCheck,
    X,
    type LucideIcon,
} from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { AdminLayout } from '@/components/layout/admin-layout';
import { ICON } from '@/components/layout/app-sidebar';
import { DISPOSITIONS, DISPOSITIONS_VIE_CITE, KpiGroupes, type Disposition } from '@/components/reporting/kpi-groupes';
import { ListeChambres, type ChambresProps } from '@/components/reporting/liste-chambres';
import { ListeDemandes, type DemandesProps } from '@/components/reporting/liste-demandes';
import { ListeAffectations, ListeInventaire } from '@/components/reporting/liste-equipements';
import { ListePaiements, type PaiementsProps } from '@/components/reporting/liste-paiements';
import { ListeRemboursements, type RemboursementsProps } from '@/components/reporting/liste-remboursements';
import { ListeResidents, type ResidentsProps } from '@/components/reporting/liste-residents';
import { ListeVieCite, type ListeVieCiteProps } from '@/components/reporting/liste-vie-cite';
import { ChoixCampagne, type CampagneOption } from '@/components/paiements/shared';
import { AireInteractive, type LigneJour } from '@/components/reporting/aire-interactive';
import { nombre, ReportChartCard, SERIES, type ReportTable } from '@/components/reporting/report-charts';
import type { LigneEncaissement } from '@/components/reporting/encaissements-chart';
import { VueFinances, type EtudiantsImpayes } from '@/components/reporting/vue-finances';
import type { ExportsListe } from '@/components/data-table/menu-export';
import { Accordion, AccordionContent, AccordionItem, AccordionTrigger } from '@/components/ui/accordion';
import { PageHeader } from '@/components/ui/page-header';
import { StatCard, type KpiTone } from '@/components/ui/stat-card';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { sansAccents } from '@/lib/text';
import { cn } from '@/lib/utils';
import type { SharedProps } from '@/types/global';

type Periode = 'week' | 'month' | 'quarter' | 'year' | 'custom';

type Section = {
    tab?: string;
    title: string;
    note: string;
    unavailable: boolean;
    metrics: Record<string, number>;
    tables: ReportTable[];
};

type ReportingProps = {
    module: string;
    modules: { key: string; label: string; href: string }[];
    reports: { title: string; sections: Section[] }[];
    /** `campagne` : campagne affichée (campagnes, résidents, finances) — identifiant ou `toutes` ; null pour les autres modules. */
    filters: { periode: Periode; debut: string; fin: string; cite: string | null; campagne: string | null };
    /** Choix « Campagne affichée » des modules campagnes, résidents et finances (vide pour les autres). */
    campagnes: CampagneOption[];
    cites: { id: string; name: string }[];
    synthese: string;
    /** Onglet « Chambres » du parc immobilier (null pour les autres modules). */
    chambres: ChambresProps | null;
    /** Onglet « Détail des demandes » des campagnes et admissions (null pour les autres modules). */
    demandes: DemandesProps | null;
    /** Onglet « Détail des résidents » des résidents et contrats (null pour les autres modules). */
    residents: ResidentsProps | null;
    /** Onglet « Détail des paiements » des loyers et paiements (null pour les autres modules). */
    paiements: PaiementsProps | null;
    /** Étudiants ayant des impayés, dans la vue générale des loyers et paiements (null pour les autres modules). */
    etudiantsImpayes: EtudiantsImpayes | null;
    /** Encaissements validés par jour de la même vue (null pour les autres modules). */
    encaissements: LigneEncaissement[] | null;
    /** Onglet « Détail des remboursements » des loyers et paiements (null sans droit sur les remboursements de caution). */
    remboursements: RemboursementsProps | null;
    /** Listes détaillées des onglets de « Vie résidentielle », par onglet (null pour les autres modules). */
    listesVieCite: Record<string, ListeVieCiteProps> | null;
    canExport: boolean;
    exportsEquipements: ExportsListe | null;
    generatedAt: string;
};

/** « 2026-12-01 » → « 01/12/2026 ». */
function dateFr(iso: string) {
    const [annee, mois, jour] = iso.split('-');
    return `${jour}/${mois}/${annee}`;
}

/** Icône et description de chaque module (clés de HousingReportingService::MODULES). */
const MODULES: Record<string, { icon: LucideIcon; description: string }> = {
    'parc-immobilier': { icon: Building2, description: 'Capacité, occupation, places libres et comparatif des cités.' },
    equipements: { icon: Package, description: 'Stock central, seuils d’alerte, entrées et sorties, matériel par cité.' },
    campagnes: { icon: ClipboardList, description: 'Dossiers déposés, parcours, niveaux et taux de satisfaction.' },
    residents: { icon: Users, description: 'Résidents logés, hommes et femmes, logements et contrats approuvés.' },
    'entree-logement': { icon: KeyRound, description: 'Notifications envoyées et rendez-vous d’entrée.' },
    'vie-cite': { icon: BedDouble, description: 'Maintenance et ordres de travail, départs et états des lieux, discipline et annonces.' },
    finances: { icon: Wallet, description: 'Recouvrement des loyers, impayés, encaissements, détail des paiements et des remboursements.' },
    'parametrage-herb': { icon: Settings2, description: 'Types de chambres, de cités et d’équipements.' },
    audit: { icon: ShieldCheck, description: 'Connexions et opérations enregistrées dans le journal d’activité.' },
};

/** Modules dotés du choix « Campagne affichée » (même choix que les pages de paiements). */
const PAR_CAMPAGNE = ['campagnes', 'residents', 'finances'];

/** Modules dont les graphiques de la vue générale sont rangés dans un accordéon « Graphiques », sous les indicateurs (demande du CROU). */
const GRAPHIQUES_EN_ACCORDEON = ['residents'];

/** Teintes des KPI dans un ordre fixe (voir components/ui/stat-card.tsx). */
const TONES: KpiTone[] = ['green', 'blue', 'amber', 'plum', 'neutral', 'red'];

/** Le libellé porte l’unité (« … (F CFA) », « … (%) ») : elle passe dans la valeur. */
function metrique(label: string, value: number) {
    if (label.endsWith('(F CFA)')) return { label: label.replace(/\s*\(F CFA\)$/, ''), value: `${nombre.format(value)} F CFA`, percent: null };
    if (label.endsWith('(%)')) return { label: label.replace(/\s*\(%\)$/, ''), value: `${nombre.format(value)} %`, percent: value };
    return { label, value: nombre.format(value), percent: null };
}

/** Onglet ouvert au chargement : `?onglet=` (liens de pagination et filtres de la liste des chambres), sinon la vue générale. */
function ongletInitial(onglets: string[]) {
    const demande = typeof window === 'undefined' ? null : new URLSearchParams(window.location.search).get('onglet');
    return demande && onglets.includes(demande) ? demande : 'overview';
}

export default function ReportingIndex({ module, modules, reports, filters, campagnes, chambres, demandes, residents, paiements, etudiantsImpayes, encaissements, remboursements, listesVieCite, exportsEquipements, generatedAt }: ReportingProps) {
    const { errors } = usePage<SharedProps>().props;
    const courant = modules.find((item) => item.key === module);
    const titre = courant?.label ?? 'Statistiques par module';
    const sections = reports.flatMap((report) => report.sections);
    const overview = sections.find((section) => section.tab === 'overview');
    const details = overview ? sections.filter((section) => section !== overview) : sections;
    // Onglet ouvert : conservé quand on change de campagne (`?onglet=`).
    const [onglet, setOnglet] = useState(() => ongletInitial(details.map((section) => section.tab ?? section.title)));

    return (
        <AdminLayout title={`Statistiques — ${courant?.label ?? 'Hébergement'}`}>
            <div className="max-w-[1600px]">
                <PageHeader
                    title={titre}
                    aside={
                        // Campagnes et admissions, résidents et contrats, loyers et paiements : campagne affichée, à l’opposé du titre.
                        PAR_CAMPAGNE.includes(module) && campagnes.length > 0 && filters.campagne ? (
                            <ChoixCampagne
                                campagnes={campagnes}
                                valeur={filters.campagne}
                                onChange={(campagne) =>
                                    router.get(window.location.pathname, { campagne, ...(onglet !== 'overview' ? { onglet } : {}) }, { preserveScroll: true })
                                }
                            />
                        ) : undefined
                    }
                />

                <div className="flex flex-col gap-5">
                    {Object.keys(errors).length > 0 && (
                        <div role="alert" className="flex gap-2 rounded-brand border border-[#F9D98A] bg-[#FEEBC0] p-3 text-sm text-[#6B3F00]">
                            <AlertTriangle {...ICON} className="shrink-0" />
                            <div>{Object.values(errors).map((error) => <p key={error}>{error}</p>)}</div>
                        </div>
                    )}

                    {module === 'synthese' ? (
                        <Annuaire modules={modules} />
                    ) : (
                        <>
                            {/* Une vue générale seule (campagnes et admissions) s’affiche sans onglets. */}
                            {details.length > 0 && (overview || details.length > 1) ? (
                                <Tabs key={module} value={onglet} onValueChange={setOnglet}>
                                    <TabsList aria-label="Statistiques du module" className="print:hidden">
                                        <TabsTrigger value="overview">Vue générale</TabsTrigger>
                                        {details.map((section) => (
                                            <TabsTrigger key={section.title} value={section.tab ?? section.title}>{section.title}</TabsTrigger>
                                        ))}
                                    </TabsList>
                                    <TabsContent value="overview" className="flex flex-col gap-5">
                                        {module === 'finances' && overview && !overview.unavailable ? (
                                                <VueFinances
                                                    metrics={overview.metrics}
                                                    tables={overview.tables}
                                                    impayes={etudiantsImpayes}
                                                    encaissements={encaissements ?? []}
                                                    remboursements={remboursements !== null}
                                                    onOnglet={setOnglet}
                                                />
                                        ) : (overview ? [overview] : sections).map((section) => (
                                            <SectionRapport
                                                key={section.title}
                                                section={section}
                                                disposition={section.tab === 'overview' ? DISPOSITIONS[module] : undefined}
                                                periode={`du ${dateFr(filters.debut)} au ${dateFr(filters.fin)}`}
                                                accordeon={section.tab === 'overview' && GRAPHIQUES_EN_ACCORDEON.includes(module)}
                                                sansVide={module === 'vie-cite'}
                                            />
                                        ))}
                                    </TabsContent>
                                    {details.map((section) => (
                                        <TabsContent key={section.title} value={section.tab ?? section.title}>
                                            {module === 'vie-cite' && section.tab ? (
                                                <div className="flex flex-col gap-5">
                                                    <SectionRapport section={section} disposition={DISPOSITIONS_VIE_CITE[section.tab]} sansVide />
                                                    {section.tab === 'departs' && listesVieCite?.['etats-lieux'] && (
                                                        <ListeVieCite onglet="etats-lieux" donnees={listesVieCite['etats-lieux']} />
                                                    )}
                                                    {listesVieCite?.[section.tab] && <ListeVieCite onglet={section.tab} donnees={listesVieCite[section.tab]} />}
                                                </div>
                                            ) : section.tab === 'equipements' && !section.unavailable && section.tables[0] ? (
                                                <ListeInventaire exports={exportsEquipements} table={section.tables[0]} />
                                            ) : section.tab === 'affectations' && section.tables[0] ? (
                                                <ListeAffectations exports={exportsEquipements} table={section.tables[0]} />
                                            ) : section.tab === 'chambres' && chambres ? (
                                                <ListeChambres chambres={chambres} />
                                            ) : section.tab === 'demandes' && demandes && filters.campagne ? (
                                                <ListeDemandes demandes={demandes} campagne={filters.campagne} />
                                            ) : section.tab === 'residents' && residents && filters.campagne ? (
                                                <ListeResidents residents={residents} campagne={filters.campagne} />
                                            ) : section.tab === 'paiements' && paiements && filters.campagne ? (
                                                <ListePaiements paiements={paiements} campagne={filters.campagne} />
                                            ) : section.tab === 'remboursements' && remboursements && filters.campagne ? (
                                                <ListeRemboursements remboursements={remboursements} campagne={filters.campagne} />
                                            ) : (
                                                <SectionRapport section={section} detail />
                                            )}
                                        </TabsContent>
                                    ))}
                                </Tabs>
                            ) : (
                                sections.map((section) => (
                                    <SectionRapport key={section.title} section={section} disposition={section.tab === 'overview' ? DISPOSITIONS[module] : undefined} />
                                ))
                            )}

                            <p className="text-xs text-muted">
                                Rapport généré le {generatedAt}.{' '}
                                {module === 'residents'
                                    ? 'Étudiants résidents de la campagne affichée ; logement et contrat de l’affectation en cours, à la date du jour.'
                                    : module === 'finances'
                                    ? 'Loyers et paiements de la campagne affichée, calculés comme sur la page Paiements ; soldes et statuts à la date du jour.'
                                    : module === 'vie-cite'
                                    ? `Activité du ${dateFr(filters.debut)} au ${dateFr(filters.fin)} ; sorties à réaliser et états à la date du jour.`
                                    : filters.campagne
                                    ? 'Dossiers de la campagne affichée (hors brouillons) ; états à la date du jour.'
                                    : `Mouvements du ${dateFr(filters.debut)} au ${dateFr(filters.fin)} ; états et soldes à la date du jour.`}
                            </p>
                        </>
                    )}
                </div>
            </div>
        </AdminLayout>
    );
}

/** Page d’entrée : choix d’un module (aucun rapport n’est calculé tant qu’il n’est pas choisi). */
function Annuaire({ modules }: Pick<ReportingProps, 'modules'>) {
    const [recherche, setRecherche] = useState('');
    const terme = sansAccents(recherche.trim());
    // Recherche locale sur le libellé et la description, sans tenir compte des accents ni de la casse.
    const visibles = terme
        ? modules.filter((item) => sansAccents(`${item.label} ${MODULES[item.key]?.description ?? ''}`).includes(terme))
        : modules;

    if (modules.length === 0) {
        return (
            <div className="rounded-md border bg-white p-8 text-center text-sm text-muted">
                Aucun module de statistiques n’est accessible avec votre rôle.
            </div>
        );
    }

    return (
        <section aria-label="Modules de statistiques" className="flex flex-col gap-3">
            <RechercheModules value={recherche} onChange={setRecherche} premier={visibles[0]?.href} />
            {terme && (
                <p role="status" className="text-center text-sm text-muted">
                    {visibles.length} module{visibles.length > 1 ? 's' : ''} trouvé{visibles.length > 1 ? 's' : ''}
                </p>
            )}
            {visibles.length === 0 && (
                <div className="rounded-md border bg-white p-8 text-center text-sm text-muted">
                    Aucun module ne correspond à « {recherche.trim()} ».
                </div>
            )}
            <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
                {visibles.map((item) => {
                    const meta = MODULES[item.key];
                    const Icon = meta?.icon ?? LayoutGrid;

                    return (
                        <Link
                            key={item.key}
                            href={item.href}
                            className="group flex items-start gap-4 rounded-md border bg-white p-5 transition-colors hover:border-primary hover:bg-[#F8FCF3] focus-visible:ring-2 focus-visible:ring-secondary focus-visible:outline-none"
                        >
                            <span className="grid size-10 shrink-0 place-items-center rounded-brand bg-soft text-primary">
                                <Icon {...ICON} />
                            </span>
                            <span className="flex min-w-0 flex-1 flex-col gap-1">
                                <strong className="text-sm font-semibold text-gray-900">{item.label}</strong>
                                <small className="text-xs leading-relaxed text-muted">{meta?.description}</small>
                                <span className="mt-1.5 flex items-center gap-1 text-xs font-medium text-primary">
                                    Consulter les statistiques
                                    <ArrowRight {...ICON} className="size-3.5 transition-transform group-hover:translate-x-0.5" />
                                </span>
                            </span>
                        </Link>
                    );
                })}
            </div>
        </section>
    );
}

/**
 * Barre de recherche rapide des modules : filtre à la saisie, « / » place le curseur dans la barre,
 * Entrée ouvre le premier module trouvé, Échap vide la recherche.
 */
function RechercheModules({ value, onChange, premier }: { value: string; onChange: (value: string) => void; premier?: string }) {
    const champ = useRef<HTMLInputElement>(null);

    useEffect(() => {
        const raccourci = (event: KeyboardEvent) => {
            const cible = event.target as HTMLElement | null;
            const saisie = cible?.closest('input, textarea, select, [contenteditable="true"]');
            if (event.key === '/' && !saisie && !event.ctrlKey && !event.metaKey && !event.altKey) {
                event.preventDefault();
                champ.current?.focus();
            }
        };
        window.addEventListener('keydown', raccourci);
        return () => window.removeEventListener('keydown', raccourci);
    }, []);

    return (
        <div role="search" className="relative mx-auto w-full max-w-2xl print:hidden">
            <label htmlFor="module-search" className="sr-only">
                Rechercher un module de statistiques
            </label>
            <Search {...ICON} className="pointer-events-none absolute top-1/2 left-5 -translate-y-1/2 text-[#54595F]" />
            <input
                ref={champ}
                id="module-search"
                type="search"
                autoComplete="off"
                value={value}
                onChange={(event) => onChange(event.target.value)}
                onKeyDown={(event) => {
                    if (event.key === 'Enter' && value.trim() && premier) {
                        event.preventDefault();
                        router.visit(premier);
                    }
                    if (event.key === 'Escape' && value) {
                        event.preventDefault();
                        onChange('');
                    }
                }}
                placeholder="Rechercher un module (parc immobilier, finances, départs…)"
                className="h-14 w-full rounded-brand border border-gray-200 bg-white pr-24 pl-14 text-base text-gray-900 shadow-sm transition-colors outline-none placeholder:text-sm placeholder:text-gray-400 hover:border-gray-300 focus:border-primary focus:ring-2 focus:ring-secondary/40 [&::-webkit-search-cancel-button]:hidden"
            />
            <div className="absolute top-1/2 right-4 flex -translate-y-1/2 items-center gap-2">
                {value ? (
                    <button
                        type="button"
                        onClick={() => {
                            onChange('');
                            champ.current?.focus();
                        }}
                        className="grid size-8 place-items-center rounded-brand text-[#54595F] hover:bg-[#F8F8F8] focus-visible:ring-2 focus-visible:ring-secondary focus-visible:outline-none"
                        aria-label="Effacer la recherche"
                    >
                        <X {...ICON} />
                    </button>
                ) : (
                    <kbd className="hidden rounded-sm border border-gray-200 bg-[#F8F8F8] px-2 py-0.5 text-xs text-[#54595F] sm:inline">/</kbd>
                )}
            </div>
        </div>
    );
}

/** Entrées et sorties dans le temps (`aire`), avec choix de la période. */
function GraphiqueAire({ table, compact = false }: { table: ReportTable; compact?: boolean }) {
    const series = table.headers.slice(1);
    return (
        <AireInteractive
            titre={table.title}
            lignes={table.rows as LigneJour[]}
            series={series.map((nom, rang) => ({ nom, couleur: SERIES[rang] }))}
            resume={(totaux) => `${series.map((nom, rang) => `${nombre.format(totaux[rang])} ${nom.toLowerCase()}`).join(' · ')} (unités) sur la période`}
            vide="Aucun mouvement de stock sur cette période."
            compact={compact}
        />
    );
}

/**
 * Grille des graphiques d'une section. Avec des répartitions (anneau et tableau), deux colonnes seulement, dans l'ordre
 * du serveur : pour le parc, « Chambres par type » et « Comparatif des cités », puis « Occupation et disponibilité par
 * cité » et « Chambres par genre ».
 */
function GrilleGraphiques({ tables, detail, pleine, repartitions, sansVide = false }: { tables: ReportTable[]; detail: boolean; pleine: boolean; repartitions: boolean; sansVide?: boolean }) {
    // « Vie résidentielle » : la répartition (« Sanctions prononcées ») prend deux colonnes sur trois, les autres
    // graphiques complètent les lignes. Seule, elle garde ses deux colonnes.
    if (sansVide && !detail && tables.some((table) => table.kind === 'breakdown')) {
        const autres = tables.filter((table) => table.kind !== 'breakdown').length;
        return (
            <div className="grid gap-4 xl:grid-cols-3">
                {tables.map((table, index) => (
                    <ReportChartCard
                        key={table.title}
                        table={table}
                        className={cn(
                            table.kind === 'breakdown' && 'xl:col-span-2',
                            // Deux autres graphiques : empilés à gauche de la répartition.
                            table.kind === 'breakdown' && autres === 2 && 'xl:col-start-2 xl:row-span-2 xl:row-start-1',
                            // Trois autres graphiques : le premier est élargi (2 + 1, puis 1 + 2).
                            autres === 3 && index === 0 && 'xl:col-span-2',
                        )}
                    />
                ))}
            </div>
        );
    }

    return (
        <div className={cn('grid gap-4', !pleine && 'lg:grid-cols-2', (sansVide ? tables.length === 3 : tables.length >= 3) && !repartitions && '2xl:grid-cols-3')}>
            {tables.map((table, index) => table.kind === 'aire' && !detail ? (
                // Évolution avec choix de la période : toute la ligne.
                <div key={table.title} className={cn('flex min-w-0', !pleine && 'lg:col-span-2')}>
                    <GraphiqueAire table={table} />
                </div>
            ) : (
                <ReportChartCard
                    key={table.title}
                    table={detail ? { ...table, kind: 'detail' } : table}
                    // Deux colonnes et un nombre impair de graphiques : le dernier prend toute la ligne (pas de vide en fin de ligne).
                    className={cn(
                        'bg-white',
                        !pleine && (repartitions || sansVide) && tables.length % 2 === 1 && index === tables.length - 1 && 'lg:col-span-2',
                        // Répartition seule sur sa ligne (« Résidents par type de chambre ») : deux tiers de la largeur au plus.
                        !pleine && repartitions && tables.length % 2 === 1 && index === tables.length - 1 && table.kind === 'breakdown' && 'xl:max-w-[calc(100%*2/3)]',
                        sansVide && !repartitions && tables.length === 3 && '2xl:col-span-1',
                    )}
                />
            ))}
        </div>
    );
}

/** Graphiques repliés sous les indicateurs : fermé à l’ouverture, le libellé suit l’état (« Voir » / « Masquer »). */
function AccordeonGraphiques({ tables }: { tables: ReportTable[] }) {
    const [graphiques, setGraphiques] = useState('');
    return (
        <Accordion type="single" collapsible value={graphiques} onValueChange={setGraphiques}>
            <AccordionItem value="graphiques">
                <AccordionTrigger>
                    <span className="flex size-9 shrink-0 items-center justify-center rounded-brand bg-soft text-primary" aria-hidden>
                        <BarChart3 {...ICON} />
                    </span>
                    <span className="flex min-w-0 flex-1 flex-col gap-0.5 sm:flex-row sm:items-center sm:justify-between sm:gap-3">
                        <span>Graphiques</span>
                        <span className="text-xs font-medium text-primary">
                            {graphiques ? 'Masquer les graphiques' : `Voir les graphiques (${tables.length})`}
                        </span>
                    </span>
                </AccordionTrigger>
                <AccordionContent className="p-4">
                    <GrilleGraphiques tables={tables} detail={false} pleine={tables.length === 1} repartitions />
                </AccordionContent>
            </AccordionItem>
        </Accordion>
    );
}

function SectionRapport({
    section,
    detail = false,
    disposition,
    periode,
    accordeon = false,
    sansVide = false,
}: {
    section: Section;
    detail?: boolean;
    disposition?: Disposition;
    /** Dates du rapport, reprises par certaines cartes. */
    periode?: string;
    /** Graphiques rangés dans un accordéon « Graphiques » (fermé à l’ouverture de la page). */
    accordeon?: boolean;
    /** Cartes et graphiques élargis pour remplir chaque ligne (« Vie résidentielle »). */
    sansVide?: boolean;
}) {
    const metrics = Object.entries(section.metrics).map(([label, value]) => metrique(label, value));
    // Graphiques placés à côté des cartes de leur thème (`graphique` de la disposition) ; les autres vont dans la grille.
    const places = section.tables.filter((table) => table.kind === 'aire' && disposition?.groupes.some((groupe) => groupe.graphique === table.title));
    const tables = section.tables.filter((table) => !places.includes(table));
    // Un seul tableau prend toute la largeur ; deux ou plus se partagent la ligne.
    const pleine = tables.length === 1;
    // Répartitions et barres empilées : deux colonnes au plus, pour garder des cartes lisibles.
    const repartitions = !detail && tables.some((table) => table.kind === 'breakdown' || table.kind === 'stacked');

    return (
        <section className="flex flex-col gap-4 rounded-md border bg-white p-5 break-inside-avoid">
            {/* Vue générale organisée par thèmes : le titre de l’onglet suffit, pas d’en-tête de section. */}
            {!disposition && (
                <header>
                    <h2 className="font-semibold text-gray-900">{section.title}</h2>
                    <p className="mt-1 text-xs leading-5 text-muted">{section.note}</p>
                </header>
            )}

            {section.unavailable ? (
                <p role="status" className="flex gap-2 rounded-brand border border-[#F9D98A] bg-[#FEEBC0] p-3 text-sm text-[#6B3F00]">
                    <AlertTriangle {...ICON} className="shrink-0" />
                    Statistiques indisponibles : ce module n’est pas encore installé dans la base de données.
                </p>
            ) : (
                <>
                    {metrics.length > 0 && disposition && (
                        <KpiGroupes
                            metrics={section.metrics}
                            disposition={disposition}
                            periode={periode}
                            graphiques={Object.fromEntries(places.map((table) => [table.title, <GraphiqueAire key={table.title} table={table} compact />]))}
                        />
                    )}
                    {metrics.length > 0 && !disposition && (
                        <div className={sansVide ? 'flex flex-wrap gap-3 *:min-w-0 *:grow *:basis-56' : 'grid gap-3 sm:grid-cols-2 lg:grid-cols-3 2xl:grid-cols-4'}>
                            {metrics.map((metric, index) => (
                                <StatCard key={metric.label} label={metric.label} value={metric.value} tone={TONES[index % TONES.length]}>
                                    {metric.percent !== null && (
                                        <div className="h-1.5 overflow-hidden rounded-full bg-white/70">
                                            <span className="block h-full rounded-full bg-current" style={{ width: `${Math.min(100, Math.max(0, metric.percent))}%` }} />
                                        </div>
                                    )}
                                </StatCard>
                            ))}
                        </div>
                    )}
                    {tables.length > 0 &&
                        (accordeon ? (
                            <AccordeonGraphiques tables={tables} />
                        ) : (
                            <GrilleGraphiques tables={tables} detail={detail} pleine={pleine} repartitions={repartitions} sansVide={sansVide} />
                        ))}
                </>
            )}
        </section>
    );
}
