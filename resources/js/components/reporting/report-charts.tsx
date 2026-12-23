import { BarChart3, CircleCheck, CircleX, Hourglass, type LucideIcon } from 'lucide-react';
import { Area, AreaChart, Bar, BarChart, CartesianGrid, Cell, LabelList, Pie, PieChart, XAxis, YAxis } from 'recharts';
import { ICON } from '@/components/layout/app-sidebar';
import { ChartContainer, ChartLegend, ChartLegendContent, ChartTooltip, ChartTooltipContent, type ChartConfig } from '@/components/ui/chart';
import { cn } from '@/lib/utils';

export type ReportTable = {
    /**
     * `breakdown` : anneau et tableau (modèle « Campagnes & admission » du tableau de bord), sur une grille de deux colonnes.
     * `pipeline` : états d'un parcours, lignes [libellé, nombre, étape] (`instruction`, `retenus`, `ecartes`).
     * `stacked` : barres empilées, lignes [catégorie, série 1, série 2, série 3] (par défaut hommes, femmes, non renseigné ;
     * séries nommées par les en-têtes, en F CFA si l'en-tête le précise).
     * `timeline` : rythme dans le temps, lignes [`aaaa-mm-jj` ou `aaaa-mm`, nombre], périodes vides comprises.
     */
    kind?: 'pie' | 'distribution' | 'breakdown' | 'monthly' | 'comparison' | 'detail' | 'pipeline' | 'stacked' | 'timeline';
    title: string;
    headers: string[];
    rows: (string | number)[][];
    /** Couleurs des parts (`breakdown`) ou des séries (`stacked`), dans l'ordre ; à défaut, la palette ou les genres. */
    colors?: string[];
};

/** Montants en F CFA (d'après l'en-tête) : abrégés là où la place manque (« 1,2 M »). */
const enMontant = (header?: string) => Boolean(header?.includes('F CFA'));

/**
 * Palette catégorielle de la charte, dans un ordre fixe (jamais recyclé) :
 * vert, orange, bleu, vert clair, prune, rouge brique. Validée (bande de luminance, daltonisme ΔE ≥ 13) ;
 * l’orange et le vert clair ont un contraste < 3:1, d’où les valeurs toujours affichées en légende et la vue tableau.
 */
export const SERIES = ['#006400', '#E39A00', '#2F6DB5', '#6FA332', '#9C3D74', '#D9480F'];
const OTHER = '#A3A8AE';

export const nombre = new Intl.NumberFormat('fr-FR', { maximumFractionDigits: 1 });
const compact = new Intl.NumberFormat('fr-FR', { notation: 'compact', maximumFractionDigits: 1 });
const moisCourt = new Intl.DateTimeFormat('fr-FR', { month: 'short', year: '2-digit' });
const moisLong = new Intl.DateTimeFormat('fr-FR', { month: 'long', year: 'numeric' });

/** Codes techniques (`en_attente`, `hors_service`) → libellé lisible (« En attente »). */
export function libelle(value: string | number): string {
    const text = String(value).replace(/_/g, ' ').trim();
    return text.charAt(0).toUpperCase() + text.slice(1);
}

