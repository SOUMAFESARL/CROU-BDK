import { Link, router, usePage } from '@inertiajs/react';
import {
    AlertTriangle,
    ArrowLeft,
    ArrowRight,
    BedDouble,
    Building2,
    ClipboardList,
    DoorOpen,
    KeyRound,
    LayoutGrid,
    Package,
    Printer,
    Search,
    Settings2,
    Users,
    Wallet,
    Wrench,
    ShieldCheck,
    X,
    type LucideIcon,
} from 'lucide-react';
import { useEffect, useRef, useState, type FormEvent, type ReactNode } from 'react';
import { AdminLayout } from '@/components/layout/admin-layout';
import { ICON } from '@/components/layout/app-sidebar';
import { nombre, ReportChartCard, type ReportTable } from '@/components/reporting/report-charts';
import { Button } from '@/components/ui/button';
import { DatePicker } from '@/components/ui/date-picker';
import { PageHeader } from '@/components/ui/page-header';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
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
    filters: { periode: Periode; debut: string; fin: string; cite: string | null };
    cites: { id: string; name: string }[];
    synthese: string;
    canExport: boolean;
    generatedAt: string;
};

const PERIODES: { value: Periode; label: string }[] = [
    { value: 'week', label: 'Cette semaine' },
    { value: 'month', label: 'Ce mois' },
    { value: 'quarter', label: 'Ce trimestre' },
    { value: 'year', label: 'Cette année' },
    { value: 'custom', label: 'Dates personnalisées' },
];

/** Icône et description de chaque module (clés de HousingReportingService::MODULES). */
const MODULES: Record<string, { icon: LucideIcon; description: string }> = {
    'parc-immobilier': { icon: Building2, description: 'Capacité, occupation, places libres et comparatif des cités.' },
    equipements: { icon: Package, description: 'Stock central, seuils d’alerte, entrées et sorties.' },
    campagnes: { icon: ClipboardList, description: 'Dossiers déposés, parcours, niveaux et taux de satisfaction.' },
    residents: { icon: Users, description: 'Résidents actifs, nouvelles affectations et contrats approuvés.' },
    'entree-logement': { icon: KeyRound, description: 'Notifications envoyées et rendez-vous d’entrée.' },
    'vie-cite': { icon: BedDouble, description: 'Maintenance, discipline et annonces.' },
    departs: { icon: DoorOpen, description: 'Demandes de sortie, états des lieux et décomptes.' },
    finances: { icon: Wallet, description: 'Loyers facturés, encaissements et paiements en ligne.' },
    'parametrage-herb': { icon: Settings2, description: 'Types de chambres, de cités et d’équipements.' },
    maintenance: { icon: Wrench, description: 'Ordres de travail, délais de résolution et historique des réparations.' },
    direction: { icon: LayoutGrid, description: 'Indicateurs de pilotage des résidences, des admissions et des finances.' },
    audit: { icon: ShieldCheck, description: 'Connexions et opérations enregistrées dans le journal d’activité.' },
};

/** Teintes des KPI dans un ordre fixe (voir components/ui/stat-card.tsx). */
const TONES: KpiTone[] = ['green', 'blue', 'amber', 'plum', 'neutral', 'red'];

/** Le libellé porte l’unité (« … (F CFA) », « … (%) ») : elle passe dans la valeur. */
function metrique(label: string, value: number) {
    if (label.endsWith('(F CFA)')) return { label: label.replace(/\s*\(F CFA\)$/, ''), value: `${nombre.format(value)} F CFA`, percent: null };
    if (label.endsWith('(%)')) return { label: label.replace(/\s*\(%\)$/, ''), value: `${nombre.format(value)} %`, percent: value };
    return { label, value: nombre.format(value), percent: null };
}

