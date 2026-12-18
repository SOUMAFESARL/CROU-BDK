import type { Paginated } from '@/types/global';
import type { EtatCriteres, Volet } from './criteres';

export type StatutCampagne = 'active' | 'planifier' | 'terminer';
export type FiltreCampagne = 'tous' | StatutCampagne;
/** Filtre par état de la campagne (échéance des contrats) ; vide : tous les états. */
export type FiltreCloture = '' | 'en_cours' | 'cloturee';

export const NIVEAUX = {
    L1: 'Licence 1',
    L2: 'Licence 2',
    L3: 'Licence 3',
    M1: 'Master 1',
    M2: 'Master 2',
    D1: 'Doctorat 1',
    D2: 'Doctorat 2',
    D3: 'Doctorat 3',
} as const;

export type Niveau = keyof typeof NIVEAUX;

/** Types d'admission proposés par une campagne (au moins admission ou réadmission). */
export const TYPES_ADMISSION = [
    { name: 'admission', label: 'Admission', description: 'Premières demandes de logement' },
    { name: 'readmission', label: 'Réadmission', description: 'Étudiants déjà logés qui renouvellent' },
    { name: 'internationnaux', label: 'Étudiants internationaux', description: 'Ouvrir la campagne aux étudiants étrangers' },
] as const;

/** Type de campagne choisi dans le formulaire ; enregistré dans les colonnes `admission` et `readmission`. */
export const TYPES_CAMPAGNE = [
    { value: 'admission', label: 'Admission', description: 'Premières demandes de logement' },
    { value: 'readmission', label: 'Réadmission', description: 'Étudiants déjà logés qui renouvellent' },
    { value: 'admission_readmission', label: 'Admission et réadmission', description: 'Nouvelles demandes et renouvellements' },
] as const;

export type TypeCampagne = (typeof TYPES_CAMPAGNE)[number]['value'];

/** Conditions oui / non de la campagne. */
export const CONDITIONS = [
    { name: 'redoublement', label: 'Redoublants autorisés', description: 'Les étudiants redoublants peuvent postuler' },
    { name: 'pmr', label: 'Étudiants PMR', description: 'Accepter les étudiants à mobilité réduite' },
    { name: 'is_participate', label: 'Vie en résidence', description: 'Participer aux activités organisées par le CROU Bondoukou' },
    { name: 'is_discipline', label: 'Étudiant discipliné', description: 'N’avoir causé aucun trouble à l’ordre ou à la discipline' },
] as const;

export type Condition = (typeof TYPES_ADMISSION)[number]['name'] | (typeof CONDITIONS)[number]['name'];

/** État de la campagne, d'après l'échéance des contrats (distinct de la période de dépôt). */
export const ETATS_CAMPAGNE = {
    en_cours: { label: 'En cours', variant: 'info' },
    cloturee: { label: 'Clôturée', variant: 'neutral' },
} as const;

export const STATUTS_CAMPAGNE: Record<StatutCampagne, { label: string; variant: 'success' | 'info' | 'neutral' }> = {
    active: { label: 'Active', variant: 'success' },
    planifier: { label: 'Planifiée', variant: 'info' },
    terminer: { label: 'Terminée', variant: 'neutral' },
};

export type CampagneItem = {
    id: string;
    annee: string;
    /** Vide pour les campagnes créées avant l'ajout du libellé. */
    libelle: string | null;
    description: string | null;
    statut: StatutCampagne | string | null;
    periode_debut: string | null;
    periode_fin: string | null;
    /** Échéance des contrats (fin de l'occupation des chambres) ; null pour une campagne antérieure non renseignée. */
    date_echeance_contrat: string | null;
    /** Campagne clôturée depuis la liste ou échéance des contrats dépassée (en cours sinon). */
    cloturee: boolean;
    /** Clôture depuis la liste (fin des séjours) : date, motif et libérations de chambre enregistrées ; null sinon. */
    cloture: { date: string; motif: string; liberations: number } | null;
    /** Résidents en séjour au titre de la campagne (libérations enregistrées à la clôture). */
    sejours_actifs: number;
    /** Date de la validation automatique en lot ; null = chaque dossier est décidé dès sa réception. */
    date_validation_auto: string | null;
    /** Lien « Faire une demande d'hébergement » masqué sur la page de connexion étudiant (dates inchangées). */
    lien_demande_masque: boolean;
    /** Suspension de la campagne (null : non suspendue) ; elle désactive le lien de la page de connexion. */
    suspension: { date: string; motif: string } | null;
    /** Terminaison avant la date de clôture prévue, pour publier les listes définitives (null sinon). */
    terminaison: { date: string; motif: string } | null;
    criteres: {
        moyenne_min: number | null;
        pourcentage_validate: number | null;
        distance_min: number | null;
        /** Âge maximum par niveau, seulement les niveaux renseignés. */
        ages: Partial<Record<Niveau, number>>;
    };
    conditions: Record<Condition, boolean>;
    residences: { name: string; places: number }[];
    documents: string[];
    /** État des critères de chaque volet (null : volet fermé par la campagne). */
    criteres_etat: Record<Volet, EtatCriteres | null>;
    /** Actions autorisées pour l'administrateur connecté (null = non autorisée). */
    urls: {
        edit: string | null;
        destroy: string | null;
        /** Page « Critères de la campagne » (niveaux admission et/ou réadmission selon le type). */
        criteres: string | null;
        /** Affiche ou masque le lien de demande de la page de connexion (PATCH `masque`). */
        lienDemande: string | null;
        /** Suspension (PATCH `motif`, `periode_fin` facultative) : null si la campagne est suspendue, terminée ou sans droit. */
        suspendre: string | null;
        /** Reprise d'une campagne suspendue (PATCH). */
        reprendre: string | null;
        /** Clôture : fin des séjours (PATCH `motif`, `date_sortie_prevue`) ; null avant la fin des dépôts, après la clôture ou sans droit. */
        cloturer: string | null;
    };
};

