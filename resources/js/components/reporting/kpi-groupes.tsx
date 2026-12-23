import { Building, Building2, DoorOpen, FilePlus2, FileText, RotateCcw, ShieldCheck, UserPlus, Users, type LucideIcon } from 'lucide-react';
import { ICON } from '@/components/layout/app-sidebar';
import { nombre } from '@/components/reporting/report-charts';
import { StatCard, type KpiTone } from '@/components/ui/stat-card';
import { VueFinances } from '@/components/reporting/vue-finances';
import { cn } from '@/lib/utils';
import type { ComponentType } from 'react';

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
    /** Carte « hommes / femmes » : affiche « <valeur> · Hommes » et « <valeur> · Femmes » au lieu de la valeur seule. */
    genre?: boolean;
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
    /** Métriques reprises dans les lignes d’explication : jamais reportées dans « Autres indicateurs ». */
    masquees?: string[];
    /** Vue propre au module, à la place du contexte et des groupes (toutes les métriques lui sont confiées). */
    composant?: ComponentType<{ metrics: Metriques }>;
};

const f = (value: number | undefined) => (value === undefined ? '—' : nombre.format(value));
const estPourcent = (cle: string) => cle.endsWith('(%)');
const estMontant = (cle: string) => cle.endsWith('(F CFA)');
/** Valeur affichée avec son unité : « 45 % », « 12 j », « 25 000 F CFA ». */
const avecUnite = (cle: string, value: number) =>
    estPourcent(cle) ? `${f(value)} %` : cle.endsWith('(j)') ? `${f(value)} j` : estMontant(cle) ? `${f(value)} F CFA` : f(value);
