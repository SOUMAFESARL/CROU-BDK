import type { Paginated } from '@/types/global';

export type Niveau = 'cite' | 'batiment' | 'chambre';

export type EtatChambre = 'disponible' | 'occupee' | 'reservee' | 'maintenance' | 'hors_service';

/** Compteurs calculés côté serveur (`ParcImmobilierController::agregerChambres`). */
export type Resume = {
    chambres: number;
    disponibles: number;
    occupees: number;
    reservees: number;
    maintenance: number;
    /** Chambres à moitié occupées : au moins un occupant, mais encore des places libres. */
    partielles: number;
    places: number;
    occupants: number;
    categories: Record<string, number>;
};

export type ElementUrls = { edit: string | null; status: string | null; destroy: string | null };

type Base = { id: string; name: string; statut: string; occupation: string | null; urls: ElementUrls };

export type CiteItem = Base & {
    type: 'cite';
    code: string | null;
    responsable: string | null;
    /** Nom seul du responsable (carte), sans le téléphone. */
    responsable_nom: string | null;
    localisation: string | null;
    batiments: number;
    batiments_desactives: number;
    /** Bâtiments de la cité avec leur occupation (panneau de détail). */
    liste_batiments: { id: string; name: string; statut: string; resume: Resume }[];
    resume: Resume;
    /** Carte interactive centrée sur la cité (null sans le droit d'accès à la carte). */
    carte: string | null;
};

export type BatimentItem = Base & {
    type: 'batiment';
    cite: string;
    responsable: string | null;
    responsable_nom: string | null;
    localisation: string | null;
    niveaux: number;
    resume: Resume;
    /** Faux tant que le bâtiment contient des chambres, même non configurées. */
    supprimable: boolean;
};

export type ChambreItem = Base & {
    type: 'chambre';
    etat: EtatChambre | null;
    type_chambre: string | null;
    type_chambre_id: string;
    niveau: number | null;
    capacite: number;
    nb_lits: number;
    superficie: number | null;
    prix: number;
    niveau_confort: string | null;
    pmr: boolean;
    etudiants: { nom: string; matricule: string | null }[];
};

export type ParcItem = CiteItem | BatimentItem | ChambreItem;

export type ContexteElement = { id: string; name: string; statut: string; resume: Resume | null };

/** Détail des KPI (`ParcImmobilierController::detailsIndicateurs`), chargé au clic sur un indicateur. */
export type DetailsIndicateurs = {
    cites: { id: string; name: string; code: string | null; statut: string; batiments: number; resume: Resume }[];
    batiments: { id: string; name: string; cite_id: string | null; cite: string | null; statut: string; resume: Resume }[];
    typesChambre: { name: string; chambres: number; disponibles: number; places: number }[];
    categories: Record<string, number>;
    partielles: number;
};

export type Indicateur = 'cites' | 'batiments' | 'chambres' | 'occupation';

export type ParcProps = {
    niveau: Niveau;
    items: Paginated<ParcItem>;
    plan: ChambreItem[];
    filters: { q: string; etat: EtatChambre | ''; statut: string };
    statutsCite: string[];
    statutsBatiment: string[];
    contexte: { cite: ContexteElement | null; batiment: ContexteElement | null };
    stats: {
        cites: number;
        batiments: number;
        chambres: number;
        disponibles: number;
        occupees: number;
        reservees: number;
        maintenance: number;
        places: number;
        occupants: number;
    };
    detailsIndicateurs?: DetailsIndicateurs;
    typesChambre: { id: string; name: string }[];
    urls: {
        hebergement: string;
        /** Export de la liste affichée (niveau et filtres en cours). */
        exports: { excel?: string; pdf?: string } | null;
        updateChambre: string | null;
        /** Suppression des bâtiments ou des chambres cochés (cité ou bâtiment ouvert, avec le droit de supprimer). */
        destroySelection: string | null;
        create: Partial<Record<Niveau, string>>;
    };
};
