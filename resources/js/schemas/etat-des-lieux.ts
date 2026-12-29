import { z } from "zod";

export const ETATS = [
    { code: "bon", libelle: "Bon", ton: "success" },
    { code: "moyen", libelle: "Moyen", ton: "warning" },
    { code: "mauvais", libelle: "Mauvais", ton: "danger" },
] as const;

export type Etat = (typeof ETATS)[number]["code"];

/** Éléments proposés pour une nouvelle pièce (l'étudiant peut les renommer, en ajouter ou en retirer). */
export const ELEMENTS_PAR_DEFAUT = ["Sol", "Murs", "Plafond", "Fenêtres", "Porte", "Électricité", "Équipements"];

export const PIECES_PAR_DEFAUT = ["Chambre", "Cuisine", "Salle de bain"];

/** Équipement fourni avec la chambre de l'étudiant : de base (type de chambre) ou affecté ensuite (EquipementsChambreEdl). */
export type EquipementFourni = { libelle: string; categorie: string | null };

/** Clé de comparaison d'un libellé, comme `EquipementBase::cle` (sans casse, accents, apostrophes ni tirets). */
export const cleLibelle = (libelle: string) =>
    libelle
        .replace(/[’'-]/g, " ")
        .normalize("NFD")
        .replace(/[\u0300-\u036f]/g, "")
        .toLowerCase()
        .replace(/\s+/g, " ")
        .trim();

/**
 * Pièce de rangement d'un équipement fourni : sa catégorie ; sans catégorie, « Équipements » (ou « Autres
 * équipements » quand d'autres équipements de la chambre ont une catégorie).
 */
export const pieceDeLEquipement = (equipement: EquipementFourni, equipements: EquipementFourni[]) =>
    equipement.categorie || (equipements.some((e) => e.categorie) ? "Autres équipements" : "Équipements");

/**
 * Pièces proposées pour un nouvel état des lieux d'entrée : sans équipement fourni, les pièces et éléments par
 * défaut ; sinon uniquement les équipements fournis (type de chambre et affectations), une pièce par catégorie.
 */
export function piecesProposees(equipements: EquipementFourni[]): { nom: string; elements: { nom: string; fourni: boolean }[] }[] {
    if (!equipements.length) {
        return PIECES_PAR_DEFAUT.map((nom) => ({ nom, elements: ELEMENTS_PAR_DEFAUT.map((n) => ({ nom: n, fourni: false })) }));
    }
    const pieces: { nom: string; elements: { nom: string; fourni: boolean }[] }[] = [];
    equipements.forEach((equipement) => {
        const nom = pieceDeLEquipement(equipement, equipements);
        let piece = pieces.find((p) => cleLibelle(p.nom) === cleLibelle(nom));
        if (!piece) {
            piece = { nom, elements: [] };
            pieces.push(piece);
        }
        piece.elements.push({ nom: equipement.libelle, fourni: true });
    });
    return pieces;
}

/** Limite de `EdlPhotoService` : 6 photos générales par pièce. */
export const MAX_PHOTOS_PIECE = 6;

/** Date du jour `aaaa-mm-jj` (heure locale). */
export const aujourdHui = () => {
    const d = new Date();
    return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, "0")}-${String(d.getDate()).padStart(2, "0")}`;
};

const element = z
    .object({
        nom: z.string().trim().min(1, "Nommez l’élément.").max(255, "255 caractères maximum."),
        /** Vide tant que l'étudiant n'a pas choisi (refusé). */
        etat: z
            .enum(["bon", "moyen", "mauvais"])
            .nullable()
            .refine((v) => v !== null, "Indiquez l’état de l’élément."),
        observation: z.string().max(2000, "2 000 caractères maximum."),
        /** Chemin déjà enregistré ou image `data:` à téléverser. */
        photo: z.string().nullable(),
        /** Équipement fourni avec la chambre : libellé imposé, élément non retirable (non envoyé). */
        fourni: z.boolean().optional(),
    })
    // Même règle que dashboardController::buildData (revérifiée côté serveur).
    .refine((e) => e.etat !== "mauvais" || e.observation.trim() !== "", {
        path: ["observation"],
        message: "Commentaire obligatoire quand l’état est mauvais.",
    });

/** Pièces d'un constat (entrée saisie par l'étudiant ou sortie établie par le CROU). */
export const piecesSchema = z
    .array(
        z.object({
            nom: z.string().trim().min(1, "Nommez la pièce.").max(255, "255 caractères maximum."),
            photos: z.array(z.string()).max(MAX_PHOTOS_PIECE, `${MAX_PHOTOS_PIECE} photos maximum par pièce.`),
            elements: z.array(element).min(1, "Ajoutez au moins un élément à cette pièce."),
        }),
    )
    .min(1, "Ajoutez au moins une pièce.");

/**
 * État des lieux d'entrée saisi par l'étudiant (dashboardController::storeEdl / updateEdl).
 * Confort de saisie uniquement : le serveur revérifie le verrouillage, la chambre, les photos et les commentaires.
 */
export function entreeSchema(signatureExistante: boolean) {
    return z.object({
        date_etat: z
            .string()
            .min(1, "Indiquez la date de l’état des lieux.")
            .refine((v) => v <= aujourdHui(), "La date ne peut pas être dans le futur."),
        pieces: piecesSchema,
        observation_generale: z.string().max(5000, "5 000 caractères maximum."),
        signature_etudiant: z
            .string()
            .nullable()
            .refine((v) => signatureExistante || !!v, "Signez dans le cadre pour valider l’état des lieux."),
    });
}

export type Entree = z.infer<ReturnType<typeof entreeSchema>>;

/** Valeurs en cours de saisie (état d'un élément encore vide). */
export type EntreeSaisie = z.input<ReturnType<typeof entreeSchema>>;

/** Élément à constater : l'état reste à choisir. */
export const elementVide = (nom = "", fourni = false): EntreeSaisie["pieces"][number]["elements"][number] => ({ nom, etat: null, observation: "", photo: null, fourni });

/**
 * Pièces d'un constat, complétées par les équipements fournis qu'il ne relève pas encore : chacun est ajouté à la
 * pièce de sa catégorie (créée au besoin).
 */
export function avecEquipementsManquants(pieces: EntreeSaisie["pieces"], equipements: EquipementFourni[]): EntreeSaisie["pieces"] {
    const releves = new Set(pieces.flatMap((p) => p.elements.map((e) => cleLibelle(e.nom))));
    const completes = pieces.map((piece) => ({ ...piece, elements: [...piece.elements] }));
    equipements
        .filter((equipement) => !releves.has(cleLibelle(equipement.libelle)))
        .forEach((equipement) => {
            const nom = pieceDeLEquipement(equipement, equipements);
            let piece = completes.find((p) => cleLibelle(p.nom) === cleLibelle(nom));
            if (!piece) {
                piece = { nom, photos: [], elements: [] };
                completes.push(piece);
            }
            piece.elements.push(elementVide(equipement.libelle, true));
        });
    return completes;
}

/** Champs validés à chaque étape de l'assistant. */
export const CHAMPS_ETAPE: (keyof Entree)[][] = [
    ["date_etat"],
    ["pieces"],
    ["observation_generale", "signature_etudiant"],
];

/** Signature de l'état des lieux de sortie établi par le CROU. */
export const signatureSortieSchema = z.object({
    signature_etudiant: z.string().nullable().refine((v) => !!v, "Signez dans le cadre pour valider l’état des lieux de sortie."),
    lu: z.literal(true, "Confirmez avoir pris connaissance des constatations."),
});

export type SignatureSortie = z.infer<typeof signatureSortieSchema>;