/** Libellé d’une métrique sans son unité (« Impayés (F CFA) » → « Impayés »). */
const sansUnite = (cle: string) => cle.replace(/\s*\((%|j|F CFA)\)$/, '');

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
        // L’occupation rapportée à la capacité totale a été retirée de la carte « Capacité totale » à la demande du CROU.
        masquees: ['Places occupées', 'Lits exploitables', 'Occupation / capacité totale (%)'],
    },
    // Même modèle que le parc : chiffres de contexte, puis une rangée de cartes par thème (voir HousingReportingService::admissions).
    campagnes: {
        titreContexte: 'Dépôts de la période',
        contexte: [
            { cle: 'Dossiers déposés', icon: FileText },
            { cle: 'Demandes d’admission', icon: FilePlus2 },
            { cle: 'Demandes de réadmission', icon: RotateCcw },
            { cle: 'Nombre de dérogations', icon: ShieldCheck },
        ],
        groupes: [
            {
                // Une carte par catégorie (HousingReportingService::CATEGORIES_GENRE), hommes et femmes côte à côte.
                titre: 'Hommes et femmes',
                cartes: (
                    [
                        ['Demandes d’admission', 'blue'],
                        ['Demandes de réadmission', 'plum'],
                        ['Recevables', 'green'],
                        ['Non recevables', 'red'],
                        ['Dérogés', 'amber'],
                    ] as [string, KpiTone][]
                ).map(([cle, tone]) => ({ label: cle, valeur: cle, tone, genre: true })),
            },
            {
                titre: 'Instruction des dossiers',
                cartes: [
                    {
                        label: 'Recevables ou admis',
                        valeur: 'Dossiers recevables ou admis',
                        tone: 'green',
                        pastille: { cle: 'Dossiers recevables ou admis (%)', suffixe: 'des dossiers' },
                        // Ligne « Éligibilité : … % des dossiers statués » retirée à la demande du CROU.
                    },
                    {
                        label: 'Irrecevables',
                        valeur: 'Dossiers irrecevables',
                        tone: 'amber',
                        pastille: { cle: 'Dossiers irrecevables (%)', suffixe: 'des dossiers' },
                        detail: () => 'Au moins un critère non conforme',
                    },
                    {
                        label: 'Refusés',
                        valeur: 'Dossiers refusés',
                        tone: 'red',
                        pastille: { cle: 'Dossiers refusés (%)', suffixe: 'des dossiers' },
                    },
                ],
            },
            {
                titre: 'Attributions et réadmissions',
                cartes: [
                    {
                        label: 'Attributions confirmées',
                        valeur: 'Dossiers avec attribution confirmée',
                        tone: 'green',
                        pastille: { cle: 'Taux d’attribution (%)', suffixe: 'des recevables' },
                    },
                    {
                        label: 'Délai d’attribution',
                        valeur: 'Délai moyen d’attribution (j)',
                        tone: 'blue',
                        detail: () => 'En moyenne, du dépôt à l’affectation',
                    },
                    {
                        label: 'Réadmissions validées',
                        valeur: 'Réadmissions validées',
                        tone: 'plum',
                        pastille: { cle: 'Taux de réadmission (%)', suffixe: 'des demandes' },
                    },
                ],
            },
            {
                titre: 'Réclamations',
                cartes: [
                    { label: 'Réclamations déposées', valeur: 'Réclamations déposées', tone: 'neutral' },
                    {
                        label: 'Réclamations traitées',
                        valeur: 'Réclamations traitées',
                        tone: 'green',
                        pastille: { cle: 'Réclamations traitées (%)', suffixe: 'des réclamations' },
                    },
                    {
                        label: 'Délai de réponse',
                        valeur: 'Délai moyen de réponse (j)',
                        tone: 'blue',
                        detail: () => 'En moyenne, du dépôt au traitement',
                    },
                ],
            },
        ],
    },
    // Même modèle que les campagnes, sur les seuls étudiants résidents (voir HousingReportingService::residents).
    residents: {
        titreContexte: 'Résidents logés',
        contexte: [
            { cle: 'Résidents', icon: Users },
            { cle: 'Nouveaux résidents', icon: UserPlus },
            { cle: 'Résidents réadmis', icon: RotateCcw },
            { cle: 'Chambres occupées', icon: DoorOpen },
        ],
        groupes: [
            {
                // Une carte par catégorie (HousingReportingService::CATEGORIES_RESIDENTS), hommes et femmes côte à côte.
                titre: 'Hommes et femmes',
                cartes: (
                    [
                        ['Résidents', 'green'],
                        ['Nouveaux résidents', 'blue'],
                        ['Résidents réadmis', 'plum'],
                        ['Résidents boursiers', 'amber'],
                    ] as [string, KpiTone][]
                ).map(([cle, tone]) => ({ label: cle, valeur: cle, tone, genre: true })),
            },
            {
                titre: 'Contrats de logement',
                cartes: [
                    {
                        label: 'Contrats approuvés',
                        valeur: 'Contrats approuvés',
                        tone: 'green',
                        pastille: { cle: 'Contrats approuvés (%)', suffixe: 'des résidents' },
                        detail: () => 'Approuvés par le résident',
                    },
                    {
                        label: 'Contrats à approuver',
                        valeur: 'Contrats à approuver',
                        tone: 'amber',
                        pastille: { cle: 'Contrats à approuver (%)', suffixe: 'des résidents' },
                        detail: () => 'Pas encore approuvés par le résident',
                    },
                    {
                        label: 'Délai d’approbation',
                        valeur: 'Délai moyen d’approbation (j)',
                        tone: 'blue',
                        detail: () => 'En moyenne, de l’entrée à l’approbation',
                    },
                ],
            },
        ],
    },
    // Loyers et paiements : trois panneaux de lecture au lieu des rangées de cartes, jugées peu intuitives par le CROU
    // (voir vue-finances.tsx et FinanceReportingService::vueGenerale).
    finances: { contexte: [], groupes: [], composant: VueFinances },
};

/** Colonnes selon le nombre de cartes, sans vide en fin de rangée. */
const COLONNES: Record<number, string> = {
    1: '',
    2: 'sm:grid-cols-2',
    3: 'lg:grid-cols-3',
    4: 'sm:grid-cols-2 xl:grid-cols-4',
    5: 'sm:grid-cols-2 lg:grid-cols-3 2xl:grid-cols-5',
    6: 'sm:grid-cols-2 lg:grid-cols-3',
};

const TONES: KpiTone[] = ['green', 'blue', 'amber', 'plum', 'neutral', 'red'];

