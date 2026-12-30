import { zodResolver } from '@hookform/resolvers/zod';
import { ArrowLeft, ArrowRight, CalendarX2, Info, Loader2 } from 'lucide-react';
import { useEffect, useMemo, useState } from 'react';
import { Controller, useForm, useWatch } from 'react-hook-form';
import { z } from 'zod';
import { ICON } from '@/components/layout/app-sidebar';
import { Button } from '@/components/ui/button';
import { DatePicker } from '@/components/ui/date-picker';
import { Dialog, DialogBody, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Field } from '@/components/ui/field';
import { InputSuggestions } from '@/components/ui/input-suggestions';
import { Stepper } from '@/components/ui/stepper';
import { aujourdhui, Encadre, Lignes, repartirErreurs } from '@/components/vie-residentielle/shared';
import { envoyer } from '@/lib/inertia-form';
import { formatDate, nomCampagne, type CampagneItem } from './types';

type Valeurs = { date_sortie_prevue: string; motif: string };

const ETAPES = ['Séjours concernés', 'Motif', 'Confirmation'];
const CHAMPS_ETAPES: (keyof Valeurs)[][] = [['date_sortie_prevue'], ['motif'], []];

/** Règles du serveur (`cloturerCampagne`) : motif obligatoire (100 caractères), sortie prévue à partir d'aujourd'hui. */
const construireSchema = (jour: string) =>
    z.object({
        date_sortie_prevue: z
            .string()
            .min(1, 'Indiquez la date de sortie prévue.')
            .refine((valeur) => valeur >= jour, 'La date de sortie prévue ne peut pas précéder la date du jour.'),
        motif: z.string().trim().min(1, 'Choisissez ou saisissez le motif de la clôture.').max(100, '100 caractères maximum.'),
    });

const residents = (nombre: number) => (nombre === 0 ? 'Aucun résident' : nombre === 1 ? '1 résident' : `${nombre} résidents`);

type Props = {
    /** Campagne à clôturer ; null ferme la fenêtre. */
    campagne: CampagneItem | null;
    /** Motifs de clôture proposés (paramètres de clôture des départs). */
    motifs: string[];
    onClose: () => void;
};

/**
 * Clôture d'une campagne en trois étapes : séjours concernés et date de sortie prévue, motif obligatoire (choisi parmi
 * les motifs de clôture ou saisi librement), puis confirmation. Une libération de chambre est enregistrée pour chaque
 * résident en séjour au titre de la campagne ; l'état des lieux de sortie clôt ensuite chaque séjour.
 */
