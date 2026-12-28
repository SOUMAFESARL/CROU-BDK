import { usePoll } from '@inertiajs/react';
import { useMemo, useState } from 'react';
import { Area, AreaChart, CartesianGrid, XAxis, YAxis } from 'recharts';
import { nombre, SERIES } from '@/components/reporting/report-charts';
import { ChartContainer, ChartLegend, ChartLegendContent, ChartTooltip, ChartTooltipContent, type ChartConfig } from '@/components/ui/chart';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';

const PERIODES = [
    { value: '24h', label: '24 dernières heures' },
    { value: '7', label: '7 derniers jours' },
    { value: '30', label: '30 derniers jours' },
    { value: '90', label: '3 derniers mois' },
] as const;

type Periode = (typeof PERIODES)[number]['value'];

/** [période, visiteurs, connectés] ; période : `aaaa-mm-jj` ou `aaaa-mm-jj hh`. */
type Ligne = [string, number, number];

/** `App\Services\Frequentation::resume()`. */
export type Frequentation = {
    /** Heure du serveur, `aaaa-mm-jj hh`. */
    maintenant: string;
    /** Premier jour mesuré. */
    depuis: string | null;
    heures: Ligne[];
    jours: Ligne[];
    /** Personnes distinctes sur la période : [visiteurs, connectés]. */
    totaux: Record<Periode, [number, number]>;
    enLigne: { administration: number; etudiants: number };
};

const config = {
    visiteurs: { label: 'Visiteurs', color: SERIES[1] },
    connectes: { label: 'Personnes connectées', color: SERIES[0] },
} satisfies ChartConfig;

const jourCourt = new Intl.DateTimeFormat('fr-FR', { day: 'numeric', month: 'short', timeZone: 'UTC' });
const jourLong = new Intl.DateTimeFormat('fr-FR', { day: 'numeric', month: 'long', year: 'numeric', timeZone: 'UTC' });
const pluriel = (total: number, mot: string) => `${nombre.format(total)} ${mot}${total > 1 ? 's' : ''}`;

const HEURE = 3_600_000;

/** Points consécutifs jusqu'à l'heure du serveur ; une période sans visite vaut 0. Calcul en UTC : indépendant du poste. */
function points({ maintenant, heures, jours }: Frequentation, periode: Periode) {
    const parHeure = periode === '24h';
    const valeurs = new Map((parHeure ? heures : jours).map(([cle, visiteurs, connectes]) => [cle, { visiteurs, connectes }]));
    const total = parHeure ? 24 : Number(periode);
    const fin = Date.parse(`${maintenant.replace(' ', 'T')}:00:00Z`);

    return Array.from({ length: total }, (_, index) => {
        const date = new Date(fin - (total - 1 - index) * (parHeure ? HEURE : 24 * HEURE));
        const cle = date.toISOString().slice(0, parHeure ? 13 : 10).replace('T', ' ');
        const heure = date.getUTCHours();
        return {
            cle,
            court: parHeure ? `${heure} h` : jourCourt.format(date),
            long: parHeure ? `${jourCourt.format(date)}, de ${heure} h à ${heure + 1} h` : jourLong.format(date),
            ...(valeurs.get(cle) ?? { visiteurs: 0, connectes: 0 }),
        };
    });
}

