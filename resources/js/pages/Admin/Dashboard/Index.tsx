import { router } from "@inertiajs/react";
import {
    AlertTriangle,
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

type Period = "campaign" | "today" | "week" | "month" | "quarter" | "year";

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
    /** Canevas choisi dans le type de période : lundi de la semaine, `2026-12`, `2026-T4` ou `2026`. */
    reference: string;
    /** Canevas proposés, du plus récent (en cours) au plus ancien ; vide pour « Aujourd’hui ». */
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
     * `columns` : colonnes par catégorie ou par mois ; `area` : courbe des six derniers mois.
     */
    kind: "donut" | "bars" | "columns" | "area";
    title: string;
    center: string | null;
    caption: string | null;
    items: { label: string; value: number; display: string; color: string }[];
};

type ModuleRecap = Pick<
    ModuleLink,
    "label" | "icon" | "href" | "color" | "description"
> & {
    key: string;
    chart: ModuleChart | null;
    /** Point d’attention du module (ex. « 3 dossiers à traiter »). */
    attention: string | null;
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
        { preserveScroll: true },
    );
}

const TRIGGER_CLASS =
    "h-10 w-full border-primary bg-white font-semibold text-primary hover:bg-soft focus:ring-0 focus-visible:bg-soft data-[state=open]:bg-soft sm:w-auto [&_svg]:text-primary";

