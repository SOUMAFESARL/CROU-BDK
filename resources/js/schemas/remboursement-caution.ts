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

/** Refus du montant par l'étudiant (`refuser`) : motif transmis au service, qui réexamine le dossier. */
export const refusSchema = z.object({
    motif_refus: z.string().trim().min(1, 'Indiquez pourquoi vous refusez ce montant.').max(1000, '1 000 caractères maximum.'),
});

export type RefusRemboursement = z.infer<typeof refusSchema>;

/** Validation du montant par le service (`valider`) : commentaire facultatif. */
export const validationSchema = z.object({
    commentaire: z.string().trim().max(1000, '1 000 caractères maximum.'),
});

export type ValidationRemboursement = z.infer<typeof validationSchema>;

/** Correction des retenues du décompte (`corriger`) : de zéro au montant d'origine, justification obligatoire. */
export const correctionSchema = z.object({
    lignes: z.array(
        z
            .object({ montant: z.string().trim(), initial: z.number() })
            .refine((l) => l.montant !== '' && Number(l.montant) >= 0 && Number(l.montant) <= l.initial, {
                path: ['montant'],
                message: 'Indiquez un montant entre 0 et le montant d’origine.',
            }),
    ),
    justification: z.string().trim().min(1, 'Justifiez la correction : elle est conservée dans l’historique du dossier.').max(1000, '1 000 caractères maximum.'),
});

export type CorrectionRetenues = z.infer<typeof correctionSchema>;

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
