import { Building, Building2, Boxes, DoorOpen, FilePlus2, FileText, Megaphone, Package, RotateCcw, ShieldAlert, ShieldCheck, UserPlus, Users, Warehouse, Wrench, type LucideIcon } from 'lucide-react';
import type { ReactNode } from 'react';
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
    /** Carte « hommes / femmes » : affiche « <valeur> · Hommes » et « <valeur> · Femmes » au lieu de la valeur seule. */
    genre?: boolean;
    /** `periode` : dates du rapport, « du 01/12/2026 au 23/12/2026 ». */
    detail?: (m: Metriques, periode: string) => string | null;
};

/** `graphique` : titre du tableau affiché à droite des cartes, alors empilées (voir la prop `graphiques`). */
type Groupe = { titre: string; cartes: Carte[]; graphique?: string };

/** Chiffre de contexte (patrimoine…) : clé de la métrique et icône. */
type Contexte = { cle: string; icon: LucideIcon };

/** Disposition de la vue générale d’un module : bloc de contexte, puis groupes de cartes. */
export type Disposition = {
    titreContexte?: string;
    contexte: Contexte[];
    groupes: Groupe[];
    /** Métriques reprises dans les lignes d’explication : jamais reportées dans « Autres indicateurs ». */
    masquees?: string[];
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
    // Stock central et matériel des cités (voir HousingReportingService, module `equipements`).
    equipements: {
        titreContexte: 'Matériel',
        contexte: [
            { cle: 'Références', icon: Package },
            { cle: 'Unités en stock', icon: Warehouse },
            { cle: 'Unités dans les cités', icon: Boxes },
            { cle: 'Cités équipées', icon: Building2 },
        ],
        groupes: [
            {
                titre: 'Mouvements de la période',
                // En premier, avec son graphique : visible sans défilement (demande du CROU).
                graphique: 'Entrées et sorties',
                cartes: [
                    { label: 'Unités entrées', valeur: 'Unités entrées', tone: 'blue', detail: (_, periode) => `Reçues ${periode}` },
                    { label: 'Unités sorties', valeur: 'Unités sorties', tone: 'plum', detail: (_, periode) => `Sorties ${periode}` },
                ],
            },
            {
                titre: 'Niveau des stocks',
                cartes: [
                    { label: 'Stocks disponibles', valeur: 'Stocks disponibles', tone: 'green', pastille: { cle: 'Stocks disponibles (%)', suffixe: 'des références' }, detail: () => 'Au-dessus du seuil d’alerte' },
                    { label: 'Stocks faibles', valeur: 'Stocks faibles', tone: 'amber', pastille: { cle: 'Stocks faibles (%)', suffixe: 'des références' }, detail: () => 'Au seuil d’alerte ou en dessous' },
                    { label: 'Stocks en rupture', valeur: 'Stocks en rupture', tone: 'red', pastille: { cle: 'Stocks en rupture (%)', suffixe: 'des références' }, detail: () => 'Plus aucune unité en stock' },
                ],
            },
            {
                titre: 'État du matériel dans les cités',
                cartes: [
                    { label: 'Bon état', valeur: 'Bon état', tone: 'green', pastille: { cle: 'Bon état (%)', suffixe: 'du matériel' } },
                    { label: 'État moyen', valeur: 'État moyen', tone: 'amber', pastille: { cle: 'État moyen (%)', suffixe: 'du matériel' } },
                    { label: 'Défectueux', valeur: 'Défectueux', tone: 'red', pastille: { cle: 'Défectueux (%)', suffixe: 'du matériel' } },
                    { label: 'Autre état', valeur: 'Autre état', tone: 'neutral', pastille: { cle: 'Autre état (%)', suffixe: 'du matériel' } },
                ],
            },
        ],
        // Déjà détaillées par « Stocks faibles » et « Stocks en rupture ».
        masquees: ['Références au seuil d’alerte'],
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
    // Un groupe par domaine ; les domaines non autorisés n’envoient pas de métrique (voir HousingReportingService::vieResidentielle).
    'vie-cite': {
        titreContexte: 'Activité de la période',
        contexte: [
            { cle: 'Interventions', icon: Wrench },
            { cle: 'Demandes de sortie', icon: DoorOpen },
            { cle: 'Incidents signalés', icon: ShieldAlert },
            { cle: 'Annonces', icon: Megaphone },
        ],
        groupes: [
            {
                titre: 'Maintenance et ordres de travail',
                cartes: [
                    { label: 'Interventions ouvertes', valeur: 'Interventions ouvertes', tone: 'amber', detail: () => 'Ni terminées ni annulées' },
                    {
                        label: 'Ordres de travail résolus',
                        valeur: 'OT résolus',
                        tone: 'green',
                        pastille: { cle: 'Taux d’OT résolus (%)', suffixe: 'des interventions' },
                    },
                    {
                        label: 'Délai de résolution',
                        valeur: 'Délai moyen de résolution (j)',
                        tone: 'blue',
                        detail: () => 'En moyenne, de la création à la résolution',
                    },
                    { label: 'Coût réel', valeur: 'Coût réel (F CFA)', tone: 'neutral' },
                ],
            },
            {
                titre: 'Départs et états des lieux',
                cartes: [
                    {
                        label: 'Sorties à réaliser',
                        valeur: 'Sorties à réaliser',
                        tone: 'amber',
                        detail: (m) => (m['Sorties en retard'] ? `dont ${f(m['Sorties en retard'])} en retard` : 'Aucune en retard'),
                    },
                    { label: 'Départs finalisés', valeur: 'Demandes clôturées', tone: 'green', detail: () => 'Demandes de la période clôturées' },
                    { label: 'États des lieux d’entrée', valeur: 'États des lieux d’entrée', tone: 'blue' },
                    { label: 'États des lieux de sortie', valeur: 'États des lieux de sortie', tone: 'plum' },
                ],
            },
            {
                titre: 'Discipline et annonces',
                cartes: [
                    { label: 'Sanctions décidées', valeur: 'Sanctions décidées', tone: 'red' },
                    { label: 'Vues des annonces', valeur: 'Vues des annonces', tone: 'neutral', detail: () => 'Une vue par étudiant et par annonce ouverte' },
                ],
            },
        ],
        masquees: ['Sorties en retard'],
    },
    // Loyers et paiements : tableau de bord propre au module (vue-finances.tsx), sans disposition ici.
};

/** Indicateurs de chaque onglet de « Vie résidentielle » (HousingReportingService::vieResidentielle). */
export const DISPOSITIONS_VIE_CITE: Record<string, Disposition> = {
    maintenance: {
        contexte: [],
        groupes: [
            {
                titre: 'Demandes de maintenance des étudiants',
                cartes: [
                    { label: 'Demandes reçues', valeur: 'Demandes de maintenance', tone: 'blue', detail: (m) => 'Étudiants distincts : ' + f(m['Étudiants demandeurs']) },
                    { label: 'Demandes ouvertes', valeur: 'Demandes de maintenance ouvertes', tone: 'amber' },
                    { label: 'Demandes résolues', valeur: 'Demandes de maintenance résolues', tone: 'green' },
                    { label: 'Demandes annulées', valeur: 'Demandes de maintenance annulées', tone: 'neutral' },
                ],
            },
            {
                titre: 'Tous les ordres de travail',
                cartes: [
                    { label: 'Ordres de travail', valeur: 'Interventions', tone: 'blue', detail: (m) => 'Dont ' + f(m['OT administratifs']) + ' à l’initiative de l’administration' },
                    { label: 'Interventions ouvertes', valeur: 'Interventions ouvertes', tone: 'amber', detail: (m) => (m['Interventions en retard'] ? `dont ${f(m['Interventions en retard'])} en retard` : 'Aucune en retard') },
                    { label: 'Ordres de travail résolus', valeur: 'OT résolus', tone: 'green', pastille: { cle: 'Taux d’OT résolus (%)', suffixe: 'des interventions' } },
                    { label: 'Délai de résolution', valeur: 'Délai moyen de résolution (j)', tone: 'neutral', detail: () => 'En moyenne, de la création à la résolution' },
                ],
            },
            {
                titre: 'Coût et fiabilité',
                cartes: [
                    { label: 'Coût réel', valeur: 'Coût réel (F CFA)', tone: 'plum' },
                    { label: 'Maintenance corrective', valeur: 'Taux de maintenance corrective (%)', tone: 'amber', detail: () => 'Part des interventions' },
                    { label: 'Pannes récurrentes', valeur: 'Incidents récurrents (%)', tone: 'red', detail: () => 'Même équipement, ou même chambre et catégorie' },
                ],
            },
        ],
        masquees: ['Interventions en retard', 'Étudiants demandeurs', 'OT administratifs'],
    },
    departs: {
        contexte: [],
        groupes: [
            {
                titre: 'Demandes et sorties',
                cartes: [
                    { label: 'Demandes de sortie', valeur: 'Demandes de sortie', tone: 'blue', detail: () => 'Déposées pendant la période' },
                    { label: 'Sorties à réaliser', valeur: 'Sorties à réaliser', tone: 'amber', detail: (m) => (m['Sorties en retard'] ? `dont ${f(m['Sorties en retard'])} en retard` : 'Aucune en retard') },
                    { label: 'Départs finalisés', valeur: 'Demandes clôturées', tone: 'green', detail: () => 'Demandes de la période clôturées' },
                ],
            },
            ...(['d’entrée', 'de sortie'] as const).map((type): Groupe => ({
                titre: 'États des lieux ' + type,
                cartes: [
                    {
                        label: 'Résidents distincts',
                        valeur: 'Résidents avec état des lieux ' + type,
                        tone: 'blue',
                        detail: (m) => 'Fiches établies : ' + f(m['États des lieux ' + type]),
                    },
                    {
                        label: 'Résidents · validation complète',
                        valeur: 'Résidents avec tous les constats ' + type + ' signés',
                        tone: 'green',
                        detail: (m) => 'Fiches signées par le CROU : ' + f(m['Constats ' + type + ' signés']),
                    },
                    {
                        label: 'Résidents · en attente de signature',
                        valeur: 'Résidents en attente de signature ' + type,
                        tone: 'amber',
                        detail: (m) => 'Fiches sans signature du CROU : ' + f(m['États des lieux ' + type] - m['Constats ' + type + ' signés']),
                    },
                ],
            })),
            {
                titre: 'Délai de sortie',
                cartes: [
                    { label: 'Délai après approbation', valeur: 'Délai moyen après approbation (j)', tone: 'neutral', detail: () => 'En moyenne, jusqu’à l’état des lieux de sortie' },
                ],
            },
            {
                titre: 'Décomptes de sortie',
                cartes: [
                    { label: 'Retenues', valeur: 'Retenues (F CFA)', tone: 'amber', detail: (m) => `dont ${f(m['Retenues pour dégradations (F CFA)'])} F CFA de dégradations` },
                    { label: 'Solde débiteur', valeur: 'Solde débiteur (F CFA)', tone: 'red', detail: () => 'Restant dû par les résidents sortis' },
                    { label: 'Préavis non respectés', valeur: 'Préavis non respectés', tone: 'plum', detail: (m) => `sur ${f(m['Décomptes'])} décompte${m['Décomptes'] > 1 ? 's' : ''}` },
                ],
            },
        ],
        masquees: [
            'Sorties en retard', 'Décomptes', 'Retenues pour dégradations (F CFA)',
            'États des lieux d’entrée', 'États des lieux de sortie', 'Constats d’entrée signés', 'Constats de sortie signés',
        ],
    },
    discipline: {
        contexte: [],
        groupes: [
            {
                titre: 'Traitement des incidents',
                cartes: [
                    { label: 'Incidents signalés', valeur: 'Incidents signalés', tone: 'blue' },
                    { label: 'À traiter', valeur: 'Incidents à traiter', tone: 'amber', detail: () => 'Transmis, en cours ou retournés' },
                    { label: 'Décision prise', valeur: 'Incidents décidés', tone: 'green', pastille: { cle: 'Incidents décidés (%)', suffixe: 'des incidents' } },
                    { label: 'Délai de décision', valeur: 'Délai moyen de décision (j)', tone: 'neutral', detail: () => 'En moyenne, de la transmission à la décision' },
                ],
            },
            {
                titre: 'Gravité et sanctions',
                cartes: [
                    { label: 'Graves ou critiques', valeur: 'Incidents graves ou critiques', tone: 'red', pastille: { cle: 'Incidents graves ou critiques (%)', suffixe: 'des incidents' } },
                    { label: 'Sanctions décidées', valeur: 'Sanctions décidées', tone: 'plum', detail: () => 'Prononcées pendant la période' },
                ],
            },
        ],
    },
    annonces: {
        contexte: [],
        groupes: [
            {
                titre: 'Publication et audience',
                cartes: [
                    { label: 'Annonces créées', valeur: 'Annonces', tone: 'blue' },
                    { label: 'Annonces publiées', valeur: 'Annonces publiées', tone: 'green' },
                    { label: 'Vues', valeur: 'Vues des annonces', tone: 'plum', detail: (m) => (m['Vues par annonce'] === undefined ? null : `${f(m['Vues par annonce'])} par annonce en moyenne`) },
                ],
            },
            {
                titre: 'Envois par SMS et e-mail',
                cartes: [
                    { label: 'Envois réussis', valeur: 'Envois réussis', tone: 'green', pastille: { cle: 'Envois réussis (%)', suffixe: 'des envois' } },
                    { label: 'Envois en échec', valeur: 'Envois en échec', tone: 'red' },
                ],
            },
        ],
        masquees: ['Vues par annonce'],
    },
};

/** Colonnes selon le nombre de cartes, sans vide en fin de rangée. */
const COLONNES: Record<number, string> = {
    // Une carte seule garde la largeur d’une carte de rangée de quatre, au lieu de toute la ligne (demande du CROU).
    1: 'sm:grid-cols-2 xl:grid-cols-4',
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
export function KpiGroupes({ metrics, disposition, periode = 'pendant la période', graphiques = {} }: { metrics: Metriques; disposition: Disposition; periode?: string; graphiques?: Record<string, ReactNode> }) {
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
                                : contexte.length === 1
                                  ? 'grid-cols-1'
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
                const graphique = groupe.graphique ? graphiques[groupe.graphique] : undefined;

                return (
                    <section key={groupe.titre} aria-label={groupe.titre} className="flex flex-col gap-3">
                        <h3 className="text-sm font-semibold text-gray-900">{groupe.titre}</h3>
                        <div className={cn(graphique && 'grid gap-3 lg:grid-cols-[minmax(0,1fr)_minmax(0,3fr)]')}>
                            <div className={cn('grid gap-3', graphique ? 'sm:grid-cols-2 lg:grid-cols-1' : (COLONNES[cartes.length] ?? COLONNES[4]))}>
                                {cartes.map((carte) => {
                                    if (carte.genre) return <CarteGenre key={carte.label} label={carte.label} valeur={carte.valeur} metrics={metrics} />;
                                    const valeur = metrics[carte.valeur];
                                    const pourcent = estPourcent(carte.valeur);
                                    const pastille =
                                        carte.pastille && metrics[carte.pastille.cle] !== undefined
                                            ? `${f(metrics[carte.pastille.cle])} % ${carte.pastille.suffixe}`
                                            : undefined;
                                    const detail = carte.detail?.(metrics, periode);
    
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
                            {graphique}
                        </div>
                    </section>
                );
            })}
        </div>
    );
}