const jourCourt = new Intl.DateTimeFormat('fr-FR', { day: 'numeric', month: 'short' });
const jourLong = new Intl.DateTimeFormat('fr-FR', { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' });
const jourSemaine = new Intl.DateTimeFormat('fr-FR', { day: 'numeric', month: 'short', year: 'numeric' });

/** `aaaa-mm-jj` (ou `aaaa-mm`) → date locale, ou null si le format est inattendu. */
function jour(value: string): Date | null {
    const match = /^(\d{4})-(\d{2})-(\d{2})$/.exec(value);
    return match ? new Date(Number(match[1]), Number(match[2]) - 1, Number(match[3])) : mois(value);
}

/**
 * Étapes du parcours d'un dossier. Couleurs d'état (validées : daltonisme ΔE ≥ 8), toujours accompagnées d'une icône et
 * d'un libellé : orange en instruction, vert retenus, rouge écartés.
 */
type Etape = 'instruction' | 'retenus' | 'ecartes';
const ETAPES: Record<Etape, { label: string; color: string; icon: LucideIcon }> = {
    instruction: { label: 'En instruction', color: '#E39A00', icon: Hourglass },
    retenus: { label: 'Retenus', color: '#006400', icon: CircleCheck },
    ecartes: { label: 'Écartés', color: '#E5484D', icon: CircleX },
};

/** Genres des barres empilées : mêmes teintes que les cartes « Hommes et femmes » (orange foncé, lisible sur blanc). */
const GENRES = [
    { key: 'hommes', color: '#006400' },
    { key: 'femmes', color: '#E39A00' },
    { key: 'non_renseigne', color: OTHER },
] as const;

/** `aaaa-mm` → date du 1er du mois, ou null si le format est inattendu. */
function mois(value: string): Date | null {
    const match = /^(\d{4})-(\d{2})$/.exec(value);
    return match ? new Date(Number(match[1]), Number(match[2]) - 1, 1) : null;
}

const cellule = (value: string | number, index: number, kind?: ReportTable['kind']) => {
    if (typeof value === 'number') return nombre.format(value);
    if (kind === 'pipeline' && index === 2) return ETAPES[value as Etape]?.label ?? value;
    if (kind === 'timeline' && index === 0) {
        const date = jour(value);
        return date ? jourLong.format(date) : value;
    }
    if (kind === 'monthly' && index === 0) {
        const date = mois(value);
        return date ? libelle(moisLong.format(date)) : value;
    }
    return (kind === 'distribution' || kind === 'breakdown') && index === 0 ? libelle(value) : value;
};

/**
 * Carte d’un graphique, sans bascule vers une vue tableau (retirée à la demande du CROU).
 * Les tableaux `detail` restent des tableaux ; à l’impression, les valeurs exactes accompagnent le graphique.
 */
export function ReportChartCard({ table, className }: { table: ReportTable; className?: string }) {
    const vide = table.rows.length === 0;

    return (
        <section className={cn('flex min-w-0 flex-col rounded-md border bg-white p-4', className)}>
            <header className="mb-3 flex items-center justify-between gap-3">
                <h4 className="text-sm font-semibold text-gray-900">{table.title}</h4>
            </header>
            {vide ? (
                <div className="flex flex-1 flex-col items-center justify-center gap-2 rounded-brand bg-surface py-10 text-sm text-muted">
                    <BarChart3 {...ICON} />
                    Aucune donnée disponible.
                </div>
            ) : table.kind === 'detail' ? (
                <DataTable table={table} />
            ) : table.kind === 'breakdown' ? (
                // Le tableau accompagne déjà l’anneau, y compris à l’impression.
                <BreakdownChart table={table} />
            ) : (
                <>
                    <Chart table={table} />
                    {/* À l’impression, les valeurs exactes accompagnent le graphique. */}
                    <div className="hidden print:block">
                        <DataTable table={table} />
                    </div>
                </>
            )}
        </section>
    );
}

function DataTable({ table }: { table: ReportTable }) {
    return (
        <div className="overflow-x-auto">
            <table className="w-full text-sm">
                <thead>
                    <tr className="border-b text-left text-xs text-muted">
                        {table.headers.map((header, index) => (
                            <th key={header} scope="col" className={cn('px-2 py-2 font-medium', index > 0 && 'text-right')}>
                                {header}
                            </th>
                        ))}
                    </tr>
                </thead>
                <tbody>
                    {table.rows.map((row, rowIndex) => (
                        <tr key={rowIndex} className="border-b last:border-0 hover:bg-surface">
                            {row.map((cell, index) => (
                                <td key={index} className={cn('px-2 py-2', index > 0 ? 'text-right tabular-nums text-gray-900' : 'text-gray-700')}>
                                    {cellule(cell, index, table.kind)}
                                </td>
                            ))}
                        </tr>
                    ))}
                </tbody>
            </table>
        </div>
    );
}

function Chart({ table }: { table: ReportTable }) {
    if (table.kind === 'pie') return <DonutChart table={table} />;
    if (table.kind === 'monthly') return <MonthlyChart table={table} />;
    if (table.kind === 'comparison') return <ComparisonChart table={table} />;
    if (table.kind === 'pipeline') return <PipelineChart table={table} />;
    if (table.kind === 'stacked') return <StackedChart table={table} />;
    if (table.kind === 'timeline') return <TimelineChart table={table} />;
    return table.rows.length <= SERIES.length ? <DonutChart table={table} /> : <RankingChart table={table} />;
}

/** Évolution mensuelle : aire pour une tendance (≥ 3 mois), barres sinon. Une seule série, sans légende. */
function MonthlyChart({ table }: { table: ReportTable }) {
    const montant = table.headers[1]?.includes('F CFA');
    const config = { total: { label: montant ? 'Montant (F CFA)' : 'Nombre', color: SERIES[0] } } satisfies ChartConfig;
    const data = table.rows.map(([month, total]) => {
        const date = mois(String(month));
        return {
            mois: date ? libelle(moisCourt.format(date)) : String(month),
            detail: date ? libelle(moisLong.format(date)) : String(month),
            total: Number(total),
        };
    });
    const axes = (
        <>
            <CartesianGrid vertical={false} strokeDasharray="3 3" />
            <XAxis dataKey="mois" tickLine={false} axisLine={false} tickMargin={8} minTickGap={16} />
            <YAxis tickLine={false} axisLine={false} width={44} allowDecimals={false} tickFormatter={(value: number) => compact.format(value)} />
            <ChartTooltip cursor={data.length >= 3} content={<ChartTooltipContent indicator="line" labelFormatter={(_, payload) => payload?.[0]?.payload?.detail} />} />
        </>
    );

    return (
        <ChartContainer config={config} className="aspect-auto h-64 w-full">
            {data.length >= 3 ? (
                <AreaChart data={data} margin={{ left: 0, right: 8, top: 8 }}>
                    <defs>
                        <linearGradient id={`fill-${table.title.replace(/\W/g, '')}`} x1="0" y1="0" x2="0" y2="1">
                            <stop offset="0%" stopColor="var(--color-total)" stopOpacity={0.35} />
                            <stop offset="100%" stopColor="var(--color-total)" stopOpacity={0.02} />
                        </linearGradient>
                    </defs>
                    {axes}
                    <Area
                        type="monotone"
                        dataKey="total"
                        stroke="var(--color-total)"
                        strokeWidth={2}
                        fill={`url(#fill-${table.title.replace(/\W/g, '')})`}
                        dot={{ r: 3, strokeWidth: 2, fill: '#fff' }}
                        activeDot={{ r: 5 }}
                    />
                </AreaChart>
            ) : (
                <BarChart data={data} margin={{ left: 0, right: 8, top: 20 }}>
                    {axes}
                    <Bar dataKey="total" fill="var(--color-total)" radius={[4, 4, 0, 0]} maxBarSize={56}>
                        <LabelList dataKey="total" position="top" className="fill-gray-700 text-xs" formatter={(value) => compact.format(Number(value))} />
                    </Bar>
                </BarChart>
            )}
        </ChartContainer>
    );
}

/** Répartition en anneau (≤ 6 parts) avec total au centre et légende chiffrée. */
function DonutChart({ table }: { table: ReportTable }) {
    const total = table.rows.reduce((sum, row) => sum + Number(row[1]), 0);
    const data = table.rows.map(([name, value], index) => ({ name: libelle(name), value: Number(value), fill: SERIES[index] ?? `hsl(${(index * 137.508) % 360} 60% 44%)` }));

    return (
        <div className="flex flex-1 flex-col items-center gap-4 sm:flex-row">
            {/* Recharts 3 n’affiche plus les <Label> enfants de <Pie> : le total central est superposé en HTML. */}
            <div className="relative aspect-square w-44 shrink-0">
                <ChartContainer config={{}} className="aspect-square h-full">
                    <PieChart>
                        <ChartTooltip content={<ChartTooltipContent hideLabel nameKey="name" />} />
                        <Pie data={data} dataKey="value" nameKey="name" innerRadius={table.kind === 'pie' ? 0 : '66%'} outerRadius="96%" paddingAngle={data.length > 1 ? 2 : 0} cornerRadius={4} stroke="#fff" strokeWidth={2}>
                            {data.map((entry) => (
                                <Cell key={entry.name} fill={entry.fill} />
                            ))}
                        </Pie>
                    </PieChart>
                </ChartContainer>
                {table.kind !== 'pie' && <div className="pointer-events-none absolute inset-0 flex flex-col items-center justify-center text-center">
                    <strong className="text-xl leading-6 font-bold text-gray-900 tabular-nums">{nombre.format(total)}</strong>
                    <small className="text-xs text-muted">au total</small>
                </div>}
            </div>
            <ul className="w-full min-w-0 flex-1 space-y-2 text-sm">
                {data.map((entry) => (
                    <li key={entry.name} className="flex items-center gap-2">
                        <span className="size-2.5 shrink-0 rounded-sm" style={{ background: entry.fill }} />
                        <span className="min-w-0 flex-1 truncate text-gray-700" title={entry.name}>
                            {entry.name}
                        </span>
                        <strong className="text-gray-900 tabular-nums">{nombre.format(entry.value)}</strong>
                        <span className="w-12 text-right text-xs text-muted tabular-nums">{total ? `${nombre.format((100 * entry.value) / total)} %` : '—'}</span>
                    </li>
                ))}
            </ul>
        </div>
    );
}

/**
 * Anneau et tableau côte à côte (modèle de la carte « Campagnes & admission » du tableau de bord) : l’anneau répartit
 * le total (parts séparées, total au centre), le tableau donne le nombre et la part de chaque catégorie, puis le total.
 * Au-delà de six catégories, les suivantes prennent le gris « autres » dans l’anneau.
 */
function BreakdownChart({ table }: { table: ReportTable }) {
    const rows = table.rows.map(([name, value], index) => ({ name: libelle(name), value: Number(value), fill: table.colors?.[index] ?? SERIES[index] ?? OTHER }));
    const total = rows.reduce((sum, row) => sum + row.value, 0);
    const montant = enMontant(table.headers[1]);
    const filled = rows.filter((row) => row.value > 0);
    const data = filled.length > 0 ? filled : [{ name: 'Aucune donnée', value: 1, fill: '#E5E7EB' }];
    const part = (value: number) => (total ? `${nombre.format((100 * value) / total)} %` : '—');

    return (
        // Requête de conteneur : anneau au-dessus du tableau quand la carte est étroite (grille de deux colonnes).
        <div className="@container flex-1">
            <div className="grid gap-3 @lg:grid-cols-[minmax(0,2fr)_minmax(0,3fr)]">
                <div className="flex items-center justify-center rounded-md border p-4">
                    <div className="relative aspect-square w-full max-w-56">
                        <ChartContainer config={{}} className="aspect-square h-full w-full">
                            <PieChart>
                                <ChartTooltip content={<ChartTooltipContent hideLabel nameKey="name" />} />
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
                                        <Cell key={entry.name} fill={entry.fill} />
                                    ))}
                                </Pie>
                            </PieChart>
                        </ChartContainer>
                        <div className="pointer-events-none absolute inset-0 flex flex-col items-center justify-center text-center">
                            <strong className="text-3xl leading-9 font-bold text-gray-900 tabular-nums">{montant ? compact.format(total) : nombre.format(total)}</strong>
                            <small className="text-xs text-muted">{montant ? 'F CFA' : (table.headers[1] ?? 'total').toLowerCase()}</small>
                        </div>
                    </div>
                </div>

                <div className="min-w-0 overflow-x-auto rounded-md border">
                    <table className="w-full text-sm">
                        <thead>
                            <tr className="border-b text-left text-xs text-muted">
                                <th scope="col" className="px-4 py-2.5 font-normal">
                                    {table.headers[0]}
                                </th>
                                <th scope="col" className="px-2 py-2.5 text-right font-normal">
                                    {table.headers[1] ?? 'Nombre'}
                                </th>
                                <th scope="col" className="px-4 py-2.5 text-right font-normal">
                                    Part
                                </th>
                            </tr>
                        </thead>
                        <tbody>
                            {rows.map((row) => (
                                <tr key={row.name} className="border-b last:border-b-0 hover:bg-[#F8F8F8]">
                                    <td className="px-4 py-2.5">
                                        <span className="flex min-w-0 items-center gap-2">
                                            <span className="size-2.5 shrink-0 rounded-full" style={{ background: row.fill }} />
                                            <span className="truncate" title={row.name}>
                                                {row.name}
                                            </span>
                                        </span>
                                    </td>
                                    <td className="px-2 py-2.5 text-right font-medium text-gray-900 tabular-nums">{nombre.format(row.value)}</td>
                                    <td className="px-4 py-2.5 text-right text-muted tabular-nums">{part(row.value)}</td>
                                </tr>
                            ))}
                        </tbody>
                        <tfoot>
                            <tr className="border-t bg-[#F8F8F8] font-medium text-gray-900">
                                <td className="px-4 py-2.5">Total</td>
                                <td className="px-2 py-2.5 text-right tabular-nums">{nombre.format(total)}</td>
                                <td className="px-4 py-2.5 text-right tabular-nums">{total ? '100 %' : '—'}</td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            </div>
        </div>
    );
}

