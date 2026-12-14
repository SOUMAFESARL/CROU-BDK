import { zodResolver } from '@hookform/resolvers/zod';
import { ChevronLeft, ChevronRight, Loader2, Send } from 'lucide-react';
import { useMemo, useState } from 'react';
import { Controller, useForm, useWatch } from 'react-hook-form';
import { toast } from 'sonner';
import { ICON } from '@/components/layout/app-sidebar';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { DatePicker } from '@/components/ui/date-picker';
import { Field } from '@/components/ui/field';
import { InputSuggestions } from '@/components/ui/input-suggestions';
import { Stepper } from '@/components/ui/stepper';
import { Textarea } from '@/components/ui/textarea';
import { champsManquants } from '@/lib/champs-manquants';
import { envoyer } from '@/lib/inertia-form';
import { dateFr } from '@/lib/text';
import { cn } from '@/lib/utils';
import { CHAMPS_ETAPE_SORTIE, sortieSchema, type Sortie } from '@/schemas/demandes';

export type FormulaireSortie = {
    url: string;
    nom: string | null;
    matricule: string | null;
    chambre: string | null;
    residence: string | null;
    dateMin: string;
    /** « Durée du préavis » paramétrée dans l'espace admin (0 : sortie possible dès aujourd'hui). */
    preavisJours: number;
    dateDefaut: string;
    motifs: { code: string; libelle: string }[];
};

const ETAPES = ['Date et motif', 'Précisions', 'Conditions'];

const CONDITIONS = [
    'La sortie de chambre est effective après validation définitive par l’administration.',
    'Vous devez restituer les clés et l’ensemble des équipements fournis.',
    'Un état des lieux de sortie sera réalisé en votre présence.',
    'Toute dégradation constatée sera facturée.',
];

/**
 * Assistant en 3 étapes de demande de sortie de chambre (route etudiants.departure-requests.store).
 * `dansModale` : affiché dans une fenêtre modale (sans cadre ni titre, contenu défilant) ; `onEnvoyee` : après un envoi réussi.
 */
