import { zodResolver } from '@hookform/resolvers/zod';
import { ArrowLeftRight, Loader2, Plus, Trash2 } from 'lucide-react';
import { useEffect } from 'react';
import { Controller, useFieldArray, useForm, useWatch } from 'react-hook-form';
import { z } from 'zod';
import { Button } from '@/components/ui/button';
import { Combobox } from '@/components/ui/combobox';
import { Dialog, DialogBody, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Field } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { Textarea } from '@/components/ui/textarea';
import { envoyer } from '@/lib/inertia-form';
import { nombre } from '@/lib/text';
import { cn } from '@/lib/utils';

type Cible = { id: string; name: string; stock_actuel: number };

const destinationVide = () => ({ chambre_id: '', quantite: 1 });
const ETATS = [
    { value: 'bon', label: 'Bon' },
    { value: 'moyen', label: 'Moyen' },
    { value: 'defectueux', label: 'Défectueux' },
] as const;

const schema = (stock: number) =>
    z.object({
        type: z.enum(['entry', 'exit'], { error: 'Choisissez une entrée ou une sortie.' }),
        quantite: z.coerce.number(),
        motif: z.string().trim().max(255, '255 caractères au maximum.'),
        etat: z.enum(['bon', 'moyen', 'defectueux']),
        toutes_chambres: z.boolean(),
        destinations: z.array(z.object({ chambre_id: z.string(), quantite: z.coerce.number() })),
    }).superRefine((valeurs, contexte) => {
        if (valeurs.type === 'entry') {
            if (!Number.isInteger(valeurs.quantite) || valeurs.quantite < 1) {
                contexte.addIssue({ code: 'custom', path: ['quantite'], message: 'Indiquez un nombre entier supérieur à zéro.' });
            }
            return;
        }

        if (valeurs.toutes_chambres) return;

        const chambres = new Set<string>();
        let total = 0;
        valeurs.destinations.forEach(({ chambre_id, quantite }, index) => {
            if (!chambre_id || chambres.has(chambre_id)) {
                contexte.addIssue({ code: 'custom', path: ['destinations', index, 'chambre_id'], message: chambre_id
                    ? 'Cette chambre figure déjà dans la répartition.' : 'Choisissez une chambre.' });
            }
            if (!Number.isInteger(quantite) || quantite < 1 || quantite > 1000000) {
                contexte.addIssue({ code: 'custom', path: ['destinations', index, 'quantite'], message: 'Indiquez une quantité entière entre 1 et 1 000 000.' });
            }
            chambres.add(chambre_id);
            total += quantite;
        });
        if (!valeurs.destinations.length || total > stock) {
            contexte.addIssue({ code: 'custom', path: ['destinations'], message: total > stock
                ? `Le total dépasse le stock actuel (${nombre(stock)}).` : 'Ajoutez au moins une chambre.' });
        }
    });

type Saisie = z.input<ReturnType<typeof schema>>;
type Valeurs = z.output<ReturnType<typeof schema>>;

const TYPES = [
    { value: 'entry', titre: 'Entrée', description: 'Ajoute la quantité au magasin' },
    { value: 'exit', titre: 'Sortie', description: 'Affecte le matériel aux chambres' },
] as const;