/** Répartition longue : barres horizontales classées, les plus petites regroupées dans « Autres ». */
function RankingChart({ table }: { table: ReportTable }) {
    const max = 8;
    const rows = table.rows.map(([name, value]) => ({ name: libelle(name), value: Number(value), fill: SERIES[0] }));
    const data = rows.length > max ? [...rows.slice(0, max - 1), { name: 'Autres', value: rows.slice(max - 1).reduce((sum, row) => sum + row.value, 0), fill: OTHER }] : rows;
    const config = { value: { label: 'Nombre', color: SERIES[0] } } satisfies ChartConfig;

    return (
        <ChartContainer config={config} className="aspect-auto w-full" style={{ height: Math.max(160, data.length * 36 + 16) }}>
            <BarChart data={data} layout="vertical" margin={{ left: 0, right: 40, top: 0, bottom: 0 }} barCategoryGap={6}>
                <XAxis type="number" hide />
                <YAxis type="category" dataKey="name" tickLine={false} axisLine={false} width={132} tickFormatter={(value: string) => (value.length > 18 ? `${value.slice(0, 17)}…` : value)} />
                <ChartTooltip cursor={{ fill: 'var(--color-soft, #EBF8DE)' }} content={<ChartTooltipContent hideIndicator />} />
                <Bar dataKey="value" radius={[0, 4, 4, 0]} maxBarSize={22}>
                    {data.map((entry) => (
                        <Cell key={entry.name} fill={entry.fill} />
                    ))}
                    <LabelList dataKey="value" position="right" className="fill-gray-700 text-xs" formatter={(value) => nombre.format(Number(value))} />
                </Bar>
            </BarChart>
        </ChartContainer>
    );
}

