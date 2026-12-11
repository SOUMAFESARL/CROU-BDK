import { z } from 'zod';

export const MAX_DETAILS_REAFFECTATION = 2000;
export const MIN_DETAILS_REAFFECTATION = 10;
export const MAX_PRECISION_MOTIF = 150;

const details = z
    .string()
    .trim()
    .min(1, 'Expliquez votre situation.')
    .min(MIN_DETAILS_REAFFECTATION, `Expliquez votre situation en au moins ${MIN_DETAILS_REAFFECTATION} caractères.`)
    .max(MAX_DETAILS_REAFFECTATION, `L’explication ne doit pas dépasser ${MAX_DETAILS_REAFFECTATION} caractères.`);

/**
 * Demande de réaffectation ou de permutation depuis l'espace étudiant (`etudiant\ReaffectationController::store`).
 * Confort de saisie uniquement : le serveur revérifie la chambre, l'autre étudiant et les règles d'attribution.
 */
export function demandeReaffectationSchema(motifs: readonly string[], dateMin: string) {
    return z
        .object({
            type: z.enum(['reaffectation', 'permutation'], { error: 'Choisissez le type de demande.' }),
            motif: z.string().refine((valeur) => motifs.includes(valeur), 'Choisissez le motif de la demande.'),
            motif_precision: z.string().trim().max(MAX_PRECISION_MOTIF, `La précision du motif ne doit pas dépasser ${MAX_PRECISION_MOTIF} caractères.`),
            prise_en_charge: z.enum(['immediate', 'date'], { error: 'Indiquez quand vous souhaitez changer de chambre.' }),
            date_souhaitee: z.string(),
            details,
            matricule_tiers: z.string().trim().max(50, 'Le matricule ne doit pas dépasser 50 caractères.'),
            engagement: z.boolean().refine((valeur) => valeur, 'Vous devez certifier l’exactitude des informations fournies.'),
        })
        .superRefine((valeurs, ctx) => {
            if (valeurs.motif === 'autre' && !valeurs.motif_precision) {
                ctx.addIssue({ code: 'custom', path: ['motif_precision'], message: 'Précisez le motif de la demande.' });
            }
            if (valeurs.prise_en_charge === 'date') {
                if (!valeurs.date_souhaitee) ctx.addIssue({ code: 'custom', path: ['date_souhaitee'], message: 'Choisissez la date de prise en charge souhaitée.' });
                else if (valeurs.date_souhaitee < dateMin)
                    ctx.addIssue({ code: 'custom', path: ['date_souhaitee'], message: 'La date de prise en charge doit être postérieure à aujourd’hui.' });
            }
            if (valeurs.type === 'permutation' && !valeurs.matricule_tiers) {
                ctx.addIssue({ code: 'custom', path: ['matricule_tiers'], message: 'Indiquez le matricule de l’étudiant avec qui vous souhaitez permuter.' });
            }
        });
}

export type DemandeReaffectation = z.infer<ReturnType<typeof demandeReaffectationSchema>>;

/** Champs de chaque étape de l'assistant étudiant. */
export const CHAMPS_ETAPE_REAFFECTATION: (keyof DemandeReaffectation)[][] = [
    ['type', 'motif', 'motif_precision', 'prise_en_charge', 'date_souhaitee'],
    ['details', 'matricule_tiers'],
    ['engagement'],
];

/** Réponse du second étudiant à une demande de permutation (`etudiant\ReaffectationController::repondre`). */
export const reponsePermutationSchema = z.object({
    commentaire: z.string().trim().max(1000, 'Le commentaire ne doit pas dépasser 1 000 caractères.'),
});

export type ReponsePermutation = z.infer<typeof reponsePermutationSchema>;

/** Décision du service sur une demande (`admin\...\ReaffectationController::traiter`). */
export function traitementReaffectationSchema(permutation: boolean) {
    return z
        .object({
            decision: z.enum(['valider', 'rejeter'], { error: 'Choisissez la décision.' }),
            commentaire: z.string().trim().max(2000, 'Le commentaire ne doit pas dépasser 2 000 caractères.'),
            chambre_id: z.string(),
            numero_lit: z.string(),
        })
        .superRefine((valeurs, ctx) => {
            if (valeurs.decision === 'rejeter' && !valeurs.commentaire) {
                ctx.addIssue({ code: 'custom', path: ['commentaire'], message: 'Indiquez le motif du rejet : il sera communiqué à l’étudiant.' });
            }
            if (valeurs.decision === 'valider' && !permutation && !valeurs.chambre_id) {
                ctx.addIssue({ code: 'custom', path: ['chambre_id'], message: 'Choisissez la nouvelle chambre.' });
            }
        });
}

export type TraitementReaffectation = z.infer<ReturnType<typeof traitementReaffectationSchema>>;

/** Réaffectation ou permutation décidée directement par le service (`admin\...\ReaffectationController::store`). */
export const nouvelleReaffectationSchema = z
    .object({
        type: z.enum(['reaffectation', 'permutation'], { error: 'Choisissez le type d’opération.' }),
        motif: z.enum(['sante', 'conflit', 'autre'], { error: 'Choisissez le motif.' }),
        motif_precision: z.string().trim().max(MAX_PRECISION_MOTIF, `La précision du motif ne doit pas dépasser ${MAX_PRECISION_MOTIF} caractères.`),
        details: z
            .string()
            .trim()
            .min(1, 'Décrivez la situation : elle sera gardée dans l’historique.')
            .min(MIN_DETAILS_REAFFECTATION, `Décrivez la situation en au moins ${MIN_DETAILS_REAFFECTATION} caractères.`)
            .max(MAX_DETAILS_REAFFECTATION, `La description ne doit pas dépasser ${MAX_DETAILS_REAFFECTATION} caractères.`),
        etudiant_id: z.string().min(1, 'Choisissez le résident.'),
        etudiant_tiers_id: z.string(),
        chambre_id: z.string(),
        numero_lit: z.string(),
    })
    .superRefine((valeurs, ctx) => {
        if (valeurs.motif === 'autre' && !valeurs.motif_precision) {
            ctx.addIssue({ code: 'custom', path: ['motif_precision'], message: 'Précisez le motif.' });
        }
        if (valeurs.type === 'permutation') {
            if (!valeurs.etudiant_tiers_id) ctx.addIssue({ code: 'custom', path: ['etudiant_tiers_id'], message: 'Choisissez le second résident.' });
            else if (valeurs.etudiant_tiers_id === valeurs.etudiant_id)
                ctx.addIssue({ code: 'custom', path: ['etudiant_tiers_id'], message: 'Choisissez un second résident, différent du premier.' });
        }
        if (valeurs.type === 'reaffectation' && !valeurs.chambre_id) {
            ctx.addIssue({ code: 'custom', path: ['chambre_id'], message: 'Choisissez la nouvelle chambre.' });
        }
    });

export type NouvelleReaffectation = z.infer<typeof nouvelleReaffectationSchema>;

/** Champs de chaque étape de la fenêtre « Nouvelle réaffectation » (admin). */
export const CHAMPS_ETAPE_NOUVELLE: (keyof NouvelleReaffectation)[][] = [['type', 'motif', 'motif_precision', 'etudiant_id'], ['etudiant_tiers_id', 'chambre_id', 'numero_lit'], ['details']];
