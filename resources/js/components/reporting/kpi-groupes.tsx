import { Building, Building2, DoorOpen, type LucideIcon } from 'lucide-react';
import { ICON } from '@/components/layout/app-sidebar';
import { nombre } from '@/components/reporting/report-charts';
import { StatCard, type KpiTone } from '@/components/ui/stat-card';
import { cn } from '@/lib/utils';

type Metriques = Record<string, number>;

/** Une carte KPI : sa valeur, et éventuellement une pastille et une ligne d’explication tirées d’autres métriques. */
type Carte = {
    label: string;
    /** Clé de la métrique affichée en valeur principale (la carte est omise si elle manque). */
    valeur: string;
    tone: KpiTone;
    /** Clé d’un pourcentage affiché en pastille, suivi d’un complément (« des chambres »). */
    pastille?: { cle: string; suffixe: string };
    /** Barre de progression (valeur principale en %). */
    jauge?: boolean;
    detail?: (m: Metriques) => string | null;
};

type Groupe = { titre: string; cartes: Carte[] };

/** Chiffre de contexte (patrimoine…) : clé de la métrique et icône. */
type Contexte = { cle: string; icon: LucideIcon };

/** Disposition de la vue générale d’un module : bloc de contexte, puis groupes de cartes. */
export type Disposition = {
    titreContexte?: string;
    contexte: Contexte[];
    groupes: Groupe[];
};

const f = (value: number | undefined) => (value === undefined ? '—' : nombre.format(value));
const estPourcent = (cle: string) => cle.endsWith('(%)');

/** Dispositions par module (clé de HousingReportingService::MODULES) ; sans disposition, la grille simple s’applique. */
export const DISPOSITIONS: Record<string, Disposition> = {
    'parc-immobilier': {
        titreContexte: 'Patrimoine',
        contexte: [
            { cle: 'Cités', icon: Building2 },
            { cle: 'Bâtiments', icon: Building },
            { cle: 'Chambres', icon: DoorOpen },
        ],
        groupes: [
            // Les chambres avant les lits (demande du CROU).
            {
                titre: 'État des chambres',
                // Un état par carte, dans l’ordre de Chambre::ETATS.
                cartes: (
                    [
                        ['Chambres disponibles', 'blue'],
                        ['Chambres occupées', 'green'],
                        ['Chambres réservées', 'plum'],
                        ['Chambres en maintenance', 'amber'],
                        ['Chambres hors service', 'red'],
                        ['Chambres fermées', 'neutral'],
                    ] as [string, KpiTone][]
                ).map(([cle, tone]) => ({
                    label: cle,
                    valeur: cle,
                    tone,
                    pastille: { cle: `${cle} (%)`, suffixe: 'des chambres' },
                })),
            },
            {
                titre: 'Occupation des lits',
                cartes: [
                    // La capacité d’abord (demande du CROU).
                    {
                        label: 'Capacité totale',
                        valeur: 'Capacité totale',
                        tone: 'neutral',
                        detail: (m) => `${f(m['Lits exploitables'])} lits exploitables`,
                    },
                    {
                        label: 'Taux d’occupation',
                        valeur: 'Occupation / lits exploitables (%)',
                        tone: 'green',
                        jauge: true,
                        detail: (m) => `${f(m['Places occupées'])} places occupées sur ${f(m['Lits exploitables'])} lits exploitables`,
                    },
                    {
                        label: 'Places libres utilisables',
                        valeur: 'Places libres utilisables',
                        tone: 'blue',
                        pastille: {
                            cle: 'Disponibilité / lits exploitables (%)',
                            suffixe: 'des lits',
                        },
                        detail: () => 'Attribuables dès maintenant',
                    },
                    {
                        label: 'Places réservées',
                        valeur: 'Places réservées',
                        tone: 'amber',
                        detail: () => 'En attente d’entrée dans la chambre',
                    },
                ],
            },
        ],
    },
};

/** Colonnes selon le nombre de cartes, sans vide en fin de rangée. */
const COLONNES: Record<number, string> = {
    1: '',
    2: 'sm:grid-cols-2',
    3: 'lg:grid-cols-3',
    4: 'sm:grid-cols-2 xl:grid-cols-4',
    5: 'sm:grid-cols-2 lg:grid-cols-3',
    6: 'sm:grid-cols-2 lg:grid-cols-3',
};

const TONES: KpiTone[] = ['green', 'blue', 'amber', 'plum', 'neutral', 'red'];