/** Suffixes des métriques d’une carte « hommes / femmes » (HousingReportingService::genresAdmissions). */
const SEXES = ['Hommes', 'Femmes', 'Non renseigné'] as const;

/**
 * Hommes et femmes d’une catégorie, côte à côte, avec la barre de leurs parts. Couleurs de la charte (docs/notes/important.txt) :
 * hommes en vert #006400 sur #EBF8DE, femmes en orange #FAAB04 (texte #6B3F00 sur #FEEBC0, contraste AAA), fond de barre #F8F8F8.
 */
function CarteGenre({ label, valeur, metrics }: { label: string; valeur: string; metrics: Metriques }) {
    const hommes = metrics[`${valeur} · Hommes`] ?? 0;
    const femmes = metrics[`${valeur} · Femmes`] ?? 0;
    const inconnus = metrics[`${valeur} · Non renseigné`] ?? 0;
    const total = hommes + femmes + inconnus;
    const part = (n: number) => (total ? `${(100 * n) / total}%` : '0%');

    return (
        <div className="flex flex-col gap-2 rounded-md border border-[#E6E9E2] bg-white p-3.5">
            <small className="flex items-center justify-between gap-2 text-xs leading-4 font-medium text-[#54595F]">
                <span className="truncate">{label}</span>
                <span className="shrink-0 tabular-nums">{f(total)} au total</span>
            </small>
            <div className="grid grid-cols-2 gap-2">
                <div className="flex flex-col rounded-brand bg-[#EBF8DE] px-2.5 py-1.5 text-[#006400]">
                    <span className="text-xs">Hommes</span>
                    <strong className="text-lg leading-6 font-bold tabular-nums">{f(hommes)}</strong>
                </div>
                <div className="flex flex-col rounded-brand bg-[#FEEBC0] px-2.5 py-1.5 text-[#6B3F00]">
                    <span className="text-xs">Femmes</span>
                    <strong className="text-lg leading-6 font-bold tabular-nums">{f(femmes)}</strong>
                </div>
            </div>
            <div className="flex h-1.5 overflow-hidden rounded-full bg-[#F8F8F8]" aria-hidden>
                <span className="h-full bg-[#006400]" style={{ width: part(hommes) }} />
                <span className="h-full bg-[#FAAB04]" style={{ width: part(femmes) }} />
            </div>
            {inconnus > 0 && <p className="text-xs leading-4 text-[#54595F]">dont {f(inconnus)} sans genre renseigné</p>}
        </div>
    );
}

/** Vue générale lisible : bloc de contexte, puis les indicateurs par thème. */
export function KpiGroupes({ metrics, disposition }: { metrics: Metriques; disposition: Disposition }) {
    if (disposition.composant) {
        const Vue = disposition.composant;
        return <Vue metrics={metrics} />;
    }
    const utilisees = new Set([
        ...disposition.contexte.map((item) => item.cle),
        ...disposition.groupes.flatMap((groupe) =>
            groupe.cartes.flatMap((carte) => [
                carte.valeur,
                ...(carte.pastille ? [carte.pastille.cle] : []),
                ...(carte.genre ? SEXES.map((sexe) => `${carte.valeur} · ${sexe}`) : []),
            ]),
        ),
    ]);
    // Toute métrique qui n’entre dans aucun groupe reste visible, sauf celles que la disposition masque.
    const expliquees = disposition.masquees ?? [];
    const autres = Object.keys(metrics).filter((cle) => !utilisees.has(cle) && !expliquees.includes(cle));
    const groupes: Groupe[] = [
        ...disposition.groupes,
        ...(autres.length
            ? [
                  {
                      titre: 'Autres indicateurs',
                      cartes: autres.map((cle, index) => ({
                          label: sansUnite(cle),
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
                                    <span className="truncate text-xs text-[#54595F]">{sansUnite(cle)}</span>
                                    <strong className="text-lg leading-6 font-semibold text-gray-900 tabular-nums">{metrics[cle] === undefined ? '—' : avecUnite(cle, metrics[cle])}</strong>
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
                                if (carte.genre) return <CarteGenre key={carte.label} label={carte.label} valeur={carte.valeur} metrics={metrics} />;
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
                                        value={avecUnite(carte.valeur, valeur)}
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
