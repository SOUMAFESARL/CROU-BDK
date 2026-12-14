import { z } from 'zod';

export const MAX_MOTIF_TRANSITION = 5000;

/**
 * Demande de sortie de chambre (`dashboardController::storeDepartureRequest`).
 * Confort de saisie uniquement : le serveur revérifie le préavis, le motif et la chambre active.
 */
export function sortieSchema(dateMin: string, preavisJours: number) {
    return z.object({
        date_sortie_prevue: z
            .string()
            .min(1, 'Choisissez la date de sortie souhaitée.')
            .refine(
                (valeur) => valeur >= dateMin,
                preavisJours > 0 ? `La date de sortie doit être prévue au moins ${preavisJours} jour(s) à l’avance.` : 'La date de sortie ne peut pas être passée.',
            ),
        // Motif proposé ou saisi librement.
        motif: z.string().trim().min(1, 'Choisissez ou saisissez le motif de la sortie.').max(100, 'Le motif ne doit pas dépasser 100 caractères.'),
        observations: z.string().trim(),
        conditions_acceptees: z.boolean().refine((valeur) => valeur, 'Vous devez accepter les conditions de sortie.'),
    });
}

export type Sortie = z.infer<ReturnType<typeof sortieSchema>>;

/** Champs validés à chaque étape de l'assistant de sortie. */
export const CHAMPS_ETAPE_SORTIE: (keyof Sortie)[][] = [['date_sortie_prevue', 'motif'], ['observations'], ['conditions_acceptees']];

/** Soumission du dossier (`DossierController::student`), avec un message facultatif. */
export const transitionSchema = z.object({
    motif: z.string().trim().max(MAX_MOTIF_TRANSITION, `Le message ne doit pas dépasser ${MAX_MOTIF_TRANSITION} caractères.`),
});

export type Transition = z.infer<typeof transitionSchema>;
