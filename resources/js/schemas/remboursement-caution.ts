import { z } from 'zod';

/**
 * Remboursement de la caution (RemboursementCautionService) : demande de l'étudiant au départ, puis validation,
 * rejet et versement en espèces par le service de l'hébergement. Confort de saisie uniquement : le montant vient du décompte
 * de sortie et le serveur revérifie tout.
 */

/**
 * Demande ou validation du remboursement par l'étudiant (`etudiant\RemboursementCautionController::store` / `valider`) :
 * aucun mode de versement à choisir, l'administration rembourse en espèces.
 */
export const demandeRemboursementSchema = z.object({
    observations: z.string().trim().max(1000, '1 000 caractères maximum.'),
    certification: z.boolean().refine((v) => v, 'Confirmez avoir pris connaissance des conditions du remboursement.'),
});

export type DemandeRemboursement = z.infer<typeof demandeRemboursementSchema>;

/** Validation du montant par le service (`valider`) : commentaire facultatif. */
export const validationSchema = z.object({
    commentaire: z.string().trim().max(1000, '1 000 caractères maximum.'),
});

export type ValidationRemboursement = z.infer<typeof validationSchema>;

/** Rejet de la demande (`rejeter`) : motif communiqué à l'étudiant. */
export const rejetSchema = z.object({
    motif_rejet: z.string().trim().min(1, 'Indiquez le motif du rejet : il est communiqué à l’étudiant.').max(1000, '1 000 caractères maximum.'),
});

export type RejetRemboursement = z.infer<typeof rejetSchema>;

/** Versement de la caution (`verser`), toujours en espèces : n° de bordereau facultatif et date. */
export const versementSchema = (aujourdHui: string) =>
    z.object({
        reference_versement: z.string().trim().max(100, '100 caractères maximum.'),
        date_versement: z
            .string()
            .min(1, 'Indiquez la date du versement.')
            .refine((v) => v <= aujourdHui, 'La date du versement ne peut pas être dans le futur.'),
    });

export type VersementRemboursement = z.infer<ReturnType<typeof versementSchema>>;