/** Comparatif des cités : capacité et places libres côte à côte (même unité, un seul axe). */
function ComparisonChart({ table }: { table: ReportTable }) {
    const config = {
        capacite: { label: table.headers[2] ?? 'Capacité', color: SERIES[0] },
        libres: { label: table.headers[3] ?? 'Places libres', color: SERIES[1] },
    } satisfies ChartConfig;
    const data = table.rows.map(([name, , capacite, libres]) => ({ name: String(name), capacite: Number(capacite), libres: Number(libres) }));

    return (
        <ChartContainer config={config} className="aspect-auto h-64 w-full">
            <BarChart data={data} margin={{ left: 0, right: 8, top: 8 }} barGap={2}>
                <CartesianGrid vertical={false} strokeDasharray="3 3" />
                <XAxis dataKey="name" tickLine={false} axisLine={false} tickMargin={8} interval={0} tickFormatter={(value: string) => (value.length > 14 ? `${value.slice(0, 13)}…` : value)} />
                <YAxis tickLine={false} axisLine={false} width={40} allowDecimals={false} />
                <ChartTooltip cursor={{ fill: '#F8F8F8' }} content={<ChartTooltipContent indicator="dot" />} />
                <ChartLegend content={<ChartLegendContent />} />
                <Bar dataKey="capacite" fill="var(--color-capacite)" radius={[4, 4, 0, 0]} maxBarSize={36} />
                <Bar dataKey="libres" fill="var(--color-libres)" radius={[4, 4, 0, 0]} maxBarSize={36} />
            </BarChart>
        </ChartContainer>
    );
}