export default function ReportingIndex({ module, modules, reports, filters, cites, synthese, canExport, generatedAt }: ReportingProps) {
    const { errors } = usePage<SharedProps>().props;
    const courant = modules.find((item) => item.key === module);
    const titre = courant?.label ?? 'Statistiques par module';
    const sections = reports.flatMap((report) => report.sections);
    const overview = sections.find((section) => section.tab === 'overview');
    const details = overview ? sections.filter((section) => section !== overview) : sections;

    return (
        <AdminLayout title={`Statistiques — ${courant?.label ?? 'Hébergement'}`}>
            <div className="max-w-[1600px]">
                <PageHeader
                    title={titre}
                    actions={
                        module !== 'synthese' && canExport ? (
                            <Button variant="secondary" size="sm" className="h-10 px-4 print:hidden" onClick={() => window.print()}>
                                <Printer {...ICON} />
                                Imprimer / PDF
                            </Button>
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
                            <Link href={synthese} className="inline-flex w-fit items-center gap-2 text-sm font-medium text-primary hover:underline print:hidden">
                                <ArrowLeft {...ICON} className="size-4" />
                                Tous les modules
                            </Link>
                            <Filtres key={module} filters={filters} cites={cites} showCite={module !== 'audit'} />
                            {overview || details.length > 1 ? (
                                <Tabs key={module} defaultValue="overview">
                                    <TabsList aria-label="Statistiques du module" className="print:hidden">
                                        <TabsTrigger value="overview">Vue générale</TabsTrigger>
                                        {details.map((section) => (
                                            <TabsTrigger key={section.title} value={section.tab ?? section.title}>{section.title}</TabsTrigger>
                                        ))}
                                    </TabsList>
                                    <TabsContent value="overview" className="flex flex-col gap-5">
                                        {(overview ? [overview] : sections).map((section) => (
                                            <SectionRapport key={section.title} section={section} />
                                        ))}
                                    </TabsContent>
                                    {details.map((section) => (
                                        <TabsContent key={section.title} value={section.tab ?? section.title}>
                                            <SectionRapport section={section} detail />
                                        </TabsContent>
                                    ))}
                                </Tabs>
                            ) : sections.map((section) => <SectionRapport key={section.title} section={section} />)}

                            <p className="text-xs text-muted">
                                Rapport généré le {generatedAt}. Les états et soldes correspondent aux données actuelles, même pour une période passée.
                            </p>
                        </>
                    )}
                </div>
            </div>
        </AdminLayout>
    );
}

