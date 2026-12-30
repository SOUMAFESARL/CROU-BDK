import { router } from "@inertiajs/react";
import {
    ArrowRight,
    Building2,
    CalendarDays,
    ChevronLeft,
    ChevronRight,
} from "lucide-react";
import {
    useEffect,
    useId,
    useRef,
    useState,
    type CSSProperties,
    type ReactNode,
} from "react";
import {
    Area,
    AreaChart,
    Bar,
    BarChart,
    CartesianGrid,
    Cell,
    LabelList,
    Pie,
    PieChart,
    XAxis,
    YAxis,
} from "recharts";
import { AdminLayout } from "@/components/layout/admin-layout";
import { ICON } from "@/components/layout/app-sidebar";
import { type ModuleLink } from "@/components/layout/module-home";
import {
    DatesPeriode,
    datesParDefaut,
    repereDates,
} from "@/components/reporting/dates-periode";
import { Card, CardContent, CardHeader, CardTitle } from "@/components/ui/card";
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from "@/components/ui/select";
import {
    ChartContainer,
    ChartTooltip,
    ChartTooltipContent,
    type ChartConfig,
} from "@/components/ui/chart";
import { StatCard, type KpiTone } from "@/components/ui/stat-card";
import { cn } from "@/lib/utils";
import { Separator } from "@/components/ui/separator";

type Period =
    | "campaign"
    | "today"
    | "week"
    | "month"
    | "quarter"
    | "year"
    | "custom";

type DashboardProps = {
    access: {
        roleName: string;
        students: boolean;
        housing: boolean;
        parc: boolean;
        admissions: boolean;
        finance: boolean;
        maintenance: boolean;
    };
    period: Period;
    /** Canevas choisi dans le type de période : lundi de la semaine, `2026-12`, `2026-T4`, `2026` ou, période personnalisée, `2026-12-05_2026-12-28`. */
    reference: string;
    /** Canevas proposés, du plus récent (en cours) au plus ancien ; vide pour « Aujourd’hui » et une période personnalisée. */
    references: { value: string; label: string }[];
    periodLabel: string;
    stats: {
        students: number;
        occupiedBeds: number;
        capacity: number;
        availableBeds: number;
        occupancyRate: number;
        revenue: number;
        revenueLabel: string | null;
        pendingRequests: number;
        openWorkOrders: number;
        urgentWorkOrders: number;
    };
    trend: { labels: string[]; requests: number[]; payments: number[] };
    residences: {
        name: string;
        capacity: number;
        occupied: number;
        rate: number;
    }[];
    /** Modules de la gestion hébergement ouverts au rôle, avec leurs chiffres clés (`HousingDashboardRecap`). */
    modules: ModuleRecap[];
    links: {
        parc: string | null;
        admissions: string | null;
        paiements: string | null;
        maintenance: string | null;
    };
};

type ModuleChart = {
    /**
     * `donut` : anneau et légende ; `bars` : barres horizontales par catégorie ;
     * `columns` : colonnes par catégorie ou par mois ; `area` : courbe sur la période choisie ;
     * `pie` : camembert plein, libellé et nombre dans chaque part (shadcn « Pie Chart - Label List ») ;
     * `breakdown` : anneau et tableau (nombre, lien vers l’onglet).
     */
    kind: "donut" | "bars" | "columns" | "area" | "pie" | "breakdown";
    title: string;
    center: string | null;
    caption: string | null;
    items: {
        label: string;
        value: number;
        display: string;
        color: string;
        /** `breakdown` : onglet de la page du module ouvert par la ligne. */
        href?: string | null;
        /** `breakdown` : déjà compté dans les autres catégories (ligne « dont », hors de l’anneau). */
        overlap?: boolean;
        /** `pie` : fond de la ligne de légende (ex. fond d’une carte KPI). */
        legend?: string;
        /** `pie` : couleur du libellé écrit dans la part (blanc par défaut). */
        text?: string;
    }[];
    /** `breakdown` : période affichée en pied de carte. */
    period?: string | null;
};

type ModuleRecap = Pick<
    ModuleLink,
    "label" | "icon" | "href" | "color" | "description"
> & {
    key: string;
    chart: ModuleChart | null;
    unavailable: boolean;
};

const PERIODS: { value: Period; label: string }[] = [
    // Année universitaire (1er septembre – 31 août), proposée par défaut.
    { value: "campaign", label: "Année de campagne" },
    { value: "today", label: "Aujourd’hui" },
    { value: "week", label: "Semaine" },
    { value: "month", label: "Mois" },
    { value: "quarter", label: "Trimestre" },
    { value: "year", label: "Année" },
    { value: "custom", label: "Période personnalisée" },
];

/** Couleurs de la charte utilisées par les graphiques. */
const COLORS = {
    primary: "#006400",
    secondary: "#86BB46",
    accent: "#FAAB04",
    soft: "#EBF8DE",
    danger: "#DC2626",
};

const nombre = new Intl.NumberFormat("fr-FR");
const pourcentage = new Intl.NumberFormat("fr-FR", {
    maximumFractionDigits: 1,
});
const compact = new Intl.NumberFormat("fr-FR", {
    notation: "compact",
    maximumFractionDigits: 1,
});

/** Change le type de période (le canevas en cours est alors retenu) ou, avec `repere`, le canevas précis. */
function changerPeriode(periode: string, repere?: string) {
    router.get(
        window.location.pathname,
        repere ? { periode, repere } : { periode },
        // Dates libres : le calendrier ouvert pendant le chargement ne se referme pas.
        { preserveScroll: true, preserveState: periode === "custom" },
    );
}

const TRIGGER_CLASS =
    "h-10 w-full border-primary bg-white font-semibold text-primary hover:bg-soft focus:ring-0 focus-visible:bg-soft data-[state=open]:bg-soft sm:w-auto [&_svg]:text-primary";

/**
 * Période personnalisée « du … au … ». Les dates choisies s’affichent sans attendre le serveur : changer la seconde
 * pendant le chargement ne perd pas la première.
 */
function CustomDates({ reference }: { reference: string }) {
    const [dates, setDates] = useState(reference);
    useEffect(() => setDates(reference), [reference]);
    const [debut, fin] = dates.split("_");

    return (
        <DatesPeriode
            debut={debut}
            fin={fin}
            onChange={(value) => {
                setDates(repereDates(value));
                changerPeriode("custom", repereDates(value));
            }}
        />
    );
}

/**
 * Choix de la période : type (aujourd’hui, semaine, mois…) puis canevas précis, avec navigation précédent / suivant,
 * ou deux dates libres (« Période personnalisée »).
 */
