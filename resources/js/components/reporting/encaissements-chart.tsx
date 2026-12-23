import { useMemo, useState } from 'react';
import { Area, AreaChart, CartesianGrid, XAxis, YAxis } from 'recharts';
import { libelle, nombre, SERIES } from '@/components/reporting/report-charts';
import { ChartContainer, ChartTooltip, ChartTooltipContent, type ChartConfig } from '@/components/ui/chart';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';

/** Encaissements validés d'un jour : [`aaaa-mm-jj`, montant] (`FinanceReportingService::encaissementsParJour`). */
export type LigneEncaissement = [string, number];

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

const config = { total: { label: 'Encaissé (F CFA)', color: SERIES[0] } } satisfies ChartConfig;

/** Mois consécutifs jusqu'au dernier encaissement : 6 au moins, 12 au plus. */
function axeMois(lignes: LigneEncaissement[]): Point[] {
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
 * Encaissements dans le temps (modèle « Area Chart - Interactive » de shadcn), toutes cités confondues : par mois, ou par
 * jour sur une période récente. Une période sans paiement vaut 0. Une seule série, donc sans légende.
 */
export function EncaissementsChart({ lignes }: { lignes: LigneEncaissement[] }) {
    const [periode, setPeriode] = useState<string>('mois');

    const { data, total } = useMemo(() => {
        if (lignes.length === 0) return { data: [], total: 0 };
        const parMois = periode === 'mois';
        const data = (parMois ? axeMois(lignes) : axeJours(Number(periode))).map((point) => ({ ...point, total: 0 }));
        const index = new Map(data.map((point) => [point.cle, point]));
        lignes.forEach(([date, montant]) => {
            const point = index.get(parMois ? date.slice(0, 7) : date);
            if (point) point.total += montant;
        });
        return { data, total: data.reduce((somme, point) => somme + point.total, 0) };
    }, [lignes, periode]);

    return (
        <section className="flex min-w-0 flex-1 flex-col gap-3 rounded-brand border bg-white p-4">
            <header className="flex flex-wrap items-center justify-between gap-3">
                <div className="min-w-0">
                    <h2 className="text-sm font-medium text-gray-900">Encaissements par {periode === 'mois' ? 'mois' : 'jour'}</h2>
                    <p className="text-xs text-muted">
                        <span className="font-semibold text-gray-900 tabular-nums">{nombre.format(total)} F CFA</span> sur la période
                    </p>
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
            {total === 0 ? (
                <p className="grid min-h-56 flex-1 place-items-center text-sm text-muted">Aucun encaissement validé sur cette période.</p>
            ) : (
                <ChartContainer config={config} className="aspect-auto h-56 w-full flex-auto">
                    <AreaChart data={data} margin={{ left: 0, right: 24, top: 8 }}>
                        <defs>
                            <linearGradient id="encaissements-total" x1="0" y1="0" x2="0" y2="1">
                                <stop offset="5%" stopColor="var(--color-total)" stopOpacity={0.8} />
                                <stop offset="95%" stopColor="var(--color-total)" stopOpacity={0.1} />
                            </linearGradient>
                        </defs>
                        <CartesianGrid vertical={false} />
                        <XAxis dataKey="court" tickLine={false} axisLine={false} tickMargin={8} minTickGap={24} />
                        <YAxis tickLine={false} axisLine={false} width={48} allowDecimals={false} tickFormatter={(value: number) => compact.format(value)} />
                        <ChartTooltip content={<ChartTooltipContent className="[&_.text-muted-foreground]:mr-3" indicator="dot" labelFormatter={(_, payload) => payload?.[0]?.payload?.long} />} />
                        {/* « monotone » et non « natural » : la courbe ne descend jamais sous 0 entre deux points. */}
                        <Area dataKey="total" type="monotone" stroke="var(--color-total)" strokeWidth={2} fill="url(#encaissements-total)" isAnimationActive={false} />
                    </AreaChart>
                </ChartContainer>
            )}
        </section>
    );
}
