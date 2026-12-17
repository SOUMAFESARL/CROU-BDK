import { zodResolver } from '@hookform/resolvers/zod';
import { Loader2, Save } from 'lucide-react';
import { useEffect } from 'react';
import { Controller, useForm, useWatch } from 'react-hook-form';
import { SignaturePad } from '@/components/etudiant/signature-pad';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Dialog, DialogBody, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Field } from '@/components/ui/field';
import { Textarea } from '@/components/ui/textarea';
import { envoyer } from '@/lib/inertia-form';
import { cn } from '@/lib/utils';
import { traitementAbsenceSchema, type TraitementAbsence, type TypeAbsence } from '@/schemas/absence';

/** Ligne de la liste (admin\...\AbsenceController::index). */
export type AbsenceLigne = {
    id: string;
    numero: string;
    date: string | null;
    etudiant: string | null;
    matricule: string | null;
    /** Numéro de table au bac, donné seulement à défaut de matricule. */
    numero_table: string | null;
    telephone: string | null;
    chambre: string | null;
    batiment: string | null;
    lit: number | null;
    cite: string | null;
    type: TypeAbsence;
    depart: string;
    retour: string;
    duree: string;
    motif: string;
    statut: { code: string; libelle: string; ton: 'success' | 'warning' | 'danger' | 'neutral' | 'info' };
    decideur: string | null;
    decidee_le: string | null;
    /** Motif du rejet ou observation de l'accord. */
    commentaire: string | null;
    /** `traiter` : demande en attente que l'administrateur connecté a le droit de décider. */
    urls: { fiche: string; traiter: string | null; supprimer: string | null };
};

const DECISIONS = [
    ['accorder', 'Accorder et signer'],
    ['rejeter', 'Rejeter la demande'],
] as const;

/** « MAT001 » ou, à défaut de matricule, « N° de table 2501234567 ». */
const identifiant = (ligne: AbsenceLigne) => ligne.matricule ?? (ligne.numero_table && `N° de table ${ligne.numero_table}`);

/** Décision sur une demande d'absence : accord signé à l'écran ou rejet motivé. */
export function TraiterAbsenceDialog({ ligne, decideurs, onClose }: { ligne: AbsenceLigne | null; decideurs: Record<TypeAbsence, string>; onClose: () => void }) {
    const {
        control,
        register,
        handleSubmit,
        reset,
        setValue,
        setError,
        formState: { errors, isSubmitting },
    } = useForm<TraitementAbsence>({ resolver: zodResolver(traitementAbsenceSchema), defaultValues: { commentaire: '', signature: null } });
    const decision = useWatch({ control, name: 'decision' });

    useEffect(() => {
        if (ligne) reset({ decision: undefined, commentaire: '', signature: null });
    }, [ligne, reset]);

    const enregistrer = handleSubmit(async (valeurs) => {
        if (!ligne?.urls.traiter) return;
        await envoyer<TraitementAbsence>(
            ligne.urls.traiter,
            { ...valeurs, signature: valeurs.decision === 'accorder' ? valeurs.signature : null },
            { method: 'put', setError, champs: ['decision', 'commentaire', 'signature'], onSuccess: onClose },
        );
    });

    return (
        <Dialog open={ligne !== null} onOpenChange={(ouvert) => !ouvert && !isSubmitting && onClose()}>
            <DialogContent className="max-w-2xl">
                <form onSubmit={enregistrer} noValidate className="flex min-h-0 flex-col">
                    <DialogHeader>
                        <DialogTitle>Traiter la demande {ligne?.numero}</DialogTitle>
                        <DialogDescription>{[ligne?.etudiant, ligne && identifiant(ligne)].filter(Boolean).join(' · ')}</DialogDescription>
                    </DialogHeader>
                    <DialogBody className="space-y-4">
                        {ligne && (
                            <dl className="grid gap-x-6 gap-y-2 rounded-brand bg-surface p-3 text-sm sm:grid-cols-2">
                                <Info libelle="Départ" valeur={ligne.depart} />
                                <Info libelle="Retour" valeur={ligne.retour} />
                                <Info libelle="Durée" valeur={ligne.duree} />
                                <Info
                                    libelle="Logement"
                                    valeur={[ligne.chambre && `Chambre ${ligne.chambre}`, ligne.lit && `Lit ${ligne.lit}`, ligne.batiment, ligne.cite].filter(Boolean).join(' · ') || '—'}
                                />
                                <div className="sm:col-span-2">
                                    <Info libelle="Motif" valeur={ligne.motif} />
                                </div>
                            </dl>
                        )}
                        <fieldset>
                            <legend className="mb-2 text-sm font-medium text-gray-800">
                                Décision <span className="text-red-600">*</span>
                            </legend>
                            <div role="radiogroup" className="grid grid-cols-1 gap-2 sm:grid-cols-2">
                                {DECISIONS.map(([valeur, libelle]) => (
                                    <label
                                        key={valeur}
                                        htmlFor={`absence-decision-${valeur}`}
                                        className={cn(
                                            'flex cursor-pointer items-center gap-2.5 rounded-brand border p-3 text-sm text-gray-900 transition-colors',
                                            decision === valeur ? 'border-primary bg-soft' : 'border-gray-200 hover:bg-surface',
                                        )}
                                    >
                                        <Checkbox
                                            id={`absence-decision-${valeur}`}
                                            role="radio"
                                            checked={decision === valeur}
                                            onCheckedChange={(coche) => coche === true && setValue('decision', valeur, { shouldValidate: true })}
                                            aria-invalid={!!errors.decision || undefined}
                                        />
                                        {libelle}
                                    </label>
                                ))}
                            </div>
                            {errors.decision?.message && (
                                <p role="alert" className="mt-1.5 text-xs font-medium text-red-600">
                                    {errors.decision.message}
                                </p>
                            )}
                        </fieldset>
                        {decision === 'accorder' && ligne && (
                            <Field id="absence-signature" label={`Signature · ${decideurs[ligne.type]}`} required error={errors.signature?.message}>
                                <Controller
                                    control={control}
                                    name="signature"
                                    render={({ field }) => <SignaturePad id="absence-signature" value={field.value} onChange={field.onChange} invalid={!!errors.signature} disabled={isSubmitting} />}
                                />
                            </Field>
                        )}
                        {decision && (
                            <Field
                                id="absence-commentaire"
                                label={decision === 'rejeter' ? 'Motif du rejet' : 'Observation'}
                                required={decision === 'rejeter'}
                                error={errors.commentaire?.message}
                                hint={decision === 'rejeter' ? 'Il figurera sur la fiche de l’étudiant.' : 'Facultatif : elle figurera sur la fiche de l’étudiant.'}
                            >
                                <Textarea id="absence-commentaire" rows={3} invalid={!!errors.commentaire} {...register('commentaire')} />
                            </Field>
                        )}
                    </DialogBody>
                    <DialogFooter>
                        <Button variant="outline" size="sm" className="h-10" onClick={onClose} disabled={isSubmitting}>
                            Annuler
                        </Button>
                        <Button type="submit" size="sm" className="h-10" disabled={isSubmitting || !decision}>
                            {isSubmitting ? <Loader2 className="size-4 animate-spin" aria-hidden /> : <Save className="size-4" aria-hidden />}
                            Enregistrer
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

function Info({ libelle, valeur }: { libelle: string; valeur: string }) {
    return (
        <div className="min-w-0">
            <dt className="text-xs text-muted">{libelle}</dt>
            <dd className="max-h-32 overflow-y-auto break-words whitespace-pre-line text-gray-900">{valeur}</dd>
        </div>
    );
}
