/** Dossier complet d'un étudiant (`App\Services\DossierEtudiant`). Un bloc `null` n'est pas consultable par l'agent. */

export type Statut = { libelle: string; ton: 'success' | 'neutral' | 'warning' | 'danger' | 'info' };

export type Logement = { residence: string | null; batiment: string | null; chambre: string | null; lit: number | null };

export type Identite = {
    civilite: string | null;
    date_naissance: string | null;
    lieu_naissance: string | null;
    nationalite: string | null;
    telephones: string | null;
    emails: string | null;
    piece: string | null;
    expiration_piece: string | null;
    groupe_sanguin: string | null;
    sante: string | null;
    region: string | null;
    ville: string | null;
    adresse: string | null;
    distance: number | null;
    tuteur: string | null;
};

export type Demande = {
    id: string;
    numero: string | null;
    campagne: string | null;
    volet: string | null;
    date: string | null;
    niveau: string | null;
    etat: string | null;
    /** Recevable, irrecevable, dérogée… ; null : l'état du dossier (brouillon, annulé…) tient lieu de statut. */
    statut: Statut | null;
    fiche: string | null;
};

export type DocumentDepose = { id: string; type: string; demande: string | null; date: string | null; statut: Statut; motif: string | null; url: string | null };

export type Reclamation = {
    id: string;
    numero: string | null;
    campagne: string | null;
    date: string | null;
    motif: string | null;
    statut: Statut;
    reponse: string | null;
    traitee_le: string | null;
};

export type Deliberation = {
    id: string;
    annee: string | null;
    filiere: string | null;
    niveau: string | null;
    rang: number | string | null;
    moyenne: number | string | null;
    credits: number | string | null;
};

export type Sejour = {
    id: string;
    campagne: string | null;
    logement: Logement;
    type_chambre: string | null;
    /** Chambres successives après réaffectation ou permutation, de la première à la dernière ; vide sans changement. */
    chambres: { logement: Logement; type_chambre: string | null; changement: string | null; date: string | null }[];
    attribution: string | null;
    debut: string | null;
    fin: string | null;
    statut: Statut;
    contrat_approuve_le: string | null;
    rendez_vous: string | null;
    contrat: string | null;
};

/** Mois de loyer impayé, ou paiement encaissé (loyer, avance, caution…). */
export type LigneLoyer = {
    id: string;
    /** null : mois sans paiement enregistré. */
    numero: string | null;
    /** Date du paiement ; échéance pour un mois impayé. */
    date: string | null;
    type: { code: string; libelle: string };
    mois: string | null;
    methode: string | null;
    montant: number | null;
    paye: boolean;
    recu: string | null;
};

export type Loyers = { lignes: LigneLoyer[]; reste: number; en_retard: number; encaisse: number };

export type Remboursement = {
    id: string;
    reference: string | null;
    date: string | null;
    statut: Statut;
    du: number;
    verse: number | null;
    verse_le: string | null;
    motif_rejet: string | null;
    recu: string | null;
};

export type Caution = { versee: number; remboursee: number; detenue: number; remboursements: Remboursement[] | null };

export type SanctionDossier = {
    id: string;
    numero: string | null;
    type: string;
    /** Sanction collective : « Toute la chambre », « Tout le bâtiment », « Toute la cité ». */
    portee: string | null;
    date: string | null;
    debut: string | null;
    fin: string | null;
    motif: string | null;
    faits: string | null;
    /** Points réellement retirés ; null pour une sanction collective. */
    points: number | null;
    statut: Statut;
};

export type Incident = {
    id: string;
    numero: string | null;
    date: string | null;
    /** L'étudiant a signalé l'incident ; sinon il y est mis en cause. */
    declarant: boolean;
    nature: string | null;
    description: string | null;
    lieu: string | null;
    confidentiel: boolean;
    gravite: Statut;
    statut: Statut;
    decision: string | null;
};

export type Discipline = { note: number; initiale: number; sanctions: SanctionDossier[]; incidents: Incident[] };

export type Absence = {
    id: string;
    numero: string | null;
    depart: string;
    retour: string;
    duree: string;
    motif: string | null;
    statut: Statut;
    commentaire: string | null;
    fiche: string | null;
};

export type ReaffectationDossier = {
    id: string;
    numero: string | null;
    date: string | null;
    type: string;
    motif: string | null;
    depart: string | null;
    arrivee: string | null;
    avec: string | null;
    statut: Statut;
    commentaire: string | null;
};

export type Signalement = {
    id: string;
    numero: string | null;
    date: string | null;
    titre: string;
    categorie: string;
    priorite: Statut;
    statut: Statut;
    resolu_le: string | null;
    url: string | null;
};

export type Sorties = {
    etats: { id: string; type: string; date: string | null; logement: Logement; observation: string | null; pdf: string | null }[];
    demandes: {
        id: string;
        date: string | null;
        sortie: string | null;
        logement: Logement;
        motif: string | null;
        statut: Statut;
        motif_decision: string | null;
        decompte: { retenues: number; a_restituer: number; solde_debiteur: number; pdf: string | null } | null;
    }[];
};

export type Blocs = {
    identite: Identite | null;
    demandes: Demande[] | null;
    documents: DocumentDepose[] | null;
    reclamations: Reclamation[] | null;
    deliberations: Deliberation[] | null;
    sejours: Sejour[] | null;
    loyers: Loyers | null;
    caution: Caution | null;
    discipline: Discipline | null;
    absences: Absence[] | null;
    reaffectations: ReaffectationDossier[] | null;
    maintenance: Signalement[] | null;
    sorties: Sorties | null;
};
