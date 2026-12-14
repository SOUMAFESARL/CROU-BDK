import { z } from 'zod';
import { CHIFFRES_TELEPHONE, MESSAGE_TELEPHONE } from '@/lib/telephone';

/**
 * Remboursement de la caution (RemboursementCautionService) : demande de l'étudiant au départ, puis validation,
 * rejet et versement par le service de l'hébergement. Confort de saisie uniquement : le montant vient du décompte
 * de sortie et le serveur revérifie tout.
 */

export const MODES_MOBILES = ['orange_money', 'mtn_money', 'moov_money'];

/** RIB sans espaces : 20 à 34 lettres et chiffres (aligné sur la règle serveur). */
export const ribNormalise = (valeur: string) => valeur.replace(/\s+/g, '').toUpperCase();

/** Demande de l'étudiant (`etudiant\RemboursementCautionController::store`). */
export const demandeRemboursementSchema = z
    .object({
        mode_versement: z.string().min(1, 'Choisissez comment vous souhaitez être remboursé.'),
        telephone_versement: z.string().trim(),
        titulaire: z.string().trim().max(150, '150 caractères maximum.'),
        banque: z.string().trim().max(150, '150 caractères maximum.'),
        rib: z.string().trim(),
        observations: z.string().trim().max(1000, '1 000 caractères maximum.'),
        certification: z.boolean().refine((v) => v, 'Certifiez l’exactitude des informations de versement.'),
    })
    .superRefine((v, ctx) => {
        const mobile = MODES_MOBILES.includes(v.mode_versement);
        if (mobile) {
            if (!v.telephone_versement) ctx.addIssue({ code: 'custom', path: ['telephone_versement'], message: 'Indiquez le numéro Mobile Money qui recevra le remboursement.' });
            else if (v.telephone_versement.replace(/\D/g, '').length !== CHIFFRES_TELEPHONE) ctx.addIssue({ code: 'custom', path: ['telephone_versement'], message: MESSAGE_TELEPHONE });
        }
        if (v.mode_versement && v.mode_versement !== 'especes' && !v.titulaire) {
            ctx.addIssue({ code: 'custom', path: ['titulaire'], message: 'Indiquez le nom du titulaire du compte.' });
        }
        if (v.mode_versement === 'virement') {
            if (!v.banque) ctx.addIssue({ code: 'custom', path: ['banque'], message: 'Indiquez le nom de votre banque.' });
            if (!v.rib) ctx.addIssue({ code: 'custom', path: ['rib'], message: 'Indiquez votre RIB.' });
            else if (!/^[A-Z0-9]{20,34}$/.test(ribNormalise(v.rib))) ctx.addIssue({ code: 'custom', path: ['rib'], message: 'Le RIB doit contenir de 20 à 34 lettres et chiffres.' });
        }
    });

export type DemandeRemboursement = z.infer<typeof demandeRemboursementSchema>;

/** Champs de chaque étape de l'assistant : mode, coordonnées, confirmation. */
export const CHAMPS_ETAPE_REMBOURSEMENT: (keyof DemandeRemboursement)[][] = [
    ['mode_versement'],
    ['telephone_versement', 'titulaire', 'banque', 'rib', 'observations'],
    ['certification'],
];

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

/** Versement de la caution (`verser`). */
export const versementSchema = (aujourdHui: string) =>
    z
        .object({
            mode_reglement: z.string().min(1, 'Choisissez le mode de versement.'),
            reference_versement: z.string().trim().max(100, '100 caractères maximum.'),
            date_versement: z
                .string()
                .min(1, 'Indiquez la date du versement.')
                .refine((v) => v <= aujourdHui, 'La date du versement ne peut pas être dans le futur.'),
        })
        .superRefine((v, ctx) => {
            if (v.mode_reglement && v.mode_reglement !== 'especes' && !v.reference_versement) {
                ctx.addIssue({ code: 'custom', path: ['reference_versement'], message: 'Indiquez la référence de la transaction ou du virement.' });
            }
        });

export type VersementRemboursement = z.infer<ReturnType<typeof versementSchema>>;