/**
 * Parcours des dossiers : barre de synthèse des trois étapes (part de chacune), puis les états de chaque étape en barres
 * horizontales dans l'ordre du parcours, à la même échelle (le plus grand état fait toute la largeur).
 */
function PipelineChart({ table }: { table: ReportTable }) {
    const rows = table.rows.map(([name, value, etape]) => ({ name: String(name), value: Number(value), etape: (String(etape) in ETAPES ? etape : 'instruction') as Etape }));
    const total = rows.reduce((sum, row) => sum + row.value, 0);
    const max = Math.max(1, ...rows.map((row) => row.value));
    const part = (value: number) => (total ? `${nombre.format(Math.round((1000 * value) / total) / 10)} %` : '—');
    const etapes = (Object.keys(ETAPES) as Etape[])
        .map((etape) => ({ etape, ...ETAPES[etape], rows: rows.filter((row) => row.etape === etape) }))
        .map((groupe) => ({ ...groupe, total: groupe.rows.reduce((sum, row) => sum + row.value, 0) }))
        .filter((groupe) => groupe.rows.length > 0);

    return (
        <div className="flex flex-1 flex-col gap-4">
            <div>
                <div className="flex h-3 w-full gap-0.5 overflow-hidden rounded-[4px] bg-[#F8F8F8]" role="img" aria-label={etapes.map((g) => `${g.label} : ${g.total}`).join(', ')}>
                    {etapes.map((groupe) => (
                        <span key={groupe.etape} className="h-full" style={{ width: `${(100 * groupe.total) / Math.max(1, total)}%`, background: groupe.color }} title={`${groupe.label} : ${nombre.format(groupe.total)} (${part(groupe.total)})`} />
                    ))}
                </div>
                <div className="mt-2 flex flex-wrap gap-x-4 gap-y-1 text-xs text-muted">
                    <span>
                        <strong className="text-gray-900 tabular-nums">{nombre.format(total)}</strong> dossiers
                    </span>
                    {etapes.map((groupe) => (
                        <span key={groupe.etape} className="flex items-center gap-1.5">
                            <span className="size-2.5 rounded-sm" style={{ background: groupe.color }} />
                            {groupe.label} <strong className="text-gray-900 tabular-nums">{nombre.format(groupe.total)}</strong> · {part(groupe.total)}
                        </span>
                    ))}
                </div>
            </div>
            {etapes.map(({ etape, label, color, icon: Icone, rows: lignes }) => (
                <div key={etape} className="space-y-1">
                    <p className="flex items-center gap-1.5 text-xs font-medium text-gray-700">
                        <Icone size={16} strokeWidth={1.25} style={{ color }} aria-hidden />
                        {label}
                    </p>
                    <ul className="space-y-0.5">
                        {lignes.map((row) => (
                            <li key={row.name} className="grid grid-cols-[minmax(0,9rem)_minmax(0,1fr)_auto] items-center gap-3 rounded-[4px] px-1 py-1 text-sm hover:bg-[#F8F8F8]" title={`${row.name} : ${nombre.format(row.value)} dossier${row.value > 1 ? 's' : ''} (${part(row.value)})`}>
                                <span className="truncate text-gray-700">{row.name}</span>
                                <span className="h-2.5 rounded-[4px] bg-[#F8F8F8]">
                                    <span className="block h-full rounded-[4px]" style={{ width: `${Math.max(2, (100 * row.value) / max)}%`, background: color }} />
                                </span>
                                <span className="w-20 text-right tabular-nums">
                                    <strong className="font-medium text-gray-900">{nombre.format(row.value)}</strong> <span className="text-xs text-muted">{part(row.value)}</span>
                                </span>
                            </li>
                        ))}
                    </ul>
                </div>
            ))}
        </div>
    );
}

