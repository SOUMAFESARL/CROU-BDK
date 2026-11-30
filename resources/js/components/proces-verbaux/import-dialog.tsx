import { zodResolver } from '@hookform/resolvers/zod';
import { Download, Loader2, Upload } from 'lucide-react';
import { useState } from 'react';
import { Controller, useForm } from 'react-hook-form';
import { z } from 'zod';
import { ICON } from '@/components/layout/app-sidebar';
import { Button, buttonVariants } from '@/components/ui/button';
import { Dialog, DialogBody, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Field } from '@/components/ui/field';
import { FileDrop } from '@/components/ui/file-drop';
import { Input } from '@/components/ui/input';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { envoyer } from '@/lib/inertia-form';
import { cn } from '@/lib/utils';

export type CampagneOption = { id: string; libelle: string };

/** Taille maximale du fichier, alignée sur la règle serveur (`max:10240`). */
const TAILLE_MAX = 10 * 1024 * 1024;

/** Mêmes règles que `ProcesVerbalController::import` (le serveur revérifie tout, lignes du fichier comprises). */
const schema = z.object({
    titre: z.string().trim().min(1, 'Donnez un titre à la liste.').max(150, 'Le titre ne doit pas dépasser 150 caractères.'),
    campagne_id: z.string().min(1, 'Choisissez la campagne concernée.'),
    fichier: z
        .custom<File | null>((valeur) => valeur === null || valeur instanceof File)
        .refine((valeur) => valeur !== null, 'Choisissez un fichier .xlsx ou .csv.')
        .refine((valeur) => !valeur || /\.(xlsx|csv|txt)$/i.test(valeur.name), 'Formats acceptés : .xlsx ou .csv.')
        .refine((valeur) => !valeur || valeur.size <= TAILLE_MAX, 'Le fichier dépasse 10 Mo.'),
});

type Saisie = z.input<typeof schema>;
type Valeurs = z.output<typeof schema>;

/** Bouton « Importer » et fenêtre d'import d'une liste de procès-verbal : titre, campagne, modèle Excel puis fichier. */
export function ImportProcesVerbalDialog({ url, modele, campagnes, campagneParDefaut }: { url: string; modele: string | null; campagnes: CampagneOption[]; campagneParDefaut: string }) {
    const [ouvert, setOuvert] = useState(false);
    const valeursInitiales = (): Saisie => ({ titre: '', campagne_id: campagnes.some((c) => c.id === campagneParDefaut) ? campagneParDefaut : '', fichier: null });
    const {
        register,
        control,
        handleSubmit,
        reset,
        setError,
        formState: { errors, isSubmitting },
    } = useForm<Saisie, unknown, Valeurs>({ resolver: zodResolver(schema), mode: 'onTouched', defaultValues: valeursInitiales() });

    const fermer = () => {
        setOuvert(false);
        reset(valeursInitiales());
    };

    const importer = async (valeurs: Valeurs) => {
        const ok = await envoyer(url, valeurs, { forceFormData: true, setError, champs: ['titre', 'campagne_id', 'fichier'] });
        if (ok) fermer();
    };

    return (
        <>
            <Button
                size="sm"
                className="h-10 px-4"
                onClick={() => {
                    reset(valeursInitiales());
                    setOuvert(true);
                }}
            >
                <Upload {...ICON} aria-hidden /> Importer une liste
            </Button>
            <Dialog open={ouvert} onOpenChange={(o) => !o && !isSubmitting && fermer()}>
                <DialogContent className="max-w-xl">
                    <form noValidate className="flex min-h-0 flex-col" onSubmit={handleSubmit(importer)}>
                        <DialogHeader>
                            <DialogTitle>Importer un procès-verbal</DialogTitle>
                            <DialogDescription>Les champs marqués d’un astérisque sont obligatoires.</DialogDescription>
                        </DialogHeader>
                        <DialogBody className="space-y-4">
                            <Field id="pv-titre" label="Titre de la liste" required error={errors.titre?.message}>
                                <Input id="pv-titre" placeholder="Ex. : PV Licence 1 Informatique — 2025-2026" invalid={!!errors.titre} {...register('titre')} />
                            </Field>
                            <Field id="pv-campagne" label="Campagne concernée" required error={errors.campagne_id?.message}>
                                <Controller
                                    control={control}
                                    name="campagne_id"
                                    render={({ field }) => (
                                        <Select value={field.value} onValueChange={field.onChange}>
                                            <SelectTrigger id="pv-campagne" className="h-10 w-full" aria-invalid={!!errors.campagne_id} onBlur={field.onBlur}>
                                                <SelectValue placeholder="Choisir la campagne" />
                                            </SelectTrigger>
                                            <SelectContent>
                                                {campagnes.map((campagne) => (
                                                    <SelectItem key={campagne.id} value={campagne.id}>
                                                        {campagne.libelle}
                                                    </SelectItem>
                                                ))}
                                            </SelectContent>
                                        </Select>
                                    )}
                                />
                            </Field>
                            <div className="flex items-center justify-between gap-3 rounded-brand border bg-surface/50 px-4 py-3">
                                <div>
                                    <p className="text-sm font-medium text-gray-900">Modèle Excel</p>
                                    <p className="text-xs text-muted">Une ligne par étudiant, en conservant les en-têtes.</p>
                                </div>
                                {modele && (
                                    <a href={modele} className={cn(buttonVariants({ variant: 'secondary', size: 'sm' }), 'h-10')}>
                                        <Download {...ICON} aria-hidden /> Télécharger
                                    </a>
                                )}
                            </div>
                            <Field id="pv-fichier" label="Fichier à importer" required error={errors.fichier?.message}>
                                <Controller
                                    control={control}
                                    name="fichier"
                                    render={({ field }) => (
                                        <FileDrop
                                            id="pv-fichier"
                                            file={field.value}
                                            onChange={field.onChange}
                                            accept=".xlsx,.csv,.txt"
                                            title="Choisissez un fichier"
                                            hint="Formats .xlsx ou .csv, 10 Mo maximum."
                                            invalid={!!errors.fichier}
                                        />
                                    )}
                                />
                            </Field>
                        </DialogBody>
                        <DialogFooter className="sm:justify-between">
                            <Button type="button" variant="outline" size="sm" className="h-10" onClick={fermer} disabled={isSubmitting}>
                                Annuler
                            </Button>
                            <Button type="submit" size="sm" className="h-10" disabled={isSubmitting}>
                                {isSubmitting ? <Loader2 className="size-4 animate-spin" aria-hidden /> : <Upload {...ICON} aria-hidden />}
                                Importer
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>
        </>
    );
}