function PeriodPicker({
    period,
    reference,
    references,
}: Pick<DashboardProps, "period" | "reference" | "references">) {
    const index = references.findIndex((option) => option.value === reference);
    // La liste va du plus récent au plus ancien : « précédent » descend dans la liste.
    const previous = index >= 0 ? references[index + 1] : undefined;
    const next = index > 0 ? references[index - 1] : undefined;
    const navButton =
        "inline-flex size-10 shrink-0 items-center justify-center rounded-brand border border-primary bg-white text-primary hover:bg-soft disabled:cursor-not-allowed disabled:border-gray-300 disabled:text-gray-300 disabled:hover:bg-white";

    return (
        <div className="flex w-full flex-col gap-2 sm:w-auto sm:flex-row sm:flex-wrap sm:items-center">
            <Select
                value={period}
                onValueChange={(value) =>
                    value === "custom"
                        ? changerPeriode(value, repereDates(datesParDefaut()))
                        : changerPeriode(value)
                }
            >
                <SelectTrigger
                    aria-label="Choisir un type de période"
                    className={TRIGGER_CLASS}
                >
                    <span className="flex items-center gap-2">
                        <CalendarDays {...ICON} className="text-primary" />
                        <SelectValue />
                    </span>
                </SelectTrigger>
                <SelectContent align="end">
                    {PERIODS.map((option) => (
                        <SelectItem key={option.value} value={option.value}>
                            {option.label}
                        </SelectItem>
                    ))}
                </SelectContent>
            </Select>
            {period === "custom" && <CustomDates reference={reference} />}
            {references.length > 0 && (
                <div className="flex items-center gap-2">
                    <button
                        type="button"
                        className={navButton}
                        disabled={!previous}
                        onClick={() =>
                            previous && changerPeriode(period, previous.value)
                        }
                        aria-label="Période précédente"
                        title="Période précédente"
                    >
                        <ChevronLeft {...ICON} />
                    </button>
                    <Select
                        value={reference}
                        onValueChange={(value) => changerPeriode(period, value)}
                    >
                        <SelectTrigger
                            aria-label="Choisir la période précise"
                            className={cn(TRIGGER_CLASS, "min-w-0 flex-1")}
                        >
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent align="end" className="max-h-80">
                            {references.map((option) => (
                                <SelectItem
                                    key={option.value}
                                    value={option.value}
                                >
                                    {option.label}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>
                    <button
                        type="button"
                        className={navButton}
                        disabled={!next}
                        onClick={() =>
                            next && changerPeriode(period, next.value)
                        }
                        aria-label="Période suivante"
                        title="Période suivante"
                    >
                        <ChevronRight {...ICON} />
                    </button>
                </div>
            )}
        </div>
    );
}

export default function DashboardIndex({
    access,
    period,
    reference,
    references,
    periodLabel,
    stats,
    trend,
    residences,
    modules,
    links,
}: DashboardProps) {
    const hasIndicators =
        access.housing ||
        access.admissions ||
        access.finance ||
        access.maintenance ||
        modules.length > 0;

    return (
        <AdminLayout title="Tableau de bord">
            <div className="flex max-w-[1600px] flex-col gap-4">
                <div className="entete-page flex flex-col gap-4">
                    <h1 className="page-title text-2xl font-medium text-gray-900">
                        Mon tableau de bord
                    </h1>
                    <Separator />
                </div>
                <div className="flex flex-col gap-4">
                    <div className="flex flex-col gap-3 sm:flex-row sm:flex-wrap sm:items-center sm:justify-between">
                        <p className="flex items-center gap-2 text-sm text-muted">
                            <span className="size-2 rounded-full bg-secondary ring-4 ring-soft" />
                            Données actualisées
                            <span className="h-3 w-px bg-gray-300" />
                            {periodLabel}
                        </p>
                        <PeriodPicker
                            period={period}
                            reference={reference}
                            references={references}
                        />
                    </div>
                </div>

                <KpiSection access={access} stats={stats} trend={trend} />

                {!hasIndicators && (
                    <Card className="gap-2">
                        <CardHeader>
                            <CardTitle>
                                Aucun indicateur disponible pour votre rôle
                            </CardTitle>
                        </CardHeader>
                        <CardContent className="text-sm text-muted">
                            Vos accès sont définis dans les rôles et permissions
                            par l’administrateur.
                        </CardContent>
                    </Card>
                )}

                {(access.finance || access.housing || modules.length > 0) && (
                    <ModulesRecap
                        leading={[
                            ...(access.finance
                                ? [
                                      {
                                          key: "payments-trend",
                                          node: (
                                              <PaymentsTrendChart
                                                  trend={trend}
                                              />
                                          ),
                                      },
                                  ]
                                : []),
                            ...(access.housing
                                ? [
                                      {
                                          key: "occupancy",
                                          node: (
                                              <OccupancyChart stats={stats} />
                                          ),
                                      },
                                  ]
                                : []),
                        ]}
                        modules={modules}
                        residences={access.housing ? residences : null}
                        parcUrl={links.parc}
                    />
                )}
            </div>
        </AdminLayout>
    );
}

type Kpi = {
    key: "students" | "housing" | "maintenance";
    label: string;
    value: string;
    extra?: string;
    highlight?: boolean;
};

/** KPI en cartes compactes (4 par ligne), la carte « Finances » à droite (dernière position). */
function KpiSection({
    access,
    stats,
    trend,
}: Pick<DashboardProps, "access" | "stats" | "trend">) {
    const kpis: Kpi[] = [];
    if (access.students) {
        kpis.push({
            key: "students",
            label: "Demandes enregistrées",
            value: nombre.format(stats.students),
        });
    }
    if (access.housing) {
        kpis.push({
            key: "housing",
            label: "Résidents",
            value: nombre.format(stats.occupiedBeds),
            extra: `${stats.occupancyRate}% d’occupation`,
        });
    }
    if (access.maintenance) {
        kpis.push({
            key: "maintenance",
            label: "Interventions ouvertes",
            value: nombre.format(stats.openWorkOrders),
            extra: `${stats.urgentWorkOrders} ${stats.urgentWorkOrders > 1 ? "urgentes" : "urgente"}`,
            highlight: stats.urgentWorkOrders > 0,
        });
    }

    if (kpis.length === 0 && !access.finance) {
        return null;
    }

    // Jusqu’à 4 cartes par ligne ; au-delà, elles passent à la ligne suivante.
    const columns = Math.min(kpis.length, 4);

    return (
        <div
            className={cn(
                "grid gap-3",
                kpis.length > 0 &&
                    access.finance &&
                    "xl:grid-cols-[minmax(0,1fr)_minmax(300px,0.4fr)]",
            )}
        >
            {kpis.length > 0 && (
                <div
                    className="grid gap-3 sm:grid-cols-2 lg:grid-cols-[repeat(var(--kpi-cols),minmax(0,1fr))]"
                    style={{ "--kpi-cols": columns } as CSSProperties}
                >
                    {kpis.map((kpi) => (
                        <StatCard
                            key={kpi.key}
                            label={kpi.label}
                            value={kpi.value}
                            extra={kpi.extra}
                            highlight={kpi.highlight}
                            tone={KPI_TONE[kpi.key]}
                        />
                    ))}
                </div>
            )}
            {access.finance && (
                <FinanceCard value={stats.revenueLabel ?? "—"} trend={trend} />
            )}
        </div>
    );
}

/** Teinte de chaque indicateur (voir `components/ui/stat-card.tsx`). */
const KPI_TONE: Record<Kpi["key"], KpiTone> = {
    students: "blue",
    housing: "green",
    maintenance: "plum",
};

function FinanceCard({
    value,
    trend,
}: {
    value: string;
    trend: DashboardProps["trend"];
}) {
    const data = trend.labels.map((label, index) => ({
        label,
        encaissements: trend.payments[index] ?? 0,
    }));
    const config = {
        encaissements: { label: "Encaissements", color: COLORS.accent },
    } satisfies ChartConfig;

    return (
        <article className="flex items-center gap-4 rounded-md border border-primary bg-primary p-3.5 text-white">
            <div className="flex shrink-0 flex-col gap-2">
                <small className="flex items-center gap-2 text-xs leading-4 font-medium">
                    Encaissements
                    <span className="rounded bg-[#FAAB04] px-1.5 py-0.5 font-semibold text-[#1F2328]">
                        Finances
                    </span>
                </small>
                <strong className="text-lg leading-5 font-bold">{value}</strong>
            </div>
            <ChartContainer
                config={config}
                className="aspect-auto h-11 min-w-0 flex-1"
            >
                <AreaChart
                    data={data}
                    margin={{ left: 0, right: 0, top: 2, bottom: 0 }}
                >
                    <defs>
                        <linearGradient
                            id="finance-fill"
                            x1="0"
                            y1="0"
                            x2="0"
                            y2="1"
                        >
                            <stop
                                offset="0%"
                                stopColor="var(--color-encaissements)"
                                stopOpacity={0.5}
                            />
                            <stop
                                offset="100%"
                                stopColor="var(--color-encaissements)"
                                stopOpacity={0}
                            />
                        </linearGradient>
                    </defs>
                    <XAxis dataKey="label" hide />
                    <ChartTooltip
                        cursor={false}
                        content={<ChartTooltipContent indicator="dot" />}
                    />
                    <Area
                        type="monotone"
                        dataKey="encaissements"
                        stroke="var(--color-encaissements)"
                        strokeWidth={2}
                        fill="url(#finance-fill)"
                    />
                </AreaChart>
            </ChartContainer>
        </article>
    );
}

function Panel({
    kicker,
    title,
    action,
    className,
    children,
}: {
    kicker: string;
    title: string;
    action?: ReactNode;
    className?: string;
    children: ReactNode;
}) {
    return (
        <section
            // Colonne flexible : le graphique (`FillHeight`) occupe la hauteur laissée par la carte voisine la plus haute.
            className={cn(
                "flex min-w-0 flex-col rounded-md border bg-white p-5",
                className,
            )}
        >
            <div className="mb-4 flex items-start justify-between gap-4">
                <div>
                    <p className="text-xs font-medium tracking-wider text-secondary uppercase">
                        {kicker}
                    </p>
                    <h2 className="mt-1 text-sm font-normal text-gray-700">
                        {title}
                    </h2>
                </div>
                {action}
            </div>
            {children}
        </section>
    );
}

/**
 * Zone qui s’étire jusqu’au bas de la carte (hauteur de sa rangée), sans descendre sous `minHeight`.
 * Le graphique y est posé en absolu : sa taille mesurée ne pèse pas sur la hauteur de la rangée,
 * qui peut donc aussi rétrécir quand la fenêtre change de taille.
 */
function FillHeight({
    minHeight,
    className,
    children,
}: {
    minHeight: number;
    className?: string;
    children: ReactNode;
}) {
    return (
        <div
            className={cn("relative min-h-0 w-full flex-1", className)}
            style={{ minHeight }}
        >
            <div className="absolute inset-0">{children}</div>
        </div>
    );
}

function PaymentsTrendChart({ trend }: { trend: DashboardProps["trend"] }) {
    const data = trend.labels.map((label, index) => ({
        label,
        encaissements: trend.payments[index] ?? 0,
    }));
    const config = {
        encaissements: { label: "Encaissements", color: COLORS.primary },
    } satisfies ChartConfig;

    return (
        <Panel kicker="Finances" title="Évolution des encaissements">
            <FillHeight minHeight={256}>
                <ChartContainer
                    config={config}
                    className="aspect-auto h-full w-full"
                >
                    <BarChart
                        data={data}
                        margin={{ left: 0, right: 8, top: 8 }}
                    >
                        <CartesianGrid vertical={false} strokeDasharray="4 4" />
                        <XAxis
                            dataKey="label"
                            tickLine={false}
                            axisLine={false}
                            tickMargin={8}
                            minTickGap={16}
                        />
                        <YAxis
                            tickLine={false}
                            axisLine={false}
                            width={48}
                            tickFormatter={(value: number) =>
                                `${compact.format(value)} F`
                            }
                        />
                        <ChartTooltip
                            content={<ChartTooltipContent indicator="dot" />}
                        />
                        <Bar
                            dataKey="encaissements"
                            fill="var(--color-encaissements)"
                            radius={[4, 4, 0, 0]}
                            maxBarSize={28}
                        />
                    </BarChart>
                </ChartContainer>
            </FillHeight>
        </Panel>
    );
}

function Donut({
    data,
    config,
    center,
    caption,
    centerColor,
}: {
    data: { name: string; value: number; fill: string }[];
    config: ChartConfig;
    center: string;
    caption: string;
    centerColor?: string;
}) {
    return (
        // Recharts 3 n’affiche plus les <Label> enfants de <Pie> : le texte central est superposé en HTML.
        <FillHeight minHeight={240}>
            <ChartContainer
                config={config}
                className="aspect-auto h-full w-full"
            >
                <PieChart>
                    <ChartTooltip
                        content={
                            <ChartTooltipContent hideLabel nameKey="name" />
                        }
                    />
                    <Pie
                        data={data}
                        dataKey="value"
                        nameKey="name"
                        innerRadius="70%"
                        outerRadius="95%"
                        strokeWidth={3}
                        stroke="#fff"
                    >
                        {data.map((entry) => (
                            <Cell key={entry.name} fill={entry.fill} />
                        ))}
                    </Pie>
                </PieChart>
            </ChartContainer>
            <div className="pointer-events-none absolute inset-0 flex flex-col items-center justify-center text-center">
                <strong
                    className="text-2xl leading-7 font-bold text-gray-900"
                    style={centerColor ? { color: centerColor } : undefined}
                >
                    {center}
                </strong>
                <small className="text-xs text-muted">{caption}</small>
            </div>
        </FillHeight>
    );
}

function OccupancyChart({ stats }: { stats: DashboardProps["stats"] }) {
    // Avec une capacité nulle, une part grise évite un anneau vide.
    const data =
        stats.capacity > 0
            ? [
                  {
                      name: "Occupés",
                      value: stats.occupiedBeds,
                      fill: COLORS.accent,
                  },
                  {
                      name: "Disponibles",
                      value: stats.availableBeds,
                      fill: COLORS.soft,
                  },
              ]
            : [{ name: "Aucun lit", value: 1, fill: "#E5E7EB" }];

    return (
        <Panel kicker="Capacité" title="Occupation globale">
            <Donut
                data={data}
                config={{}}
                center={`${pourcentage.format(stats.occupancyRate)} %`}
                caption="Taux d’occupation"
                centerColor={stats.capacity > 0 ? COLORS.accent : undefined}
            />
            <div className="mt-2 grid grid-cols-3 gap-2 text-sm">
                <Legend
                    color={COLORS.accent}
                    value={stats.occupiedBeds}
                    label="Occupés"
                />
                <Legend
                    color={COLORS.soft}
                    value={stats.availableBeds}
                    label="Disponibles"
                />
                <Legend
                    color={COLORS.secondary}
                    value={stats.capacity}
                    label="Capacité"
                />
            </div>
        </Panel>
    );
}

/** Fond léger, teinté de la couleur de la part, qui démarque chaque ligne de légende des graphiques circulaires. */
function legendBackground(color: string) {
    return `color-mix(in srgb, ${color} 12%, #F8F8F8)`;
}

function Legend({
    color,
    value,
    label,
}: {
    color: string;
    value: number;
    label: string;
}) {
    return (
        <div
            className="relative rounded-brand py-2 pr-2 pl-5"
            style={{ background: legendBackground(color) }}
        >
            <span
                className="absolute top-2.5 left-2 h-4 w-1 rounded"
                style={{ background: color }}
            />
            <strong className="block text-gray-900">
                {nombre.format(value)}
            </strong>
            <small className="text-muted">{label}</small>
        </div>
    );
}

function ResidencesPanel({
    residences,
    parcUrl,
}: {
    residences: DashboardProps["residences"];
    parcUrl: string | null;
}) {
    return (
        <Panel
            kicker="Hébergement"
            title="Occupation par cité"
            action={
                parcUrl && (
                    <a
                        href={parcUrl}
                        className="flex items-center gap-1 text-sm font-medium text-primary hover:underline"
                    >
                        Voir le parc <ArrowRight {...ICON} className="size-4" />
                    </a>
                )
            }
        >
            {residences.length === 0 ? (
                <div className="flex flex-col items-center gap-2 py-10 text-sm text-muted">
                    <Building2 size={24} strokeWidth={1.25} />
                    Aucune cité configurée pour le moment.
                </div>
            ) : (
                <div className="divide-y">
                    {residences.map((residence) => (
                        <div
                            key={residence.name}
                            className="flex items-center gap-4 py-2.5"
                        >
                            <div className="flex min-w-40 items-center gap-2.5">
                                <span className="grid size-8 place-items-center rounded-md bg-soft text-xs font-bold text-primary uppercase">
                                    {residence.name.slice(0, 2)}
                                </span>
                                <div className="min-w-0">
                                    <strong className="block truncate text-sm text-gray-900">
                                        {residence.name}
                                    </strong>
                                    <small className="text-muted">
                                        {residence.occupied} /{" "}
                                        {residence.capacity} lits
                                    </small>
                                </div>
                            </div>
                            <div className="flex flex-1 items-center gap-2">
                                <div className="h-1.5 flex-1 overflow-hidden rounded-full bg-soft">
                                    <span
                                        className="block h-full rounded-full bg-primary"
                                        style={{ width: `${residence.rate}%` }}
                                    />
                                </div>
                                <strong className="w-10 text-right text-sm text-gray-900">
                                    {residence.rate}%
                                </strong>
                            </div>
                        </div>
                    ))}
                </div>
            )}
        </Panel>
    );
}

/**
 * Récapitulatif de la gestion hébergement : un graphique par module accessible, par ordre de priorité,
 * sur le modèle des panneaux du tableau de bord (sur-titre, titre, anneau ou barres, légende).
 */
type DashboardCard = { key: string; node: ReactNode };

/**
 * Cartes mises en avant, dans cet ordre : finances (recouvrement, encaissements), occupation, admissions.
 * Les autres modules suivent dans l’ordre de priorité envoyé par le serveur (`HousingDashboardRecap::ORDRE`).
 * Seules les cartes que le rôle peut voir sont présentes : l’ordre s’applique à ce qui reste.
 */
const PRIORITY = [
    "admin.hebergement.paiements.index",
    "payments-trend",
    "occupancy",
    "residences",
    "admin.hebergement.campagnes_admission.campagnes",
];

/** Cartes larges : deux tiers d’une ligne sur écran large (deux colonnes en dessous). */
const WIDE_CARDS = ["admin.hebergement.campagnes_admission.campagnes"];

/** Cartes en demi-ligne : la moitié de la largeur sur écran large, deux par ligne (page 2, ligne 2). */
const HALF_CARDS = [
    "admin.hebergement.maintenance.index",
    "admin.hebergement.reaffectations.index",
];

/**
 * Grille de six colonnes sur écran large : une carte en occupe deux (trois par ligne), une carte large quatre,
 * une demi-ligne trois. En dessous, deux colonnes : une carte large les prend toutes les deux.
 */
function cardSpan(key: string) {
    if (WIDE_CARDS.includes(key)) {
        return { size: 4, wide: true };
    }
    if (HALF_CARDS.includes(key)) {
        return { size: 3, wide: false };
    }

    return { size: 2, wide: false };
}

/** Colonnes d’une ligne sur écran large. */
const ROW_COLUMNS = 6;

/** Classes Tailwind écrites en entier (elles doivent figurer telles quelles dans le source). */
const XL_SPAN: Record<number, string> = {
    2: "xl:col-span-2",
    3: "xl:col-span-3",
    4: "xl:col-span-4",
    6: "xl:col-span-6",
};

/**
 * Range les cartes d’une page en lignes de six colonnes (une carte plus petite comble la place laissée libre),
 * puis élargit les cartes d’une ligne incomplète pour qu’il ne reste pas de vide à droite : une carte seule
 * prend toute la ligne, deux cartes se la partagent à 50 % / 50 %. Sur deux colonnes, une carte seule sur sa
 * ligne (dernière carte, ou carte suivie d’une carte large) prend aussi toute la largeur.
 */
function layoutPage(cards: DashboardCard[]) {
    const rows: DashboardCard[][] = [];
    let rest = cards;
    while (rest.length > 0) {
        const row: DashboardCard[] = [];
        const left: DashboardCard[] = [];
        let free = ROW_COLUMNS;
        for (const card of rest) {
            const { size } = cardSpan(card.key);
            if (size <= free) {
                row.push(card);
                free -= size;
            } else {
                left.push(card);
            }
        }
        if (row.length === 0) {
            row.push(left.shift()!);
        }
        rows.push(row);
        rest = left;
    }

    const placed = rows.flatMap((row) => {
        const used = row.reduce((total, card) => total + cardSpan(card.key).size, 0);
        const shared = used < ROW_COLUMNS ? XL_SPAN[ROW_COLUMNS / row.length] : undefined;

        return row.map((card) => ({
            card,
            xl: shared ?? XL_SPAN[cardSpan(card.key).size],
        }));
    });

    // Deux colonnes (lg) : une carte normale en début de ligne reste seule si la suivante est large ou absente.
    let column = 0;

    return placed.map(({ card, xl }, index) => {
        const { wide } = cardSpan(card.key);
        let full = wide;
        if (!wide) {
            const next = placed[index + 1];
            full = column === 0 && (!next || cardSpan(next.card.key).wide);
            column = full ? 0 : 1 - column;
        }

        return { card, className: cn(full && "lg:col-span-2", xl) };
    });
}

/** Colonnes d’une page : deux lignes de six colonnes sur écran large. */
const SLOTS_PER_PAGE = 12;

/**
 * Répartit les cartes en pages de `SLOTS_PER_PAGE` colonnes, dans l’ordre de priorité. Une carte qui ne tient
 * plus dans la page passe à la suivante, et une carte plus petite qui la suit comble la place restée libre.
 */
function paginate(cards: DashboardCard[]): DashboardCard[][] {
    const pages: DashboardCard[][] = [];
    let rest = cards;
    while (rest.length > 0) {
        const page: DashboardCard[] = [];
        const left: DashboardCard[] = [];
        let free = SLOTS_PER_PAGE;
        for (const card of rest) {
            const { size } = cardSpan(card.key);
            if (size <= free) {
                page.push(card);
                free -= size;
            } else {
                left.push(card);
            }
        }
        pages.push(page);
        rest = left;
    }

    return pages;
}

function byPriority(cards: DashboardCard[]) {
    const rank = (card: DashboardCard) => {
        const index = PRIORITY.indexOf(card.key);

        return index === -1 ? PRIORITY.length : index;
    };

    // Tri stable : à rang égal, l’ordre du serveur est conservé.
    return [...cards].sort((a, b) => rank(a) - rank(b));
}

/**
 * Grille paginée de toutes les cartes-graphiques du tableau de bord, des plus importantes aux moins importantes :
 * finances, occupation, admissions, puis un graphique par module.
 */
function ModulesRecap({
    leading,
    modules,
    residences,
    parcUrl,
}: {
    leading: DashboardCard[];
    modules: ModuleRecap[];
    residences: DashboardProps["residences"] | null;
    parcUrl: string | null;
}) {
    const cards: DashboardCard[] = byPriority([
        ...leading,
        ...(residences
            ? [
                  {
                      key: "residences",
                      node: (
                          <ResidencesPanel
                              residences={residences}
                              parcUrl={parcUrl}
                          />
                      ),
                  },
              ]
            : []),
        ...modules.map((module) => ({
            key: module.key,
            node: <ModuleChartPanel module={module} />,
        })),
    ]);

    const [page, setPage] = useState(1);
    const top = useRef<HTMLDivElement>(null);
    const pages = paginate(cards);
    const lastPage = Math.max(1, pages.length);
    const current = Math.min(page, lastPage);
    const visible = pages[current - 1] ?? [];
    // Rang de la première carte de la page, pour « Cartes x à y sur z ».
    const before = pages
        .slice(0, current - 1)
        .reduce((total, cardsOfPage) => total + cardsOfPage.length, 0);

    // Un changement de période recharge les modules : retour à la première page.
    useEffect(() => setPage(1), [modules]);

    function goTo(next: number) {
        setPage(next);
        top.current?.scrollIntoView({ behavior: "smooth", block: "start" });
    }

    return (
        <div ref={top} className="flex scroll-mt-40 flex-col gap-4">
            {/* Lignes calculées par `layoutPage` : pas de vide en fin de ligne. */}
            <div className="grid gap-4 lg:grid-cols-2 xl:grid-cols-6">
                {layoutPage(visible).map(({ card, className }) => (
                    <div
                        key={card.key}
                        className={cn(
                            "flex min-w-0 flex-col *:flex-1",
                            className,
                        )}
                    >
                        {card.node}
                    </div>
                ))}
            </div>
            {lastPage > 1 && (
                <CardsPagination
                    page={current}
                    lastPage={lastPage}
                    first={before + 1}
                    last={before + visible.length}
                    total={cards.length}
                    onChange={goTo}
                />
            )}
        </div>
    );
}

/** Pagination locale des cartes : « Précédent », numéros de page, « Suivant ». */
function CardsPagination({
    page,
    lastPage,
    first,
    last,
    total,
    onChange,
}: {
    page: number;
    lastPage: number;
    first: number;
    last: number;
    total: number;
    onChange: (page: number) => void;
}) {
    const base =
        "inline-flex h-9 min-w-9 items-center justify-center gap-1 rounded-brand border px-2.5 text-sm font-medium transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-secondary disabled:cursor-not-allowed disabled:text-gray-500 disabled:hover:bg-transparent";
    const idle =
        "border-transparent text-gray-800 hover:bg-white/70 hover:text-primary";

    return (
        <nav
            aria-label="Pagination des cartes"
            // Collée en bas de l’écran tant que les cartes défilent (sous l’en-tête collant, `z-10`) ; effet verre : cartes floutées derrière.
            className="sticky bottom-3 z-[5] flex flex-col items-center justify-between gap-2 rounded-brand border border-white/70 bg-white/45 px-4 py-3 text-sm text-gray-800 shadow-lg ring-1 shadow-black/10 ring-black/5 backdrop-blur-md backdrop-saturate-150 sm:flex-row"
        >
            <span>
                Cartes {nombre.format(first)} à {nombre.format(last)} sur{" "}
                {nombre.format(total)}
            </span>
            <ul className="flex items-center gap-1">
                <li>
                    <button
                        type="button"
                        className={cn(base, idle)}
                        disabled={page <= 1}
                        onClick={() => onChange(page - 1)}
                        aria-label="Page précédente"
                    >
                        <ChevronLeft {...ICON} className="size-4" />
                        <span className="hidden sm:block">Précédent</span>
                    </button>
                </li>
                {Array.from({ length: lastPage }, (_, i) => i + 1).map((n) => (
                    <li key={n}>
                        <button
                            type="button"
                            className={cn(
                                base,
                                n === page
                                    ? "border-primary bg-primary text-white"
                                    : idle,
                            )}
                            aria-current={n === page ? "page" : undefined}
                            aria-label={`Page ${n}`}
                            onClick={() => onChange(n)}
                        >
                            {n}
                        </button>
                    </li>
                ))}
                <li>
                    <button
                        type="button"
                        className={cn(base, idle)}
                        disabled={page >= lastPage}
                        onClick={() => onChange(page + 1)}
                        aria-label="Page suivante"
                    >
                        <span className="hidden sm:block">Suivant</span>
                        <ChevronRight {...ICON} className="size-4" />
                    </button>
                </li>
            </ul>
        </nav>
    );
}

function ModuleChartPanel({
    module,
    className,
}: {
    module: ModuleRecap;
    className?: string;
}) {
    const chart = module.chart;

    return (
        <Panel
            className={className}
            kicker={module.label}
            title={chart?.title ?? module.description ?? module.label}
            action={
                // Lien classique : une partie des modules est encore servie en Blade.
                <a
                    href={module.href}
                    aria-label={`Ouvrir ${module.label}`}
                    className="flex shrink-0 items-center gap-1 text-sm font-medium text-primary hover:underline"
                >
                    Ouvrir <ArrowRight {...ICON} className="size-4" />
                </a>
            }
        >
            {!chart ? (
                <EmptyChart
                    text={
                        module.unavailable
                            ? "Graphique momentanément indisponible."
                            : "Aucune donnée pour ce module."
                    }
                />
            ) : chart.kind === "donut" ? (
                <DonutChart chart={chart} />
            ) : chart.kind === "area" ? (
                <TrendChart chart={chart} />
            ) : chart.kind === "pie" ? (
                <PieLabelChart chart={chart} />
            ) : chart.kind === "breakdown" ? (
                <BreakdownChart chart={chart} />
            ) : (
                <BarsChart chart={chart} />
            )}
        </Panel>
    );
}

function EmptyChart({ text }: { text: string }) {
    return (
        <div className="flex min-h-60 flex-1 flex-col items-center justify-center gap-2 text-sm text-muted">
            <Building2 size={24} strokeWidth={1.25} />
            {text}
        </div>
    );
}

/** Anneau, total au centre et légende en deux colonnes (modèle « Répartition des demandes »). */
function DonutChart({ chart }: { chart: ModuleChart }) {
    const filled = chart.items.filter((item) => item.value > 0);
    // Sans aucune valeur, une part grise évite un anneau vide.
    const data =
        filled.length > 0
            ? filled.map((item) => ({
                  name: item.label,
                  value: item.value,
                  fill: item.color,
              }))
            : [{ name: "Aucune donnée", value: 1, fill: "#E5E7EB" }];

    return (
        <>
            <Donut
                data={data}
                config={{}}
                center={chart.center ?? ""}
                caption={chart.caption ?? ""}
            />
            <ul className="mt-2 grid grid-cols-2 gap-2 text-sm">
                {chart.items.map((item) => (
                    <li
                        key={item.label}
                        className="flex min-w-0 items-center gap-2 rounded-brand px-2.5 py-1.5 text-muted"
                        style={{ background: legendBackground(item.color) }}
                    >
                        <span
                            className="size-2.5 shrink-0 rounded-full"
                            style={{ background: item.color }}
                        />
                        <span className="truncate" title={item.label}>
                            {item.label}
                        </span>
                        <strong className="ml-auto shrink-0 text-gray-900">
                            {item.display}
                        </strong>
                    </li>
                ))}
            </ul>
        </>
    );
}

/**
 * Camembert plein, libellé et nombre écrits dans chaque part (modèle shadcn « Pie Chart - Label List »),
 * total en en-tête. Les parts vides sont retirées du camembert ; sans aucune valeur, une part grise le remplace.
 */
function PieLabelChart({ chart }: { chart: ModuleChart }) {
    const filled = chart.items.filter((item) => item.value > 0);
    const total = filled.reduce((sum, item) => sum + item.value, 0);
    const data =
        filled.length > 0
            ? filled.map((item) => ({
                  name: item.label,
                  value: item.value,
                  display: item.display,
                  share: Math.round((100 * item.value) / total),
                  fill: item.color,
                  text: item.text ?? "#fff",
              }))
            : [
                  {
                      name: "Aucune donnée",
                      value: 1,
                      display: "0",
                      share: 0,
                      fill: "#E5E7EB",
                      text: "#fff",
                  },
              ];
    const config = Object.fromEntries(
        chart.items.map((item) => [
            item.label,
            { label: item.label, color: item.color },
        ]),
    ) satisfies ChartConfig;

    return (
        <>
            <Headline chart={chart} />
            <FillHeight minHeight={240}>
                <ChartContainer
                    config={config}
                    className="aspect-auto h-full w-full"
                >
                    <PieChart>
                        <ChartTooltip
                            content={
                                <ChartTooltipContent hideLabel nameKey="name" />
                            }
                        />
                        <Pie
                            data={data}
                            dataKey="value"
                            nameKey="name"
                            stroke="#fff"
                            strokeWidth={2}
                            isAnimationActive={false}
                        >
                            {data.map((entry) => (
                                <Cell key={entry.name} fill={entry.fill} />
                            ))}
                            {filled.length > 0 && (
                                <LabelList
                                    dataKey="name"
                                    content={<PieSliceLabel data={data} />}
                                />
                            )}
                        </Pie>
                    </PieChart>
                </ChartContainer>
            </FillHeight>
            <ul className="mt-2 grid grid-cols-2 gap-2 text-sm">
                {chart.items.map((item) => (
                    <li
                        key={item.label}
                        className="flex min-w-0 items-center gap-1.5 rounded-brand px-2 py-1.5 text-muted"
                        style={{
                            background:
                                item.legend ?? legendBackground(item.color),
                        }}
                    >
                        <span
                            className="size-2.5 shrink-0 rounded-full"
                            style={{ background: item.color }}
                        />
                        <span className="truncate" title={item.label}>
                            {item.label}
                        </span>
                        <strong className="ml-auto shrink-0 text-gray-900">
                            {item.display}
                            {total > 0 && (
                                <span className="ml-1 text-xs font-normal text-muted">
                                    ({Math.round((100 * item.value) / total)} %)
                                </span>
                            )}
                        </strong>
                    </li>
                ))}
            </ul>
        </>
    );
}

/**
 * Libellé d’une part du camembert : catégorie puis nombre (et part en %), au milieu de la part, en blanc
 * ou dans la couleur `text` de la part (part de teinte claire). La légende garde le gris de la charte.
 * Recharts 3 ne transmet que la géométrie polaire de la part (`viewBox`) : la position est calculée ici.
 */
function PieSliceLabel({
    data,
    viewBox,
    index,
}: {
    data: { name: string; display: string; share: number; text: string }[];
    viewBox?: {
        cx?: number;
        cy?: number;
        innerRadius?: number;
        outerRadius?: number;
        startAngle?: number;
        endAngle?: number;
    };
    index?: number;
}) {
    const entry = data[index ?? -1];
    // Part trop fine pour y écrire : le nombre reste dans la légende et l’infobulle.
    if (!entry || !viewBox || entry.share < 8) {
        return null;
    }
    const {
        cx = 0,
        cy = 0,
        innerRadius = 0,
        outerRadius = 0,
        startAngle = 0,
        endAngle = 0,
    } = viewBox;
    // Part unique (100 %) : au centre ; sinon aux trois cinquièmes du rayon, au milieu de l’arc.
    const radius =
        entry.share >= 100
            ? 0
            : innerRadius + (outerRadius - innerRadius) * 0.6;
    const angle = (-(startAngle + endAngle) / 2) * (Math.PI / 180);
    const x = cx + radius * Math.cos(angle);
    const y = cy + radius * Math.sin(angle);

    return (
        <text
            x={x}
            y={y}
            textAnchor="middle"
            dominantBaseline="central"
            fill={entry.text}
            fontSize={12}
        >
            <tspan x={x} dy="-0.6em" fontWeight={500}>
                {entry.name}
            </tspan>
            <tspan x={x} dy="1.3em" fontSize={13} fontWeight={600}>
                {entry.display} · {entry.share} %
            </tspan>
        </text>
    );
}

/** Barres par catégorie (`bars`, horizontales) ou colonnes par mois (`columns`). */
function BarsChart({ chart }: { chart: ModuleChart }) {
    if (chart.items.length === 0) {
        return <EmptyChart text="Aucune donnée pour le moment." />;
    }
    const data = chart.items.map((item) => ({
        label: item.label,
        valeur: item.value,
        // Valeur affichée au bout de la barre (montants déjà formatés par le serveur).
        affichage: item.display,
        fill: item.color,
    }));
    const config = {
        valeur: { label: "Nombre", color: COLORS.primary },
    } satisfies ChartConfig;
    const horizontal = chart.kind === "bars";

    return (
        <>
            <Headline chart={chart} />
            <FillHeight
                minHeight={
                    horizontal
                        ? Math.max(240, data.length * 40)
                        : chart.center
                          ? 200
                          : 240
                }
            >
                <ChartContainer
                    config={config}
                    className="aspect-auto h-full w-full"
                >
                    <BarChart
                        data={data}
                        layout={horizontal ? "vertical" : "horizontal"}
                        // À droite, la place du nombre affiché au bout des barres horizontales.
                        // En colonnes, en haut, la place du nombre affiché au-dessus de la plus haute colonne.
                        margin={{
                            left: 0,
                            right: horizontal ? 48 : 16,
                            top: horizontal ? 8 : 22,
                        }}
                    >
                        <CartesianGrid
                            vertical={!horizontal}
                            horizontal={horizontal ? false : true}
                            strokeDasharray="4 4"
                        />
                        {horizontal ? (
                            <>
                                <XAxis
                                    type="number"
                                    allowDecimals={false}
                                    hide
                                />
                                <YAxis
                                    type="category"
                                    dataKey="label"
                                    tickLine={false}
                                    axisLine={false}
                                    // Libellés alignés à gauche, au bord de la carte, précédés d’un trait de la couleur
                                    // de la barre : trait et espace (10 px) puis 24 caractères (environ 150 px en 12 px),
                                    // le reste sépare le libellé de la barre.
                                    width={180}
                                    tick={
                                        <LeftTick
                                            colors={data.map(
                                                (entry) => entry.fill,
                                            )}
                                        />
                                    }
                                />
                            </>
                        ) : (
                            <>
                                <XAxis
                                    dataKey="label"
                                    tickLine={false}
                                    axisLine={false}
                                    tickMargin={8}
                                    interval={0}
                                    // Libellés longs (ex. « Rapport de la commission ») sur deux lignes.
                                    height={36}
                                    tick={<WrappedTick />}
                                />
                                <YAxis
                                    allowDecimals={false}
                                    tickLine={false}
                                    axisLine={false}
                                    width={32}
                                />
                            </>
                        )}
                        <ChartTooltip
                            cursor={false}
                            content={<ChartTooltipContent indicator="dot" />}
                        />
                        <Bar
                            dataKey="valeur"
                            radius={horizontal ? [0, 4, 4, 0] : [4, 4, 0, 0]}
                            maxBarSize={28}
                        >
                            {data.map((entry) => (
                                <Cell key={entry.label} fill={entry.fill} />
                            ))}
                            {/* Nombre au bout de chaque barre, « 0 » compris. */}
                            <LabelList
                                dataKey="affichage"
                                position={horizontal ? "right" : "top"}
                                offset={horizontal ? 8 : 6}
                                className="fill-gray-900"
                                fontSize={13}
                                fontWeight={500}
                            />
                        </Bar>
                    </BarChart>
                </ChartContainer>
            </FillHeight>
        </>
    );
}

/**
 * Libellé de l'axe des barres horizontales, aligné à gauche : il part du bord gauche du graphique (l'axe
 * occupe les 180 premiers pixels, marge gauche nulle), précédé d'un trait vertical de la couleur de sa barre.
 * Au-delà de 24 caractères : « … » (texte entier en infobulle).
 */
function LeftTick({
    y = 0,
    payload,
    index = 0,
    colors,
}: {
    y?: number;
    payload?: { value: string };
    index?: number;
    colors: string[];
}) {
    const label = String(payload?.value ?? "");

    return (
        <g>
            <rect
                x={0}
                y={y - 7}
                width={3}
                height={14}
                rx={1.5}
                fill={colors[index] ?? COLORS.primary}
            />
            <text
                x={10}
                y={y}
                textAnchor="start"
                dominantBaseline="central"
                fontSize={12}
            >
                <title>{label}</title>
                {label.length > 24 ? `${label.slice(0, 23)}…` : label}
            </text>
        </g>
    );
}

/**
 * Libellé de l'axe des colonnes, coupé sur deux lignes au plus (au-delà : « … ») selon la place de chaque
 * colonne : sur une carte large, les libellés tiennent sur une ligne ; sur une carte étroite, six catégories
 * passent sans se chevaucher.
 */
function WrappedTick({
    x = 0,
    y = 0,
    payload,
    width,
    visibleTicksCount,
}: {
    x?: number | string;
    y?: number | string;
    payload?: { value: string | number };
    width?: number | string;
    visibleTicksCount?: number;
}) {
    // Environ 6,5 px par caractère en 11 px ; au moins 10 caractères par ligne.
    const column = Number(width) / Math.max(visibleTicksCount ?? 1, 1);
    const max = Number.isFinite(column)
        ? Math.max(10, Math.floor((column - 8) / 6.5))
        : 13;
    const lines: string[] = [];
    for (const word of String(payload?.value ?? "").split(" ")) {
        const last = lines.length - 1;
        if (last >= 0 && `${lines[last]} ${word}`.length <= max) {
            lines[last] = `${lines[last]} ${word}`;
        } else {
            lines.push(word);
        }
    }
    const shown = lines.slice(0, 2);
    if (lines.length > 2 || (shown[1]?.length ?? 0) > max) {
        shown[1] = `${(shown[1] ?? "").slice(0, max - 1)}…`;
    }

    return (
        <g transform={`translate(${x},${y})`}>
            <text textAnchor="middle" fontSize={11} fill="#54595F">
                {shown.map((line, index) => (
                    <tspan key={index} x={0} dy={index === 0 ? 10 : 13}>
                        {line}
                    </tspan>
                ))}
            </text>
        </g>
    );
}

/**
 * Anneau et tableau côte à côte (`breakdown`) : l’anneau répartit le total entre les catégories (couleurs pleines,
 * parts séparées), le tableau donne pour chacune le nombre et un lien vers l’onglet du module. Une catégorie `overlap` (déjà comptée ailleurs) n’est que dans le tableau, en ligne « dont ».
 */
function BreakdownChart({ chart }: { chart: ModuleChart }) {
    if (chart.items.length === 0) {
        return <EmptyChart text="Aucune donnée pour le moment." />;
    }
    const parts = chart.items.filter((item) => !item.overlap);
    const sum = parts.reduce((total, item) => total + item.value, 0);
    const filled = parts.filter((item) => item.value > 0);
    const data =
        filled.length > 0
            ? filled.map((item) => ({
                  name: item.label,
                  value: item.value,
                  fill: item.color,
              }))
            : [{ name: "Aucune demande", value: 1, fill: "#E5E7EB" }];

    return (
        <>
            {/* `flex-1` : la grille, donc l’anneau et le tableau, s’étire jusqu’au bas de la carte. */}
            <div className="grid flex-1 gap-3 md:grid-cols-[minmax(0,2fr)_minmax(0,3fr)]">
                <div className="flex flex-col rounded-md border p-4">
                    <FillHeight minHeight={224}>
                        <ChartContainer
                            config={{}}
                            className="aspect-auto h-full w-full"
                        >
                            <PieChart>
                                <ChartTooltip
                                    content={
                                        <ChartTooltipContent
                                            hideLabel
                                            nameKey="name"
                                        />
                                    }
                                />
                                <Pie
                                    data={data}
                                    dataKey="value"
                                    nameKey="name"
                                    innerRadius="74%"
                                    outerRadius="98%"
                                    paddingAngle={data.length > 1 ? 2 : 0}
                                    stroke="none"
                                    startAngle={90}
                                    endAngle={-270}
                                >
                                    {data.map((entry) => (
                                        <Cell
                                            key={entry.name}
                                            fill={entry.fill}
                                        />
                                    ))}
                                </Pie>
                            </PieChart>
                        </ChartContainer>
                        <div className="pointer-events-none absolute inset-0 flex flex-col items-center justify-center text-center">
                            <strong className="text-3xl leading-9 font-bold text-gray-900">
                                {chart.center ?? nombre.format(sum)}
                            </strong>
                            {chart.caption && (
                                <small className="text-xs text-muted">
                                    {chart.caption}
                                </small>
                            )}
                        </div>
                    </FillHeight>
                </div>

                <div className="min-w-0 overflow-x-auto rounded-md border">
                    <table className="w-full text-sm">
                        <thead>
                            <tr className="border-b text-left text-xs text-muted">
                                <th className="px-4 py-2.5 font-normal">
                                    Statut
                                </th>
                                <th className="px-2 py-2.5 text-right font-normal">
                                    Nombre
                                </th>
                                <th className="w-10" aria-label="Ouvrir" />
                            </tr>
                        </thead>
                        <tbody>
                            {chart.items.map((item) => (
                                <tr
                                    key={item.label}
                                    className="border-b last:border-b-0 hover:bg-[#F8F8F8]"
                                >
                                    <td
                                        className={cn(
                                            "px-4 py-2.5",
                                            item.overlap && "pl-9 text-muted",
                                        )}
                                    >
                                        <span className="flex min-w-0 items-center gap-2">
                                            {!item.overlap && (
                                                <span
                                                    className="size-2.5 shrink-0 rounded-full"
                                                    style={{
                                                        background: item.color,
                                                    }}
                                                />
                                            )}
                                            <span className="truncate">
                                                {item.overlap
                                                    ? `dont ${item.label.toLowerCase()}`
                                                    : item.label}
                                            </span>
                                        </span>
                                    </td>
                                    <td className="px-2 py-2.5 text-right font-medium text-gray-900 tabular-nums">
                                        {item.display}
                                    </td>
                                    <td className="pr-3 text-right">
                                        {item.href && (
                                            <a
                                                href={item.href}
                                                aria-label={`Ouvrir : ${item.label}`}
                                                className="inline-flex size-7 items-center justify-center rounded-brand text-muted hover:bg-soft hover:text-primary"
                                            >
                                                <ChevronRight
                                                    {...ICON}
                                                    className="size-4"
                                                />
                                            </a>
                                        )}
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                        <tfoot>
                            <tr className="border-t bg-[#F8F8F8] font-medium text-gray-900">
                                <td className="px-4 py-2.5">Total</td>
                                <td className="px-2 py-2.5 text-right tabular-nums">
                                    {chart.center ?? nombre.format(sum)}
                                </td>
                                <td />
                            </tr>
                        </tfoot>
                    </table>
                </div>
            </div>
            {chart.period && (
                <p className="mt-3 text-xs text-muted">{chart.period}</p>
            )}
        </>
    );
}

/** Chiffre clé affiché au-dessus des barres et des courbes. */
function Headline({ chart }: { chart: ModuleChart }) {
    if (!chart.center) {
        return null;
    }

    return (
        <p className="mb-3 flex items-baseline gap-2 text-sm text-muted">
            <strong className="text-2xl leading-7 font-bold text-gray-900">
                {chart.center}
            </strong>
            {chart.caption}
        </p>
    );
}

/** Courbe sur la période choisie (modèle « Évolution des nouvelles demandes »). */
function TrendChart({ chart }: { chart: ModuleChart }) {
    const data = chart.items.map((item) => ({
        label: item.label,
        valeur: item.value,
    }));
    const config = {
        valeur: {
            label: "Nombre",
            color: chart.items[0]?.color ?? COLORS.secondary,
        },
    } satisfies ChartConfig;
    // Identifiant unique du dégradé : plusieurs courbes coexistent sur la page.
    const gradient = `trend-${useId().replace(/:/g, "")}`;

    return (
        <>
            <Headline chart={chart} />
            <FillHeight minHeight={chart.center ? 200 : 240}>
                <ChartContainer
                    config={config}
                    className="aspect-auto h-full w-full"
                >
                    <AreaChart
                        data={data}
                        margin={{ left: 0, right: 8, top: 8 }}
                    >
                        <defs>
                            <linearGradient
                                id={gradient}
                                x1="0"
                                y1="0"
                                x2="0"
                                y2="1"
                            >
                                <stop
                                    offset="0%"
                                    stopColor="var(--color-valeur)"
                                    stopOpacity={0.35}
                                />
                                <stop
                                    offset="100%"
                                    stopColor="var(--color-valeur)"
                                    stopOpacity={0}
                                />
                            </linearGradient>
                        </defs>
                        <CartesianGrid vertical={false} strokeDasharray="4 4" />
                        <XAxis
                            dataKey="label"
                            tickLine={false}
                            axisLine={false}
                            tickMargin={8}
                            minTickGap={8}
                        />
                        <YAxis
                            allowDecimals={false}
                            tickLine={false}
                            axisLine={false}
                            width={32}
                        />
                        <ChartTooltip
                            content={<ChartTooltipContent indicator="dot" />}
                        />
                        <Area
                            type="monotone"
                            dataKey="valeur"
                            stroke="var(--color-valeur)"
                            strokeWidth={2}
                            fill={`url(#${gradient})`}
                            dot={{ r: 3, fill: "var(--color-valeur)" }}
                        />
                    </AreaChart>
                </ChartContainer>
            </FillHeight>
        </>
    );
}