/**
 * Barres horizontales empilées (catégories dans l'ordre du serveur), total au bout de chaque barre. Séries : les en-têtes
 * 2 à 4, avec les couleurs du serveur (`colors`) ou, à défaut, celles des genres ; une série toujours vide est omise.
 */
function StackedChart({ table }: { table: ReportTable }) {
    const montant = enMontant(table.headers[1]);
    const format = (value: number) => (montant ? compact.format(value) : nombre.format(value));
    const series = GENRES.map((genre, index) => ({
        key: genre.key,
        index: index + 1,
        // « Recouvré (F CFA) » → « Recouvré » : l'unité est donnée par les valeurs.
        label: (table.headers[index + 1] ?? genre.key).replace(/\s*\(F CFA\)$/, ''),
        color: table.colors?.[index] ?? genre.color,
    })).filter((serie) => table.headers[serie.index] !== undefined && table.rows.some((row) => Number(row[serie.index] ?? 0) > 0));
    const config = Object.fromEntries(series.map((serie) => [serie.key, { label: serie.label, color: serie.color }])) satisfies ChartConfig;
    const data = table.rows.map((row) => ({
        name: libelle(row[0]),
        ...Object.fromEntries(series.map((serie) => [serie.key, Number(row[serie.index] ?? 0)])),
        total: series.reduce((sum, serie) => sum + Number(row[serie.index] ?? 0), 0),
    }));
    const derniere = series.at(-1)?.key;

    return (
        <ChartContainer config={config} className="aspect-auto w-full" style={{ height: Math.max(180, data.length * 40 + 48) }}>
            <BarChart data={data} layout="vertical" margin={{ left: 0, right: montant ? 52 : 40, top: 0, bottom: 0 }} barCategoryGap={8}>
                <CartesianGrid horizontal={false} strokeDasharray="3 3" />
                <XAxis type="number" tickLine={false} axisLine={false} allowDecimals={false} tickFormatter={(value: number) => compact.format(value)} />
                <YAxis type="category" dataKey="name" tickLine={false} axisLine={false} width={120} tickFormatter={(value: string) => (value.length > 16 ? `${value.slice(0, 15)}…` : value)} />
                <ChartTooltip cursor={{ fill: '#F8F8F8' }} content={<ChartTooltipContent indicator="dot" />} />
                {series.length > 1 && <ChartLegend content={<ChartLegendContent />} />}
                {series.map((serie) => (
                    <Bar key={serie.key} dataKey={serie.key} stackId="pile" fill={`var(--color-${serie.key})`} stroke="#fff" strokeWidth={1} radius={serie.key === derniere ? [0, 4, 4, 0] : 0} maxBarSize={22}>
                        {serie.key === derniere && <LabelList dataKey="total" position="right" className="fill-gray-700 text-xs" formatter={(value) => format(Number(value))} />}
                    </Bar>
                ))}
            </BarChart>
        </ChartContainer>
    );
}