/** Personnes venues sur la plateforme et personnes connectées (modèle « Area Chart - Interactive » de shadcn), actualisé chaque minute. */
export function FrequentationChart({ donnees }: { donnees: Frequentation }) {
    const [periode, setPeriode] = useState<Periode>('24h');
    // Maintient aussi « connecté » la personne qui garde cette page affichée (ralenti par Inertia si l'onglet est en arrière-plan).
    usePoll(60_000, { only: ['frequentation'] });

    const data = useMemo(() => points(donnees, periode), [donnees, periode]);
    const [visiteurs, connectes] = donnees.totaux[periode];
    const { administration, etudiants } = donnees.enLigne;
    const enLigne = administration + etudiants;

    return (
        <section className="flex min-w-0 flex-1 flex-col gap-3 rounded-brand border bg-white p-4">
            <header className="flex flex-wrap items-center justify-between gap-3">
                <div className="min-w-0">
                    <h2 className="text-sm font-medium text-gray-900">Fréquentation de la plateforme par {periode === '24h' ? 'heure' : 'jour'}</h2>
                    <p className="text-xs text-muted">
                        {pluriel(visiteurs, 'visiteur')}, dont {nombre.format(connectes)} avec un compte
                        {donnees.depuis && ` · depuis le ${jourLong.format(new Date(`${donnees.depuis}T00:00:00Z`))}`}
                    </p>
                </div>
                <div className="flex flex-wrap items-center gap-3">
                    <div
                        className="flex min-h-9 items-center gap-2 rounded-brand bg-soft px-3 py-1 text-sm text-gray-900"
                        title="Personnes connectées et actives au cours des 5 dernières minutes"
                    >
                        <span className="relative flex size-2" aria-hidden>
                            {enLigne > 0 && <span className="absolute inline-flex size-full rounded-full bg-primary opacity-60 motion-safe:animate-ping" />}
                            <span className={`relative inline-flex size-2 rounded-full ${enLigne > 0 ? 'bg-primary' : 'bg-gray-400'}`} />
                        </span>
                        <span>
                            <span className="font-semibold tabular-nums">{nombre.format(enLigne)}</span> {enLigne > 1 ? 'connectés' : 'connecté'} à l’instant
                            {enLigne > 0 && (
                                <span className="block text-xs text-muted sm:ml-1 sm:inline">
                                    ({nombre.format(administration)} administration, {pluriel(etudiants, 'étudiant')})
                                </span>
                            )}
                        </span>
                    </div>
                    <Select value={periode} onValueChange={(value) => setPeriode(value as Periode)}>
                        <SelectTrigger className="h-9 w-48" aria-label="Période du graphique">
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
            {visiteurs === 0 ? (
                <p className="grid min-h-56 place-items-center text-sm text-muted">Aucune visite enregistrée sur cette période.</p>
            ) : (
                <ChartContainer config={config} className="aspect-auto h-56 w-full">
                    <AreaChart data={data} margin={{ left: 0, right: 24, top: 8 }}>
                        <defs>
                            {Object.keys(config).map((cle) => (
                                <linearGradient key={cle} id={`frequentation-${cle}`} x1="0" y1="0" x2="0" y2="1">
                                    <stop offset="5%" stopColor={`var(--color-${cle})`} stopOpacity={0.5} />
                                    <stop offset="95%" stopColor={`var(--color-${cle})`} stopOpacity={0.1} />
                                </linearGradient>
                            ))}
                        </defs>
                        <CartesianGrid vertical={false} />
                        <XAxis dataKey="court" tickLine={false} axisLine={false} tickMargin={8} minTickGap={24} />
                        <YAxis tickLine={false} axisLine={false} width={48} allowDecimals={false} tickFormatter={(value: number) => nombre.format(value)} />
                        <ChartTooltip
                            content={<ChartTooltipContent className="[&_.text-muted-foreground]:mr-3" indicator="dot" labelFormatter={(_, payload) => payload?.[0]?.payload?.long} />}
                        />
                        {/* Superposées et non cumulées : les personnes connectées font partie des visiteurs. */}
                        {Object.keys(config).map((cle) => (
                            <Area key={cle} dataKey={cle} type="monotone" stroke={`var(--color-${cle})`} strokeWidth={2} fill={`url(#frequentation-${cle})`} isAnimationActive={false} />
                        ))}
                        <ChartLegend content={<ChartLegendContent />} />
                    </AreaChart>
                </ChartContainer>
            )}
        </section>
    );
}