export function DemandeSortie({ formulaire, dansModale = false, onEnvoyee }: { formulaire: FormulaireSortie; dansModale?: boolean; onEnvoyee?: () => void }) {
    const [etape, setEtape] = useState(0);
    const schema = useMemo(() => sortieSchema(formulaire.dateMin, formulaire.preavisJours), [formulaire.dateMin, formulaire.preavisJours]);
    const {
        register,
        control,
        handleSubmit,
        setError,
        reset,
        formState: { errors, isSubmitting },
    } = useForm<Sortie>({
        resolver: zodResolver(schema),
        defaultValues: { date_sortie_prevue: formulaire.dateDefaut, motif: '', observations: '', conditions_acceptees: false },
        mode: 'onTouched',
    });
    const valeurs = useWatch({ control });
    const manquants = champsManquants(schema, valeurs, CHAMPS_ETAPE_SORTIE, {
        date_sortie_prevue: 'Date de sortie prévue',
        motif: 'Motif',
        conditions_acceptees: 'Acceptation des conditions',
    });

    // Navigation libre entre les étapes ; l'enregistrement exige les champs obligatoires (`manquants`).
    const allerA = (cible: number) => setEtape(cible);

    const soumettre = handleSubmit(async (donnees) => {
        await envoyer(
            formulaire.url,
            { ...donnees, conditions_acceptees: donnees.conditions_acceptees ? 1 : 0 },
            {
                onError: (erreurs) => {
                    // Erreurs serveur sous le champ concerné, puis retour à l'étape du premier champ fautif.
                    let fautive = -1;
                    Object.entries(erreurs).forEach(([cle, message]) => {
                        const index = CHAMPS_ETAPE_SORTIE.findIndex((champs) => (champs as string[]).includes(cle));
                        if (index < 0) {
                            toast.error(message);
                            return;
                        }
                        setError(cle as keyof Sortie, { type: 'server', message });
                        if (fautive < 0 || index < fautive) fautive = index;
                    });
                    if (fautive >= 0) setEtape(fautive);
                },
                onSuccess: () => {
                    reset();
                    setEtape(0);
                    onEnvoyee?.();
                },
            },
        );
    }, (fautes) => setEtape(Math.max(0, CHAMPS_ETAPE_SORTIE.findIndex((champs) => champs.some((champ) => fautes[champ])))));

    const motif = valeurs.motif?.trim();

    return (
        <form onSubmit={soumettre} noValidate className={cn(dansModale ? 'flex min-h-0 flex-col' : 'rounded-brand border')}>
            {!dansModale && (
                <div className="px-4 pt-4">
                    <h3 className="text-sm font-medium text-gray-900">Nouvelle demande de sortie</h3>
                    <p className="mt-0.5 text-xs text-muted">
                        Étape {etape + 1} sur {ETAPES.length} · Les champs marqués <span className="text-red-600">*</span> sont obligatoires.
                    </p>
                </div>
            )}
            <Stepper steps={ETAPES} current={etape} reached={ETAPES.length - 1} onStepClick={allerA} className={dansModale ? 'px-6' : 'mt-3 px-4'} />

            <div className={cn('flex flex-col gap-4 p-4', dansModale && 'min-h-0 flex-1 overflow-y-auto px-6')}>
                {etape === 0 && (
                    <>
                        <dl className="grid gap-x-6 gap-y-2 rounded-brand bg-surface p-3 text-sm sm:grid-cols-2">
                            <Info libelle="Nom complet" valeur={formulaire.nom} />
                            <Info libelle="Matricule étudiant" valeur={formulaire.matricule} />
                            <Info libelle="Chambre actuelle" valeur={formulaire.chambre ? `Chambre ${formulaire.chambre}` : null} />
                            <Info libelle="Résidence" valeur={formulaire.residence} />
                        </dl>
                        <div className="flex flex-col gap-4">
                            <Field
                                id="sortie-date"
                                label="Date de sortie souhaitée"
                                required
                                error={errors.date_sortie_prevue?.message}
                                hint={
                                    formulaire.preavisJours > 0
                                        ? `Au plus tôt le ${dateFr(formulaire.dateMin)} (préavis de ${formulaire.preavisJours} jour${formulaire.preavisJours > 1 ? 's' : ''}).`
                                        : 'Aucun préavis requis : sortie possible dès aujourd’hui.'
                                }
                            >
                                <Controller
                                    control={control}
                                    name="date_sortie_prevue"
                                    render={({ field }) => (
                                        <DatePicker id="sortie-date" value={field.value} onChange={field.onChange} min={formulaire.dateMin} invalid={!!errors.date_sortie_prevue} />
                                    )}
                                />
                            </Field>
                            <Field id="sortie-motif" label="Motif de la sortie" required error={errors.motif?.message} hint="Choisissez une proposition ou saisissez votre motif.">
                                <Controller
                                    control={control}
                                    name="motif"
                                    render={({ field }) => (
                                        <InputSuggestions
                                            id="sortie-motif"
                                            name={field.name}
                                            ref={field.ref}
                                            value={field.value}
                                            valeur={field.value}
                                            maxLength={100}
                                            placeholder="Ex. : Fin des études"
                                            invalid={!!errors.motif}
                                            suggestions={formulaire.motifs.map((m) => m.libelle)}
                                            libelleListe="Motifs proposés"
                                            icone={null}
                                            onChange={(event) => field.onChange(event.target.value)}
                                            onChoisir={field.onChange}
                                            onBlur={field.onBlur}
                                        />
                                    )}
                                />
                            </Field>
                        </div>
                    </>
                )}

                {etape === 1 && (
                    <Field
                        id="sortie-observations"
                        label="Informations complémentaires"
                        error={errors.observations?.message}
                        hint="Facultatif"
                    >
                        <Textarea
                            id="sortie-observations"
                            rows={4}
                            placeholder="Ajoutez toute information utile (nouvelle adresse, disponibilités pour l’état des lieux…)."
                            invalid={!!errors.observations}
                            {...register('observations')}
                        />
                    </Field>
                )}

                {etape === 2 && (
                    <>
                        <dl className="flex flex-col gap-2 rounded-brand bg-surface p-3 text-sm">
                            <Info libelle="Date de sortie" valeur={valeurs.date_sortie_prevue ? dateFr(valeurs.date_sortie_prevue) : null} />
                            <Info libelle="Motif" valeur={motif} />
                        </dl>
                        <div className="rounded-brand bg-amber-50 p-3 text-sm text-amber-800">
                            <p className="font-medium">Conditions de sortie</p>
                            <ul className="mt-1 list-disc space-y-0.5 pl-4">
                                {CONDITIONS.map((condition) => (
                                    <li key={condition}>{condition}</li>
                                ))}
                            </ul>
                        </div>
                        <div>
                            <label
                                htmlFor="sortie-conditions"
                                className={cn(
                                    'flex cursor-pointer items-start gap-3 rounded-brand border p-3 text-sm text-gray-900',
                                    errors.conditions_acceptees ? 'border-red-300 bg-red-50/40' : 'border-gray-300 hover:bg-surface',
                                )}
                            >
                                <Controller
                                    control={control}
                                    name="conditions_acceptees"
                                    render={({ field }) => (
                                        <Checkbox
                                            id="sortie-conditions"
                                            checked={field.value}
                                            onCheckedChange={(v) => field.onChange(v === true)}
                                            aria-invalid={!!errors.conditions_acceptees}
                                            className="mt-0.5"
                                        />
                                    )}
                                />
                                <span>
                                    J’accepte les conditions de sortie et je confirme avoir pris connaissance du règlement intérieur.
                                    <span className="ml-0.5 text-red-600">*</span>
                                </span>
                            </label>
                            {errors.conditions_acceptees && (
                                <p role="alert" className="mt-1.5 text-xs font-medium text-red-600">
                                    {errors.conditions_acceptees.message}
                                </p>
                            )}
                        </div>
                    </>
                )}
            </div>

            <div className={cn('flex flex-col-reverse gap-2 border-t p-4 sm:flex-row sm:justify-between', dansModale && 'px-6')}>
                {etape > 0 ? (
                    <Button variant="outline" onClick={() => setEtape(etape - 1)} disabled={isSubmitting} className="font-medium">
                        <ChevronLeft {...ICON} />
                        Précédent
                    </Button>
                ) : (
                    <span />
                )}
                {etape < ETAPES.length - 1 ? (
                    <Button key="suivant" onClick={() => allerA(etape + 1)} className="font-medium">
                        Suivant
                        <ChevronRight {...ICON} />
                    </Button>
                ) : (
                    <Button key="envoyer" type="submit" disabled={isSubmitting || manquants.length > 0} className="font-medium">
                        {isSubmitting ? <Loader2 {...ICON} className="animate-spin" /> : <Send {...ICON} />}
                        Soumettre la demande de sortie
                    </Button>
                )}
            </div>
        </form>
    );
}

function Info({ libelle, valeur }: { libelle: string; valeur: string | null | undefined }) {
    return (
        <div className="min-w-0">
            <dt className="text-xs text-muted">{libelle}</dt>
            <dd className={cn('truncate', valeur ? 'text-gray-900' : 'text-gray-400')}>{valeur || 'Non renseigné'}</dd>
        </div>
    );
}