/** Entrée ou sortie de stock d'un équipement (action `store_mouvement` inchangée). */
export function MouvementDialog({ equipement, url, onClose, canAllocate, chambres }: { equipement: Cible | null; url: string; onClose: () => void; canAllocate: boolean; chambres: { value: string; label: string }[] }) {
    const stock = equipement?.stock_actuel ?? 0;
    const {
        register,
        control,
        handleSubmit,
        reset,
        setError,
        formState: { errors, isSubmitting },
    } = useForm<Saisie, unknown, Valeurs>({ resolver: zodResolver(schema(stock)), mode: 'onTouched' });

    useEffect(() => {
        if (equipement) reset({ type: undefined, quantite: '', motif: '', etat: 'bon', toutes_chambres: false, destinations: [destinationVide()] });
    }, [equipement, reset]);

    const { fields, append, remove } = useFieldArray({ control, name: 'destinations' });
    const type = useWatch({ control, name: 'type' });
    const toutesChambres = useWatch({ control, name: 'toutes_chambres' });
    const destinations = useWatch({ control, name: 'destinations' }) ?? [];
    const total = destinations.reduce((sum, ligne) => sum + (Number(ligne.quantite) || 0), 0);

    const stockInsuffisant = type === 'exit' && !toutesChambres && total > stock
        ? `Stock insuffisant. Demandé : ${nombre(total)} · Disponible : ${nombre(stock)}.`
        : undefined;

    const onSubmit = (valeurs: Valeurs) => {
        const { type, motif, quantite, etat, destinations, toutes_chambres } = valeurs;
        return envoyer<Saisie>(url, {
            equipement_id: equipement!.id,
            type,
            motif,
            ...(type === 'exit' ? { etat, toutes_chambres, ...(toutes_chambres ? {} : { destinations }) } : { quantite }),
        }, {
            setError,
            champs: ['type', 'quantite', 'motif', 'etat', 'toutes_chambres', 'destinations', ...fields.flatMap((_, index) => [
                `destinations.${index}.chambre_id` as const, `destinations.${index}.quantite` as const,
            ])],
            onSuccess: onClose,
        });
    };

    return (
        <Dialog open={equipement !== null} onOpenChange={(open) => !open && onClose()}>
            <DialogContent>
                <form onSubmit={handleSubmit(onSubmit)} noValidate className="flex min-h-0 flex-col">
                    <DialogHeader>
                        <DialogTitle>Mouvement de stock</DialogTitle>
                        <DialogDescription>
                            {equipement?.name} · stock actuel <strong className="font-medium text-gray-900">{nombre(stock)}</strong>
                        </DialogDescription>
                    </DialogHeader>
                    <DialogBody className="space-y-4">
                        <fieldset>
                            <legend className="mb-1.5 text-sm font-medium text-gray-800">
                                Type de mouvement <span className="text-red-600">*</span>
                            </legend>
                            <Controller
                                control={control}
                                name="type"
                                render={({ field }) => (
                                    <div role="radiogroup" className="grid grid-cols-1 gap-2.5 sm:grid-cols-2">
                                        {TYPES.filter((option) => option.value === 'entry' || canAllocate).map((type) => (
                                            <label
                                                key={type.value}
                                                className={cn(
                                                    'flex cursor-pointer items-start gap-2.5 rounded-brand border p-3 transition-colors hover:border-primary',
                                                    field.value === type.value && 'border-primary bg-soft',
                                                )}
                                            >
                                                <input
                                                    type="radio"
                                                    name={field.name}
                                                    value={type.value}
                                                    checked={field.value === type.value}
                                                    onChange={() => field.onChange(type.value)}
                                                    onBlur={field.onBlur}
                                                    className="mt-0.5 size-4 accent-primary"
                                                />
                                                <span className="flex flex-col">
                                                    <span className="text-sm font-medium text-gray-900">{type.titre}</span>
                                                    <span className="text-xs text-muted">{type.description}</span>
                                                </span>
                                            </label>
                                        ))}
                                    </div>
                                )}
                            />
                            {errors.type && (
                                <p role="alert" className="mt-1.5 text-xs font-medium text-red-600">
                                    {errors.type.message}
                                </p>
                            )}
                        </fieldset>
                        {type === 'entry' && (
                            <Field id="mv-quantite" label="Quantité" required error={errors.quantite?.message}>
                                <Input id="mv-quantite" type="number" min={1} step={1} inputMode="numeric" {...register('quantite')} />
                            </Field>
                        )}
                        {type === 'exit' && (
                            <div className="space-y-3">
                                <Field id="mv-etat" label="État à la sortie" required error={errors.etat?.message}>
                                    <Controller control={control} name="etat" render={({ field }) => (
                                        <Combobox id="mv-etat" value={field.value} onChange={field.onChange} options={[...ETATS]} />
                                    )} />
                                </Field>
                                <label className="flex items-start gap-2 rounded-brand border p-3 text-sm">
                                    <input type="checkbox" className="mt-0.5 size-4 accent-primary" {...register('toutes_chambres')} />
                                    <span>
                                        <span className="block font-medium">Toutes les chambres disponibles sans cet équipement</span>
                                        <span className="block text-xs text-muted">Une unité sera attribuée à chaque chambre éligible.</span>
                                    </span>
                                </label>
                                {errors.toutes_chambres?.message && <p role="alert" className="text-sm text-red-600">{errors.toutes_chambres.message}</p>}
                                {!toutesChambres && fields.map((item, index) => (
                                    <div key={item.id} className="grid items-start gap-2 rounded-brand border p-3 sm:grid-cols-[minmax(0,1fr)_100px_auto]">
                                        <Field id={`mv-chambre-${index}`} label="Chambre" required error={errors.destinations?.[index]?.chambre_id?.message}>
                                            <Controller control={control} name={`destinations.${index}.chambre_id`} render={({ field }) => (
                                                <Combobox id={`mv-chambre-${index}`} value={field.value} onChange={field.onChange}
                                                    placeholder="Choisir une chambre" searchPlaceholder="Rechercher une chambre…"
                                                    options={chambres.filter((room) => room.value === field.value
                                                        || !destinations.some((ligne) => ligne.chambre_id === room.value))} />
                                            )} />
                                        </Field>
                                        <Field id={`mv-quantite-${index}`} label="Quantité" required error={errors.destinations?.[index]?.quantite?.message}>
                                            <Input id={`mv-quantite-${index}`} type="number" min={1} step={1} inputMode="numeric"
                                                {...register(`destinations.${index}.quantite`)} />
                                        </Field>
                                        <Button type="button" variant="outline" size="sm" className="sm:mt-6" aria-label="Retirer cette chambre"
                                            disabled={fields.length === 1} onClick={() => remove(index)}>
                                            <Trash2 className="size-4" />
                                        </Button>
                                    </div>
                                ))}
                                {!toutesChambres && <div className="flex flex-wrap items-center justify-between gap-2">
                                    <Button type="button" variant="outline" size="sm" disabled={fields.length >= Math.min(100, chambres.length)}
                                        onClick={() => append(destinationVide())}>
                                        <Plus className="size-4" /> Ajouter une chambre
                                    </Button>
                                    <p className="text-sm font-medium">Total à sortir · {nombre(total)}</p>
                                </div>}
                                {(errors.destinations?.message || errors.destinations?.root?.message || stockInsuffisant) && (
                                    <p role="alert" className="text-sm text-red-600">{errors.destinations?.message || errors.destinations?.root?.message || stockInsuffisant}</p>
                                )}
                            </div>
                        )}
                        <Field id="mv-motif" label="Motif" error={errors.motif?.message}>
                            <Textarea id="mv-motif" rows={2} maxLength={255} placeholder="Ex. Livraison fournisseur, matériel réformé…" {...register('motif')} />
                        </Field>
                    </DialogBody>
                    <DialogFooter>
                        <Button variant="outline" size="sm" className="h-10" type="button" onClick={onClose}>
                            Annuler
                        </Button>
                        <Button type="submit" size="sm" className="h-10" disabled={isSubmitting || !!stockInsuffisant}>
                            {isSubmitting ? <Loader2 className="size-4 animate-spin" aria-hidden /> : <ArrowLeftRight className="size-4" aria-hidden />}
                            Enregistrer le mouvement
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