/** Choix de la période : type (aujourd’hui, semaine, mois…) puis canevas précis, avec navigation précédent / suivant. */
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
        <div className="flex w-full flex-col gap-2 sm:w-auto sm:flex-row sm:items-center">
            <Select
                value={period}
                onValueChange={(value) => changerPeriode(value)}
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
    const showTrend = access.admissions || access.finance;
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
                    <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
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

                {(showTrend || access.housing || modules.length > 0) && (
                    <ModulesRecap
                        leading={[
                            ...(access.admissions
                                ? [
                                      {
                                          key: "requests-trend",
                                          node: (
                                              <RequestsTrendChart
                                                  trend={trend}
                                              />
                                          ),
                                      },
                                  ]
                                : []),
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
            label: "Étudiants enregistrés",
            value: nombre.format(stats.students),
        });
    }
    if (access.housing) {
        kpis.push({
            key: "housing",
            label: "Résidents actifs",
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
            className={cn("min-w-0 rounded-md border bg-white p-5", className)}
        >
            <div className="mb-4 flex items-start justify-between gap-4">
                <div>
                    <p className="text-xs font-semibold tracking-wider text-secondary uppercase">
                        {kicker}
                    </p>
                    <h2 className="mt-1 font-semibold text-gray-900">
                        {title}
                    </h2>
                </div>
                {action}
            </div>
            {children}
        </section>
    );
}

function RequestsTrendChart({ trend }: { trend: DashboardProps["trend"] }) {
    const data = trend.labels.map((label, index) => ({
        label,
        demandes: trend.requests[index] ?? 0,
    }));
    const config = {
        demandes: { label: "Nouvelles demandes", color: COLORS.secondary },
    } satisfies ChartConfig;

    return (
        <Panel kicker="Admissions" title="Évolution des nouvelles demandes">
            <ChartContainer config={config} className="aspect-auto h-64 w-full">
                <AreaChart data={data} margin={{ left: 0, right: 8, top: 8 }}>
                    <CartesianGrid vertical={false} strokeDasharray="4 4" />
                    <XAxis
                        dataKey="label"
                        tickLine={false}
                        axisLine={false}
                        tickMargin={8}
                        minTickGap={16}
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
                        dataKey="demandes"
                        stroke="var(--color-demandes)"
                        strokeWidth={2}
                        fill="var(--color-demandes)"
                        fillOpacity={0.15}
                    />
                </AreaChart>
            </ChartContainer>
        </Panel>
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
            <ChartContainer config={config} className="aspect-auto h-64 w-full">
                <BarChart data={data} margin={{ left: 0, right: 8, top: 8 }}>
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
        <div className="relative mx-auto aspect-square h-60">
            <ChartContainer config={config} className="aspect-square h-full">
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
        </div>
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
    "requests-trend",
];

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
    const lastPage = Math.max(1, Math.ceil(cards.length / CARDS_PER_PAGE));
    const current = Math.min(page, lastPage);
    const visible = cards.slice(
        (current - 1) * CARDS_PER_PAGE,
        current * CARDS_PER_PAGE,
    );

    // Un changement de période recharge les modules : retour à la première page.
    useEffect(() => setPage(1), [modules]);

    function goTo(next: number) {
        setPage(next);
        top.current?.scrollIntoView({ behavior: "smooth", block: "start" });
    }

    return (
        <div ref={top} className="flex scroll-mt-40 flex-col gap-4">
            <div className="grid gap-4 lg:grid-cols-2 xl:grid-cols-3">
                {visible.map((card) => (
                    <div key={card.key} className="contents">
                        {card.node}
                    </div>
                ))}
            </div>
            {lastPage > 1 && (
                <CardsPagination
                    page={current}
                    lastPage={lastPage}
                    total={cards.length}
                    onChange={goTo}
                />
            )}
        </div>
    );
}

/** Nombre de cartes du récapitulatif affichées par page. */
const CARDS_PER_PAGE = 6;

/** Pagination locale des cartes : « Précédent », numéros de page, « Suivant ». */
function CardsPagination({
    page,
    lastPage,
    total,
    onChange,
}: {
    page: number;
    lastPage: number;
    total: number;
    onChange: (page: number) => void;
}) {
    const first = (page - 1) * CARDS_PER_PAGE + 1;
    const last = Math.min(page * CARDS_PER_PAGE, total);
    const base =
        "inline-flex h-9 min-w-9 items-center justify-center gap-1 rounded-brand border px-2.5 text-sm font-medium transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-secondary disabled:cursor-not-allowed disabled:text-gray-400 disabled:hover:bg-transparent";
    const idle =
        "border-transparent text-muted hover:bg-soft hover:text-primary";

    return (
        <nav
            aria-label="Pagination des cartes"
            className="flex flex-col items-center justify-between gap-2 rounded-md border bg-white px-4 py-3 text-sm text-muted sm:flex-row"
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

function ModuleChartPanel({ module }: { module: ModuleRecap }) {
    const chart = module.chart;

    return (
        <Panel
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
            {module.attention && (
                <p className="-mt-2 mb-3 flex items-center gap-1.5 text-xs font-medium text-[#6B3F00]">
                    <AlertTriangle
                        {...ICON}
                        className="size-4 text-[#FAAB04]"
                    />
                    {module.attention}
                </p>
            )}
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
            ) : (
                <BarsChart chart={chart} />
            )}
        </Panel>
    );
}

function EmptyChart({ text }: { text: string }) {
    return (
        <div className="flex h-60 flex-col items-center justify-center gap-2 text-sm text-muted">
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
            <ChartContainer
                config={config}
                className="aspect-auto w-full"
                style={{
                    height: horizontal
                        ? Math.max(240, data.length * 40)
                        : chart.center
                          ? 200
                          : 240,
                }}
            >
                <BarChart
                    data={data}
                    layout={horizontal ? "vertical" : "horizontal"}
                    // À droite, la place du nombre affiché au bout des barres horizontales.
                    margin={{ left: 0, right: horizontal ? 48 : 16, top: 8 }}
                >
                    <CartesianGrid
                        vertical={!horizontal}
                        horizontal={horizontal ? false : true}
                        strokeDasharray="4 4"
                    />
                    {horizontal ? (
                        <>
                            <XAxis type="number" allowDecimals={false} hide />
                            <YAxis
                                type="category"
                                dataKey="label"
                                tickLine={false}
                                axisLine={false}
                                width={140}
                                fontSize={12}
                                tickFormatter={(value: string) =>
                                    value.length > 24
                                        ? `${value.slice(0, 23)}…`
                                        : value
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
                                fontSize={11}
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
                        {horizontal && (
                            <LabelList
                                dataKey="affichage"
                                position="right"
                                offset={8}
                                className="fill-gray-900"
                                fontSize={13}
                                fontWeight={500}
                            />
                        )}
                    </Bar>
                </BarChart>
            </ChartContainer>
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

/** Courbe des six derniers mois (modèle « Évolution des nouvelles demandes »). */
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
            <ChartContainer
                config={config}
                className="aspect-auto w-full"
                style={{ height: chart.center ? 200 : 240 }}
            >
                <AreaChart data={data} margin={{ left: 0, right: 8, top: 8 }}>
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
        </>
    );
}