/** Rythme des dépôts ou des entrées (jour, semaine ou mois selon l'étendue) : barres, avec le total et le pic en tête. */
function TimelineChart({ table }: { table: ReportTable }) {
    const pas = table.headers[0] === 'Mois' ? 'mois' : table.headers[0] === 'Jour' ? 'jour' : 'semaine';
    const config = { total: { label: table.headers[1] ?? 'Nombre', color: SERIES[0] } } satisfies ChartConfig;
    const data = table.rows.map(([periode, total]) => {
        const date = jour(String(periode));
        const court = date ? (pas === 'mois' ? libelle(moisCourt.format(date)) : jourCourt.format(date)) : String(periode);
        const long = date ? (pas === 'mois' ? libelle(moisLong.format(date)) : pas === 'jour' ? libelle(jourLong.format(date)) : `Semaine du ${jourSemaine.format(date)}`) : String(periode);
        return { periode: court, detail: long, total: Number(total) };
    });
    const total = data.reduce((sum, row) => sum + row.total, 0);
    const pic = data.reduce((best, row) => (row.total > best.total ? row : best), data[0]);

    return (
        <div className="flex flex-1 flex-col gap-2">
            <p className="text-xs text-muted">
                {/* Unité : 2e en-tête du serveur (« Dépôts », « Entrées »). */}
                <strong className="text-gray-900 tabular-nums">{nombre.format(total)}</strong> {(table.headers[1] ?? 'éléments').toLowerCase()}
                {pic && pic.total > 0 && (
                    <>
                        {' '}
                        · pic : <strong className="font-medium text-gray-900">{pic.detail}</strong> ({nombre.format(pic.total)})
                    </>
                )}
            </p>
            <ChartContainer config={config} className="aspect-auto h-60 w-full">
                <BarChart data={data} margin={{ left: 0, right: 8, top: 8 }} barCategoryGap={data.length > 20 ? 1 : 4}>
                    <CartesianGrid vertical={false} strokeDasharray="3 3" />
                    <XAxis dataKey="periode" tickLine={false} axisLine={false} tickMargin={8} minTickGap={12} />
                    <YAxis tickLine={false} axisLine={false} width={36} allowDecimals={false} tickFormatter={(value: number) => compact.format(value)} />
                    <ChartTooltip cursor={{ fill: '#F8F8F8' }} content={<ChartTooltipContent hideIndicator labelFormatter={(_, payload) => payload?.[0]?.payload?.detail} />} />
                    <Bar dataKey="total" fill="var(--color-total)" radius={[4, 4, 0, 0]} maxBarSize={32} />
                </BarChart>
            </ChartContainer>
        </div>
    );
}
