import { useMemo, useState, type ReactNode } from 'react';
import { Area, AreaChart, CartesianGrid, XAxis, YAxis } from 'recharts';
import { cleJour, DatesPeriode, datesParDefaut, type Dates } from '@/components/reporting/dates-periode';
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
    { value: 'dates', label: 'Période personnalisée' },
] as const;

const compact = new Intl.NumberFormat('fr-FR', { notation: 'compact', maximumFractionDigits: 1 });
const moisCourt = new Intl.DateTimeFormat('fr-FR', { month: 'short', year: '2-digit' });
const moisLong = new Intl.DateTimeFormat('fr-FR', { month: 'long', year: 'numeric' });
const jourCourt = new Intl.DateTimeFormat('fr-FR', { day: 'numeric', month: 'short' });
const jourLong = new Intl.DateTimeFormat('fr-FR', { day: 'numeric', month: 'long', year: 'numeric' });

type Point = { cle: string; court: string; long: string };

/** Au-delà, une période personnalisée s'affiche par mois. */
const JOURS_MAX = 92;

const jourLocal = (cle: string) => new Date(Number(cle.slice(0, 4)), Number(cle.slice(5, 7)) - 1, Number(cle.slice(8, 10)));
const pointMois = (date: Date): Point => ({ cle: cleJour(date).slice(0, 7), court: libelle(moisCourt.format(date)), long: libelle(moisLong.format(date)) });
const pointJour = (date: Date): Point => ({ cle: cleJour(date), court: jourCourt.format(date), long: jourLong.format(date) });

/** Mois consécutifs jusqu'à la dernière opération : 6 au moins, 12 au plus. */
export function axeMois(lignes: LigneJour[]): Point[] {
    const rang = (date: string) => Number(date.slice(0, 4)) * 12 + Number(date.slice(5, 7)) - 1;
    const fin = rang(lignes[lignes.length - 1][0]);
    const total = Math.min(12, Math.max(6, fin - rang(lignes[0][0]) + 1));
    return Array.from({ length: total }, (_, index) => {
        const r = fin - total + 1 + index;
        return pointMois(new Date(Math.floor(r / 12), r % 12, 1));
    });
}

/** Les `nombreJours` derniers jours, aujourd'hui compris. */
function axeJours(nombreJours: number): Point[] {
    const jour = new Date();
    return Array.from({ length: nombreJours }, (_, index) => pointJour(new Date(jour.getFullYear(), jour.getMonth(), jour.getDate() - nombreJours + 1 + index)));
}

/** Nombre de jours de la période, bornes comprises. */
const etendue = ({ debut, fin }: Dates) => Math.round((jourLocal(fin).getTime() - jourLocal(debut).getTime()) / 86_400_000) + 1;

/** Tous les jours, ou tous les mois, d'une période personnalisée. */
function axeDates({ debut, fin }: Dates, parMois: boolean): Point[] {
    const [de, a] = [jourLocal(debut), jourLocal(fin)];
    if (parMois) {
        const total = (a.getFullYear() - de.getFullYear()) * 12 + a.getMonth() - de.getMonth() + 1;
        return Array.from({ length: total }, (_, index) => pointMois(new Date(de.getFullYear(), de.getMonth() + index, 1)));
    }
    return Array.from({ length: etendue({ debut, fin }) }, (_, index) => pointJour(new Date(de.getFullYear(), de.getMonth(), de.getDate() + index)));
}

/**
 * Évolution dans le temps (modèle « Area Chart - Interactive » de shadcn) : par mois, par jour sur une période récente, ou entre deux dates choisies.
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
    const [dates, setDates] = useState<Dates>(datesParDefaut);
    const nombreSeries = series.length;
    const personnalisee = periode === 'dates';
    const parMois = personnalisee ? etendue(dates) > JOURS_MAX : periode === 'mois';

    const { data, totaux } = useMemo(() => {
        const totaux = Array.from({ length: nombreSeries }, () => 0);
        if (lignes.length === 0) return { data: [], totaux };
        const data = (personnalisee ? axeDates(dates, parMois) : parMois ? axeMois(lignes) : axeJours(Number(periode))).map(
            (point) => ({ ...point, ...Object.fromEntries(totaux.map((_, rang) => [`s${rang}`, 0])) }) as Point & Record<string, string | number>,
        );
        const index = new Map(data.map((point) => [point.cle, point]));
        lignes.forEach(([date, ...valeurs]) => {
            // Mois entamés : seuls les jours de la période choisie comptent.
            if (personnalisee && (date < dates.debut || date > dates.fin)) return;
            const point = index.get(parMois ? date.slice(0, 7) : date);
            if (!point) return;
            valeurs.slice(0, nombreSeries).forEach((valeur, rang) => {
                point[`s${rang}`] = Number(point[`s${rang}`]) + valeur;
                totaux[rang] += valeur;
            });
        });
        return { data, totaux };
    }, [lignes, periode, personnalisee, dates, parMois, nombreSeries]);

    const config = Object.fromEntries(series.map((serie, rang) => [`s${rang}`, { label: serie.nom, color: serie.couleur }])) satisfies ChartConfig;

    return (
        <section className="flex min-w-0 flex-1 flex-col gap-3 rounded-brand border bg-white p-4">
            <header className="flex flex-wrap items-center justify-between gap-3">
                <div className="min-w-0">
                    <h2 className="text-sm font-medium text-gray-900">
                        {titre} par {parMois ? 'mois' : 'jour'}
                    </h2>
                    <p className="text-xs text-muted">{resume(totaux)}</p>
                </div>
                <div className="flex flex-wrap items-center gap-2">
                    {personnalisee && <DatesPeriode {...dates} onChange={setDates} className="h-9" />}
                    <Select value={periode} onValueChange={setPeriode}>
                        <SelectTrigger className="h-9 w-56" aria-label="Période du graphique">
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
                </div>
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