export type CampagnesProps = {
    campagnes: Paginated<CampagneItem>;
    stats: { active: number; planifier: number; terminer: number; total: number };
    etat: FiltreCampagne;
    /** Recherche (libellé, année, description), année universitaire et état de la campagne, appliqués côté serveur. */
    filters: { q: string; annee: string; cloture: FiltreCloture };
    /** Années universitaires des campagnes existantes, la plus récente d'abord. */
    annees: string[];
    /** Motifs de clôture proposés (paramètres de clôture des départs) ; saisie libre possible. */
    motifsCloture: string[];
    urls: {
        hebergement: string;
        admissions: string | null;
        /** Onglet « Décision de la commission » (demandes validées ou mises en attente depuis les listes provisoires). */
        validees: string | null;
        /** Onglet « Listes définitives » (demandes approuvées en commission, depuis les demandes validées ou la file d’attente). */
        definitives: string | null;
        create: string | null;
        filtres: Record<FiltreCampagne, string>;
    };
};

export type ResidenceOption = { id: string; name: string; chambres: number };

export type CreateCampagneProps = {
    residences: ResidenceOption[];
    /** Documents actifs (et ceux déjà liés en modification) ; `requis` : pièce obligatoire pour l'étudiant. */
    documents: { id: string; name: string; requis: boolean }[];
    /** Ordre d'affichage proposé pour un document ajouté depuis l'assistant. */
    ordreDocumentSuivant: number;
    urls: {
        hebergement: string;
        index: string;
        submit: string | null;
        /** Ajout d'un document à fournir sans quitter l'assistant (null sans le droit de paramétrage). */
        documentStore: string | null;
    };
};

/** Valeurs saisies dans l'assistant (dates `aaaa-mm-jj`, identifiants des cités et documents). */
export type CampagneFormValues = {
    libelle: string;
    annee_campagne: string;
    /** Vide pour une campagne antérieure dont le public n'a pas été renseigné. */
    type: TypeCampagne | '';
    description: string;
    periode_debut: string;
    periode_fin: string;
    /** Échéance des contrats : la campagne est clôturée le lendemain. */
    date_echeance_contrat: string;
    residences: string[];
    documents: string[];
};

export type EditCampagneProps = CreateCampagneProps & {
    campagne: CampagneFormValues & { id: string };
    /** Dossiers (demandes, attributions, dérogations) déjà rattachés à la campagne. */
    dossiers: number;
    /** Demandes déjà déposées : la date d'ouverture n'est alors plus modifiable. */
    demandes: number;
};

/** `aaaa-mm-jj` → `jj/mm/aaaa` (sans passer par Date, donc sans décalage de fuseau). */
export const formatDate = (iso: string | null | undefined) => {
    if (!iso) return '—';
    const [annee, mois, jour] = iso.slice(0, 10).split('-');
    return jour && mois && annee ? `${jour}/${mois}/${annee}` : '—';
};

/** Nombre de jours d'une période, bornes incluses. */
export const dureeJours = (debut: string | null, fin: string | null) => {
    if (!debut || !fin) return null;
    const jours = Math.round((Date.parse(fin.slice(0, 10)) - Date.parse(debut.slice(0, 10))) / 86_400_000);
    return Number.isFinite(jours) ? jours + 1 : null;
};

export const nomCampagne = (campagne: Pick<CampagneItem, 'libelle' | 'annee'>) => campagne.libelle || `Campagne ${campagne.annee}`;

export const typeCampagne = (conditions: CampagneItem['conditions']) =>
    conditions.admission && conditions.readmission ? 'Admission et réadmission' : conditions.admission ? 'Admission' : conditions.readmission ? 'Réadmission' : '—';