export function CloturerCampagneDialog({ campagne, motifs, onClose }: Props) {
    const jour = aujourdhui();
    const schema = useMemo(() => construireSchema(jour), [jour]);
    const [etape, setEtape] = useState(0);
    const [atteinte, setAtteinte] = useState(0);
    const [erreurServeur, setErreurServeur] = useState<string | null>(null);
    const {
        control,
        handleSubmit,
        reset,
        setError,
        trigger,
        formState: { errors, isSubmitting },
    } = useForm<Valeurs>({ resolver: zodResolver(schema), mode: 'onTouched', defaultValues: { date_sortie_prevue: jour, motif: '' } });
    const valeurs = useWatch({ control }) as Valeurs;

    useEffect(() => {
        if (campagne) {
            reset({ date_sortie_prevue: jour, motif: '' });
            setEtape(0);
            setAtteinte(0);
            setErreurServeur(null);
        }
    }, [campagne, jour, reset]);

    const suivant = async () => {
        if (!(await trigger(CHAMPS_ETAPES[etape]))) return;
        setEtape(etape + 1);
        setAtteinte(Math.max(atteinte, etape + 1));
    };

    const onSubmit = (donnees: Valeurs) => {
        if (!campagne?.urls.cloturer) return;
        setErreurServeur(null);
        return envoyer(
            campagne.urls.cloturer,
            { date_sortie_prevue: donnees.date_sortie_prevue, motif: donnees.motif.trim() },
            {
                method: 'patch',
                onSuccess: onClose,
                onError: (erreurs) => setErreurServeur(repartirErreurs(erreurs, CHAMPS_ETAPES, setError, setEtape)),
            },
        );
    };

    const nombre = campagne?.sejours_actifs ?? 0;
    const derniere = etape === ETAPES.length - 1;

    return (
        <Dialog open={campagne !== null} onOpenChange={(ouvert) => !ouvert && !isSubmitting && onClose()}>
            <DialogContent className="max-w-xl">
                <form
                    onSubmit={handleSubmit(onSubmit, (fautes) =>
                        setEtape(Math.max(0, CHAMPS_ETAPES.findIndex((champs) => champs.some((champ) => fautes[champ])))),
                    )}
                    noValidate
                    className="flex min-h-0 flex-col"
                >
                    <DialogHeader>
                        <div className="flex items-start gap-3">
                            <span className="flex size-10 shrink-0 items-center justify-center rounded-brand bg-soft text-primary" aria-hidden>
                                <CalendarX2 {...ICON} />
                            </span>
                            <div className="min-w-0">
                                <DialogTitle>Clôturer la campagne</DialogTitle>
                                <DialogDescription>
                                    {campagne && `« ${nomCampagne(campagne)} ». `}
                                    Étape {etape + 1} sur {ETAPES.length}.
                                </DialogDescription>
                            </div>
                        </div>
                    </DialogHeader>
                    <Stepper steps={ETAPES} current={etape} reached={atteinte} onStepClick={(cible) => cible <= atteinte && setEtape(cible)} />
                    <DialogBody className="space-y-4">
                        {erreurServeur && <Encadre ton="danger">{erreurServeur}</Encadre>}

                        {etape === 0 && campagne && (
                            <>
                                <Lignes
                                    lignes={[
                                        ['Dépôts', `Du ${formatDate(campagne.periode_debut)} au ${formatDate(campagne.periode_fin)}`],
                                        ['Échéance des contrats', formatDate(campagne.date_echeance_contrat)],
                                        ['Résidents en séjour', residents(nombre)],
                                    ]}
                                />
                                <div className="sm:max-w-xs">
                                    <Field
                                        id="cloture-date"
                                        label="Date de sortie prévue"
                                        required
                                        error={errors.date_sortie_prevue?.message}
                                        hint="Date à laquelle les résidents doivent libérer leur chambre."
                                    >
                                        <Controller
                                            control={control}
                                            name="date_sortie_prevue"
                                            render={({ field }) => (
                                                <DatePicker id="cloture-date" value={field.value} onChange={field.onChange} min={jour} invalid={!!errors.date_sortie_prevue} />
                                            )}
                                        />
                                    </Field>
                                </div>
                                {nombre === 0 && (
                                    <Encadre icone={<Info {...ICON} />}>
                                        Aucun résident n’est en séjour au titre de cette campagne : elle sera seulement marquée comme clôturée.
                                    </Encadre>
                                )}
                            </>
                        )}

                        {etape === 1 && (
                            <Field
                                id="cloture-motif"
                                label="Motif de la clôture"
                                required
                                error={errors.motif?.message}
                                hint="Choisissez un motif de clôture ou saisissez-en un nouveau : il sera ajouté aux motifs de clôture."
                            >
                                <Controller
                                    control={control}
                                    name="motif"
                                    render={({ field }) => (
                                        <InputSuggestions
                                            id="cloture-motif"
                                            name={field.name}
                                            ref={field.ref}
                                            value={field.value}
                                            valeur={field.value}
                                            maxLength={100}
                                            placeholder="Ex. : Fin de l’année universitaire"
                                            invalid={!!errors.motif}
                                            suggestions={motifs}
                                            libelleListe="Motifs de clôture"
                                            icone={null}
                                            onChange={(event) => field.onChange(event.target.value)}
                                            onChoisir={field.onChange}
                                            onBlur={field.onBlur}
                                        />
                                    )}
                                />
                            </Field>
                        )}

                        {etape === 2 && campagne && (
                            <>
                                <Lignes
                                    lignes={[
                                        ['Campagne', nomCampagne(campagne)],
                                        ['Résidents concernés', residents(nombre)],
                                        ['Sortie prévue', formatDate(valeurs.date_sortie_prevue)],
                                        ['Motif', valeurs.motif?.trim() || '—'],
                                    ]}
                                />
                                <Encadre ton="warning">
                                    La clôture est définitive : la campagne passe à l’état « Clôturée »
                                    {nombre > 0 ? ' et les libérations de chambre apparaissent dans les départs, prêtes pour l’état des lieux de sortie' : ''}.
                                </Encadre>
                                {nombre > 0 && (
                                    <Encadre icone={<Info {...ICON} />}>
                                        Les cautions sont conservées pour une prochaine réadmission. Un étudiant qui veut récupérer la sienne en demande le remboursement depuis son espace, après avoir signé l’état des lieux de sortie.
                                    </Encadre>
                                )}
                            </>
                        )}
                    </DialogBody>
                    <DialogFooter className="sm:justify-between">
                        <Button variant="outline" size="sm" className="h-10" onClick={onClose} disabled={isSubmitting}>
                            Annuler
                        </Button>
                        <div className="flex flex-col-reverse gap-2 sm:flex-row">
                            {etape > 0 && (
                                <Button variant="outline" size="sm" className="h-10" onClick={() => setEtape(etape - 1)} disabled={isSubmitting}>
                                    <ArrowLeft className="size-4" aria-hidden /> Précédent
                                </Button>
                            )}
                            {derniere ? (
                                <Button key="envoyer" type="submit" size="sm" className="h-10" disabled={isSubmitting}>
                                    {isSubmitting ? <Loader2 className="size-4 animate-spin" aria-hidden /> : <CalendarX2 className="size-4" aria-hidden />}
                                    Clôturer la campagne
                                </Button>
                            ) : (
                                <Button key="suivant" size="sm" className="h-10" onClick={() => void suivant()}>
                                    Suivant <ArrowRight className="size-4" aria-hidden />
                                </Button>
                            )}
                        </div>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
