import { z } from 'zod';

export type TypeAbsence = 'courte' | 'longue';

/** Minutes entre deux dates locales `aaaa-mm-jjThh:mm` (lues en UTC : sans effet des changements d'heure du navigateur). */
const minutesEntre = (depart: string, retour: string) => (Date.parse(`${retour}:00Z`) - Date.parse(`${depart}:00Z`)) / 60_000;

/** Type d'absence selon les dates, comme `AbsenceEtudiant::typePour` ; null tant que les dates ne sont pas cohérentes. */
export function typeAbsence(depart: string | undefined, retour: string | undefined, joursCourte: number): TypeAbsence | null {
    if (!depart || !retour || retour <= depart) return null;
    return minutesEntre(depart, retour) <= joursCourte * 1440 ? 'courte' : 'longue';
}

/** Durée en jours et heures (« 3 jours et 5 h »), comme `AbsenceEtudiant::duree`. */
export function dureeAbsence(depart: string, retour: string): string {
    const minutes = minutesEntre(depart, retour);
    const jours = Math.floor(minutes / 1440);
    const heures = Math.floor((minutes % 1440) / 60);
    return [jours && `${jours} jour${jours > 1 ? 's' : ''}`, heures && `${heures} h`].filter(Boolean).join(' et ') || `${minutes % 60} min`;
}

/**
 * Demande d'autorisation d'absence (`etudiant\AbsenceController::store`). Confort de saisie uniquement : le serveur
 * revérifie les dates, le logement et le type d'absence.
 */
export function demandeAbsenceSchema(maintenant: string, joursCourte: number) {
    return z
        .object({
            type: z.string().min(1, 'Choisissez le type d’absence.'),
            date_depart: z.string().min(1, 'Indiquez la date et l’heure de départ.'),
            date_retour: z.string().min(1, 'Indiquez la date et l’heure de retour.'),
            motif: z.string().trim().min(1, 'Indiquez le motif de votre absence.'),
        })
        .superRefine((valeurs, ctx) => {
            if (valeurs.date_depart && valeurs.date_depart <= maintenant) {
                ctx.addIssue({ code: 'custom', path: ['date_depart'], message: 'Le départ doit être postérieur à maintenant : la demande se fait avant l’absence.' });
            }
            if (valeurs.date_depart && valeurs.date_retour && valeurs.date_retour <= valeurs.date_depart) {
                ctx.addIssue({ code: 'custom', path: ['date_retour'], message: 'Le retour doit être postérieur au départ.' });
            }
            // Le type choisi désigne le décideur : il doit correspondre aux dates.
            const type = typeAbsence(valeurs.date_depart, valeurs.date_retour, joursCourte);
            if (valeurs.type && type && type !== valeurs.type) {
                ctx.addIssue({
                    code: 'custom',
                    path: ['date_retour'],
                    message:
                        type === 'longue'
                            ? 'Ces dates dépassent 2 semaines : avancez le retour ou choisissez « Plus de 2 semaines ».'
                            : 'Ces dates ne dépassent pas 2 semaines : reculez le retour ou choisissez « Moins de 2 semaines ».',
                });
            }
        });
}

export type DemandeAbsence = z.infer<ReturnType<typeof demandeAbsenceSchema>>;

/** Champs de chaque étape de l'assistant étudiant (la seconde est la vérification). */
export const CHAMPS_ETAPE_ABSENCE: (keyof DemandeAbsence)[][] = [['type', 'date_depart', 'date_retour', 'motif'], []];

/** Décision sur une demande (`admin\...\AbsenceController::traiter`) : signature pour accorder, motif pour rejeter. */
export const traitementAbsenceSchema = z
    .object({
        decision: z.enum(['accorder', 'rejeter'], { error: 'Choisissez la décision.' }),
        commentaire: z.string().trim(),
        signature: z.string().nullable(),
    })
    .superRefine((valeurs, ctx) => {
        if (valeurs.decision === 'rejeter' && !valeurs.commentaire) {
            ctx.addIssue({ code: 'custom', path: ['commentaire'], message: 'Indiquez le motif du rejet : il figurera sur la fiche de l’étudiant.' });
        }
        if (valeurs.decision === 'accorder' && !valeurs.signature) {
            ctx.addIssue({ code: 'custom', path: ['signature'], message: 'Signez pour accorder l’autorisation d’absence.' });
        }
    });

export type TraitementAbsence = z.infer<typeof traitementAbsenceSchema>;

/** Suppression d'une demande (`admin\...\AbsenceController::destroy`) : motif obligatoire. */
export const suppressionAbsenceSchema = z.object({
    motif: z.string().trim().min(1, 'Indiquez le motif de la suppression.'),
});

export type SuppressionAbsence = z.infer<typeof suppressionAbsenceSchema>;
