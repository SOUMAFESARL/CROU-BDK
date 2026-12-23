import { useMemo, useState, type ReactNode } from 'react';
import { Area, AreaChart, CartesianGrid, XAxis, YAxis } from 'recharts';
import { libelle } from '@/components/reporting/report-charts';
import { ChartContainer, ChartLegend, ChartLegendContent, ChartTooltip, ChartTooltipContent, type ChartConfig } from '@/components/ui/chart';
import { cn } from '@/lib/utils';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';

/** Montants ou quantités d'un jour : [`aaaa-mm-jj`, série 1, série 2…]. */
export type LigneJour = [string, ...number[]];
export type SerieAire = { nom: string; couleur: string };

const PERIODES = [
    { value: 'mois', label: 'Par mois' },
    { value: '90', label: '3 derniers mois' },
    { value: '30', label: '30 derniers jours' },
    { value: '7', label: '7 derniers jours' },
] as const;

const compact = new Intl.NumberFormat('fr-FR', { notation: 'compact', maximumFractionDigits: 1 });
const moisCourt = new Intl.DateTimeFormat('fr-FR', { month: 'short', year: '2-digit' });
const moisLong = new Intl.DateTimeFormat('fr-FR', { month: 'long', year: 'numeric' });
const jourCourt = new Intl.DateTimeFormat('fr-FR', { day: 'numeric', month: 'short' });
const jourLong = new Intl.DateTimeFormat('fr-FR', { day: 'numeric', month: 'long', year: 'numeric' });
const deux = (n: number) => String(n).padStart(2, '0');

type Point = { cle: string; court: string; long: string };

/** Mois consécutifs jusqu'à la dernière opération : 6 au moins, 12 au plus. */
export function axeMois(lignes: LigneJour[]): Point[] {
    const rang = (date: string) => Number(date.slice(0, 4)) * 12 + Number(date.slice(5, 7)) - 1;
    const fin = rang(lignes[lignes.length - 1][0]);
    const total = Math.min(12, Math.max(6, fin - rang(lignes[0][0]) + 1));
    return Array.from({ length: total }, (_, index) => {
        const r = fin - total + 1 + index;
        const date = new Date(Math.floor(r / 12), r % 12, 1);
        return { cle: `${date.getFullYear()}-${deux(date.getMonth() + 1)}`, court: libelle(moisCourt.format(date)), long: libelle(moisLong.format(date)) };
    });
}

/** Les `nombreJours` derniers jours, aujourd'hui compris. */
function axeJours(nombreJours: number): Point[] {
    const jour = new Date();
    return Array.from({ length: nombreJours }, (_, index) => {
        const date = new Date(jour.getFullYear(), jour.getMonth(), jour.getDate() - nombreJours + 1 + index);
        return { cle: `${date.getFullYear()}-${deux(date.getMonth() + 1)}-${deux(date.getDate())}`, court: jourCourt.format(date), long: jourLong.format(date) };
    });
}

/**
 * Évolution dans le temps (modèle « Area Chart - Interactive » de shadcn) : par mois, ou par jour sur une période récente.
 * Une période sans opération vaut 0. Légende à partir de deux séries, superposées (non cumulées).
 */
export function AireInteractive({
    titre,
    lignes,
    series,
    resume,
    vide,
    compact: bas = false,
}: {
    /** Suivi de « par mois » ou « par jour ». */
    titre: string;
    /** Dans l'ordre des dates. */
    lignes: LigneJour[];
    series: SerieAire[];
    /** Texte sous le titre, d'après le total de chaque série sur la période. */
    resume: (totaux: number[]) => ReactNode;
    vide: string;
    /** Hauteur réduite, pour rester visible sans défilement. */
    compact?: boolean;
}) {
    const [periode, setPeriode] = useState<string>('mois');
    const nombreSeries = series.length;

    const { data, totaux } = useMemo(() => {
        const totaux = Array.from({ length: nombreSeries }, () => 0);
        if (lignes.length === 0) return { data: [], totaux };
        const parMois = periode === 'mois';
        const data = (parMois ? axeMois(lignes) : axeJours(Number(periode))).map(
            (point) => ({ ...point, ...Object.fromEntries(totaux.map((_, rang) => [`s${rang}`, 0])) }) as Point & Record<string, string | number>,
        );
        const index = new Map(data.map((point) => [point.cle, point]));
        lignes.forEach(([date, ...valeurs]) => {
            const point = index.get(parMois ? date.slice(0, 7) : date);
            if (!point) return;
            valeurs.slice(0, nombreSeries).forEach((valeur, rang) => {
                point[`s${rang}`] = Number(point[`s${rang}`]) + valeur;
                totaux[rang] += valeur;
            });
        });
        return { data, totaux };
    }, [lignes, periode, nombreSeries]);

    const config = Object.fromEntries(series.map((serie, rang) => [`s${rang}`, { label: serie.nom, color: serie.couleur }])) satisfies ChartConfig;

    return (
        <section className="flex min-w-0 flex-1 flex-col gap-3 rounded-brand border bg-white p-4">
            <header className="flex flex-wrap items-center justify-between gap-3">
                <div className="min-w-0">
                    <h2 className="text-sm font-medium text-gray-900">
                        {titre} par {periode === 'mois' ? 'mois' : 'jour'}
                    </h2>
                    <p className="text-xs text-muted">{resume(totaux)}</p>
                </div>
                <Select value={periode} onValueChange={setPeriode}>
                    <SelectTrigger className="h-9 w-44" aria-label="Période du graphique">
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
            </header>
            {totaux.every((total) => total === 0) ? (
                <p className={cn('grid flex-1 place-items-center text-sm text-muted', bas ? 'min-h-44' : 'min-h-56')}>{vide}</p>
            ) : (
                <ChartContainer config={config} className={cn('aspect-auto w-full flex-auto', bas ? 'h-44' : 'h-56')}>
                    <AreaChart data={data} margin={{ left: 0, right: 24, top: 8 }}>
                        <defs>
                            {series.map((serie, rang) => (
                                <linearGradient key={serie.nom} id={`aire-${rang}`} x1="0" y1="0" x2="0" y2="1">
                                    <stop offset="5%" stopColor={`var(--color-s${rang})`} stopOpacity={nombreSeries > 1 ? 0.5 : 0.8} />
                                    <stop offset="95%" stopColor={`var(--color-s${rang})`} stopOpacity={0.1} />
                                </linearGradient>
                            ))}
                        </defs>
                        <CartesianGrid vertical={false} />
                        <XAxis dataKey="court" tickLine={false} axisLine={false} tickMargin={8} minTickGap={24} />
                        <YAxis tickLine={false} axisLine={false} width={48} allowDecimals={false} tickFormatter={(value: number) => compact.format(value)} />
                        <ChartTooltip content={<ChartTooltipContent className="[&_.text-muted-foreground]:mr-3" indicator="dot" labelFormatter={(_, payload) => payload?.[0]?.payload?.long} />} />
                        {/* « monotone » et non « natural » : la courbe ne descend jamais sous 0 entre deux points. */}
                        {series.map((serie, rang) => (
                            <Area key={serie.nom} dataKey={`s${rang}`} type="monotone" stroke={`var(--color-s${rang})`} strokeWidth={2} fill={`url(#aire-${rang})`} isAnimationActive={false} />
                        ))}
                        {nombreSeries > 1 && <ChartLegend content={<ChartLegendContent />} />}
                    </AreaChart>
                </ChartContainer>
            )}
        </section>
    );
}
