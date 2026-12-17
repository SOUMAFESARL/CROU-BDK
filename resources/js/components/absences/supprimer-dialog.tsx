import { zodResolver } from '@hookform/resolvers/zod';
import { Trash2 } from 'lucide-react';
import { useEffect } from 'react';
import { useForm } from 'react-hook-form';
import type { AbsenceLigne } from '@/components/absences/traiter-dialog';
import { ConfirmDialog } from '@/components/feedback/confirm-dialog';
import { Field } from '@/components/ui/field';
import { Textarea } from '@/components/ui/textarea';
import { envoyer } from '@/lib/inertia-form';
import { suppressionAbsenceSchema, type SuppressionAbsence } from '@/schemas/absence';

/** Suppression d'une demande d'absence : le motif est obligatoire et conservé en base. */
export function SupprimerAbsenceDialog({ ligne, onClose }: { ligne: AbsenceLigne | null; onClose: () => void }) {
    const {
        register,
        handleSubmit,
        reset,
        setError,
        formState: { errors, isSubmitting },
    } = useForm<SuppressionAbsence>({ resolver: zodResolver(suppressionAbsenceSchema), defaultValues: { motif: '' } });

    useEffect(() => {
        if (ligne) reset({ motif: '' });
    }, [ligne, reset]);

    const supprimer = handleSubmit(async (valeurs) => {
        if (!ligne?.urls.supprimer) return;
        await envoyer<SuppressionAbsence>(ligne.urls.supprimer, valeurs, { method: 'delete', setError, champs: ['motif'], onSuccess: onClose });
    });

    return (
        <ConfirmDialog
            open={ligne !== null}
            onOpenChange={(ouvert) => !ouvert && onClose()}
            title="Supprimer cette demande d’absence ?"
            description={`La demande ${ligne?.numero ?? ''} de ${ligne?.etudiant ?? 'l’étudiant'} ne sera plus visible ici. L’étudiant la verra toujours dans son espace, avec le motif de la suppression.`}
            confirmLabel="Supprimer"
            confirmIcon={<Trash2 className="size-4" aria-hidden />}
            onConfirm={() => void supprimer()}
            processing={isSubmitting}
            danger
        >
            <Field id="absence-motif-suppression" label="Motif de la suppression" required error={errors.motif?.message}>
                <Textarea id="absence-motif-suppression" rows={3} placeholder="Ex. : demande déposée en double." invalid={!!errors.motif} disabled={isSubmitting} {...register('motif')} />
            </Field>
        </ConfirmDialog>
    );
}