/** Filtres GET (période, dates, cité) ; modifier une date bascule sur « Dates personnalisées ». */
function Filtres({ filters, cites, showCite }: Pick<ReportingProps, 'filters' | 'cites'> & { showCite: boolean }) {
    const [periode, setPeriode] = useState<Periode>(filters.periode);
    const [debut, setDebut] = useState(filters.debut);
    const [fin, setFin] = useState(filters.fin);
    const [cite, setCite] = useState(filters.cite ?? '');
    const [erreur, setErreur] = useState<string | null>(null);

    const appliquer = (event: FormEvent) => {
        event.preventDefault();
        if (periode === 'custom' && (!debut || !fin)) return setErreur('Renseignez les dates de début et de fin.');
        if (periode === 'custom' && fin < debut) return setErreur('La date de fin doit être postérieure ou égale à la date de début.');
        setErreur(null);
        router.get(
            window.location.pathname,
            { periode, ...(periode === 'custom' ? { debut, fin } : {}), ...(cite ? { cite } : {}) },
            { preserveScroll: true, preserveState: true },
        );
    };

    return (
        <form onSubmit={appliquer} className="flex flex-col gap-3 rounded-md border bg-white p-4 print:hidden" noValidate>
            <div className={cn('grid gap-3 sm:grid-cols-2 lg:items-end', showCite ? 'lg:grid-cols-[repeat(4,minmax(0,1fr))_auto]' : 'lg:grid-cols-[repeat(3,minmax(0,1fr))_auto]')}>
                <Champ label="Période" id="report-period">
                    <Select value={periode} onValueChange={(value) => setPeriode(value as Periode)}>
                        <SelectTrigger id="report-period" className="h-11">
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            {PERIODES.map((option) => (
                                <SelectItem key={option.value} value={option.value}>
                                    {option.label}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>
                </Champ>
                <Champ label="Début" id="report-start">
                    <DatePicker
                        id="report-start"
                        value={debut}
                        max={fin}
                        invalid={!!erreur}
                        onChange={(value) => {
                            setDebut(value);
                            setPeriode('custom');
                        }}
                    />
                </Champ>
                <Champ label="Fin" id="report-end">
                    <DatePicker
                        id="report-end"
                        value={fin}
                        min={debut}
                        invalid={!!erreur}
                        onChange={(value) => {
                            setFin(value);
                            setPeriode('custom');
                        }}
                    />
                </Champ>
                {showCite && <Champ label="Cité" id="report-cite">
                    <Select value={cite || 'all'} onValueChange={(value) => setCite(value === 'all' ? '' : value)}>
                        <SelectTrigger id="report-cite" className="h-11">
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem value="all">Toutes les cités</SelectItem>
                            {cites.map((item) => (
                                <SelectItem key={item.id} value={item.id}>
                                    {item.name}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>
                </Champ>}
                <Button type="submit">Appliquer</Button>
            </div>
            {erreur && (
                <p role="alert" className="text-xs font-medium text-red-600">
                    {erreur}
                </p>
            )}
        </form>
    );
}

function Champ({ label, id, children }: { label: string; id: string; children: ReactNode }) {
    return (
        <div className="space-y-1.5">
            <label htmlFor={id} className="block text-sm font-medium text-gray-800">
                {label}
            </label>
            {children}
        </div>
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
                                <strong className="font-semibold text-gray-900">{item.label}</strong>
                                <small className="text-sm text-muted">{meta?.description}</small>
                                <span className="mt-2 flex items-center gap-1 text-sm font-medium text-primary">
                                    Consulter les statistiques
                                    <ArrowRight {...ICON} className="size-4 transition-transform group-hover:translate-x-0.5" />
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
                className="h-14 w-full rounded-brand border border-gray-200 bg-white pr-24 pl-14 text-base text-gray-900 shadow-sm transition-colors outline-none placeholder:text-gray-400 hover:border-gray-300 focus:border-primary focus:ring-2 focus:ring-secondary/40 [&::-webkit-search-cancel-button]:hidden"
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

function SectionRapport({ section, detail = false }: { section: Section; detail?: boolean }) {
    const metrics = Object.entries(section.metrics).map(([label, value]) => metrique(label, value));
    // Un seul tableau prend toute la largeur ; deux ou plus se partagent la ligne.
    const pleine = section.tables.length === 1;

    return (
        <section className="flex flex-col gap-4 rounded-md border bg-white p-5 break-inside-avoid">
            <header>
                <h2 className="font-semibold text-gray-900">{section.title}</h2>
                <p className="mt-1 text-xs leading-5 text-muted">{section.note}</p>
            </header>

            {section.unavailable ? (
                <p role="status" className="flex gap-2 rounded-brand border border-[#F9D98A] bg-[#FEEBC0] p-3 text-sm text-[#6B3F00]">
                    <AlertTriangle {...ICON} className="shrink-0" />
                    Statistiques indisponibles : ce module n’est pas encore installé dans la base de données.
                </p>
            ) : (
                <>
                    {metrics.length > 0 && (
                        <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3 2xl:grid-cols-4">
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
                    {section.tables.length > 0 && (
                        <div className={cn('grid gap-4', !pleine && 'lg:grid-cols-2 2xl:grid-cols-3')}>
                            {section.tables.map((table) => (
                                <ReportChartCard key={table.title} table={detail ? { ...table, kind: 'detail' } : table} className="bg-white" />
                            ))}
                        </div>
                    )}
                </>
            )}
        </section>
    );
}