/** Vue générale lisible : bloc de contexte, puis les indicateurs par thème. */
export function KpiGroupes({ metrics, disposition }: { metrics: Metriques; disposition: Disposition }) {
    const utilisees = new Set([
        ...disposition.contexte.map((item) => item.cle),
        ...disposition.groupes.flatMap((groupe) => groupe.cartes.flatMap((carte) => [carte.valeur, ...(carte.pastille ? [carte.pastille.cle] : [])])),
    ]);
    // Toute métrique qui n’entre dans aucun groupe reste visible, sauf celles reprises dans les lignes d’explication
    // et l’occupation rapportée à la capacité totale, retirée de la carte « Capacité totale » à la demande du CROU.
    const expliquees = ['Places occupées', 'Lits exploitables', 'Occupation / capacité totale (%)'];
    const autres = Object.keys(metrics).filter((cle) => !utilisees.has(cle) && !expliquees.includes(cle));
    const groupes: Groupe[] = [
        ...disposition.groupes,
        ...(autres.length
            ? [
                  {
                      titre: 'Autres indicateurs',
                      cartes: autres.map((cle, index) => ({
                          label: cle.replace(/\s*\(%\)$/, ''),
                          valeur: cle,
                          tone: TONES[index % TONES.length],
                      })),
                  },
              ]
            : []),
    ];
    const contexte = disposition.contexte.filter((item) => metrics[item.cle] !== undefined);

    return (
        <div className="flex flex-col gap-5">
            {contexte.length > 0 && (
                <section aria-label={disposition.titreContexte ?? 'Contexte'} className="flex flex-col gap-3">
                    {disposition.titreContexte && <h3 className="text-sm font-semibold text-gray-900">{disposition.titreContexte}</h3>}
                    {/* Colonnes égales séparées par un filet ; sur petit écran, 2 × 2 pour quatre chiffres, sinon une colonne. */}
                    <div
                        className={cn(
                            'grid gap-px overflow-hidden rounded-md border bg-[#E6E9E2]',
                            contexte.length === 4
                                ? 'grid-cols-2 sm:grid-cols-4'
                                : contexte.length === 3
                                  ? 'grid-cols-1 sm:grid-cols-3'
                                  : 'grid-cols-2',
                        )}
                    >
                        {contexte.map(({ cle, icon: Icon }) => (
                            <div key={cle} className="flex items-center gap-3 bg-white px-4 py-3">
                                <span className="grid size-9 shrink-0 place-items-center rounded-brand bg-[#EBF8DE] text-[#006400]">
                                    <Icon {...ICON} />
                                </span>
                                <div className="flex min-w-0 flex-col">
                                    <span className="truncate text-xs text-[#54595F]">{cle}</span>
                                    <strong className="text-lg leading-6 font-semibold text-gray-900 tabular-nums">{f(metrics[cle])}</strong>
                                </div>
                            </div>
                        ))}
                    </div>
                </section>
            )}

            {groupes.map((groupe) => {
                const cartes = groupe.cartes.filter((carte) => metrics[carte.valeur] !== undefined);
                if (cartes.length === 0) return null;

                return (
                    <section key={groupe.titre} aria-label={groupe.titre} className="flex flex-col gap-3">
                        <h3 className="text-sm font-semibold text-gray-900">{groupe.titre}</h3>
                        <div className={cn('grid gap-3', COLONNES[cartes.length] ?? COLONNES[4])}>
                            {cartes.map((carte) => {
                                const valeur = metrics[carte.valeur];
                                const pourcent = estPourcent(carte.valeur);
                                const pastille =
                                    carte.pastille && metrics[carte.pastille.cle] !== undefined
                                        ? `${f(metrics[carte.pastille.cle])} % ${carte.pastille.suffixe}`
                                        : undefined;
                                const detail = carte.detail?.(metrics);

                                return (
                                    <StatCard
                                        key={carte.label}
                                        label={carte.label}
                                        value={pourcent ? `${f(valeur)} %` : f(valeur)}
                                        tone={carte.tone}
                                        extra={pastille}
                                    >
                                        {carte.jauge && pourcent && (
                                            <div className="h-1.5 overflow-hidden rounded-full bg-white/70">
                                                <span
                                                    className="block h-full rounded-full bg-current"
                                                    style={{
                                                        width: `${Math.min(100, Math.max(0, valeur))}%`,
                                                    }}
                                                />
                                            </div>
                                        )}
                                        {detail && <p className="text-xs leading-4 opacity-80">{detail}</p>}
                                    </StatCard>
                                );
                            })}
                        </div>
                    </section>
                );
            })}
        </div>
    );
}
