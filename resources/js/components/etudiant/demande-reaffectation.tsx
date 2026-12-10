import { zodResolver } from '@hookform/resolvers/zod';
import { ChevronLeft, ChevronRight, Loader2, Send } from 'lucide-react';
import { useState, type ReactNode } from 'react';
import { Controller, useForm, useWatch } from 'react-hook-form';
import { toast } from 'sonner';
import { ICON } from '@/components/layout/app-sidebar';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { DatePicker } from '@/components/ui/date-picker';
import { Field } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Stepper } from '@/components/ui/stepper';
import { Textarea } from '@/components/ui/textarea';
import { champsManquants } from '@/lib/champs-manquants';
import { envoyer } from '@/lib/inertia-form';
import { dateFr } from '@/lib/text';
import { cn } from '@/lib/utils';
import {
    CHAMPS_ETAPE_REAFFECTATION,
    demandeReaffectationSchema,
    MAX_DETAILS_REAFFECTATION,
    MAX_PRECISION_MOTIF,
    type DemandeReaffectation as Demande,
} from '@/schemas/reaffectation';

export type FormulaireReaffectation = {
    url: string;
    nom: string | null;
    matricule: string | null;
    chambre: string | null;
    residence: string | null;
    lit: number | null;
    /** Date de prise en charge la plus proche possible (demain). */
    dateMin: string;
    motifs: { code: string; libelle: string }[];
};

const ETAPES = ['Demande', 'Explications', 'Confirmation'];

const TYPES = [
    {
        valeur: 'reaffectation',
        titre: 'Réaffectation dans une nouvelle chambre',
    },
    {
        valeur: 'permutation',
        titre: 'Permutation avec un autre étudiant',
    },
] as const;

const PRISES_EN_CHARGE = [
    { valeur: 'immediate', titre: 'Dans l’immédiat' },
    { valeur: 'date', titre: 'À une date précise' },
] as const;

/**
 * Assistant en 3 étapes de demande de réaffectation ou de permutation (route etudiants.reaffectations.store).
 * `dansModale` : affiché dans une fenêtre modale (sans cadre, contenu défilant) ; `onEnvoyee` : après un envoi réussi.
 */
export function DemandeReaffectation({ formulaire, dansModale = false, onEnvoyee }: { formulaire: FormulaireReaffectation; dansModale?: boolean; onEnvoyee?: () => void }) {
    const [etape, setEtape] = useState(0);
    const motifs = formulaire.motifs.map((m) => m.code);
    const schema = demandeReaffectationSchema(motifs, formulaire.dateMin);
    const {
        register,
        control,
        handleSubmit,
        setError,
        setValue,
        reset,
        formState: { errors, isSubmitting },
    } = useForm<Demande>({
        resolver: zodResolver(schema),
        defaultValues: { type: undefined, motif: '', motif_precision: '', prise_en_charge: undefined, date_souhaitee: '', details: '', matricule_tiers: '', engagement: false },
        mode: 'onTouched',
    });
    const valeurs = useWatch({ control });
    const manquants = champsManquants(schema, valeurs, CHAMPS_ETAPE_REAFFECTATION, {
        type: 'Type de demande',
        motif: 'Motif',
        motif_precision: 'Précision du motif',
        prise_en_charge: 'Prise en charge',
        date_souhaitee: 'Date de prise en charge',
        details: 'Explications',
        matricule_tiers: 'Matricule de l’autre étudiant',
        engagement: 'Certification des informations',
    });
    const permutation = valeurs.type === 'permutation';

    const soumettre = handleSubmit(
        async (donnees) => {
            await envoyer(
                formulaire.url,
                {
                    ...donnees,
                    motif_precision: donnees.motif === 'autre' ? donnees.motif_precision : '',
                    date_souhaitee: donnees.prise_en_charge === 'date' ? donnees.date_souhaitee : '',
                    matricule_tiers: donnees.type === 'permutation' ? donnees.matricule_tiers : '',
                    engagement: donnees.engagement ? 1 : 0,
                },
                {
                    onError: (erreurs) => {
                        // Erreurs serveur sous le champ concerné, puis retour à l'étape du premier champ fautif.
                        let fautive = -1;
                        Object.entries(erreurs).forEach(([cle, message]) => {
                            const index = CHAMPS_ETAPE_REAFFECTATION.findIndex((champs) => (champs as string[]).includes(cle));
                            if (index < 0) {
                                toast.error(message);
                                return;
                            }
                            setError(cle as keyof Demande, { type: 'server', message });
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
        },
        (fautes) => setEtape(Math.max(0, CHAMPS_ETAPE_REAFFECTATION.findIndex((champs) => champs.some((champ) => fautes[champ])))),
    );

    const libelleMotif = formulaire.motifs.find((m) => m.code === valeurs.motif)?.libelle;
    const motif = valeurs.motif === 'autre' && valeurs.motif_precision ? `${libelleMotif} : ${valeurs.motif_precision}` : libelleMotif;
    const priseEnCharge =
        valeurs.prise_en_charge === 'immediate'
            ? 'Dans l’immédiat'
            : valeurs.prise_en_charge === 'date' && valeurs.date_souhaitee
              ? `À partir du ${dateFr(valeurs.date_souhaitee)}`
              : null;
    const longueur = (valeurs.details ?? '').length;

    return (
        <form onSubmit={soumettre} noValidate className={cn(dansModale ? 'flex min-h-0 flex-col' : 'rounded-brand border')}>
            <Stepper steps={ETAPES} current={etape} reached={ETAPES.length - 1} onStepClick={setEtape} className={dansModale ? 'px-6' : 'px-4'} />

            <div className={cn('flex flex-col gap-4 p-4', dansModale && 'min-h-0 flex-1 overflow-y-auto px-6')}>
                {etape === 0 && (
                    <>
                        <dl className="grid gap-x-6 gap-y-2 rounded-brand bg-surface p-3 text-sm sm:grid-cols-2">
                            <Info libelle="Nom complet" valeur={formulaire.nom} />
                            <Info libelle="Numéro étudiant" valeur={formulaire.matricule} />
                            <Info libelle="Chambre actuelle" valeur={formulaire.chambre ? `Chambre ${formulaire.chambre}${formulaire.lit ? ` · lit ${formulaire.lit}` : ''}` : null} />
                            <Info libelle="Résidence" valeur={formulaire.residence} />
                        </dl>
                        <ChoixUnique
                            legende="Type de demande"
                            options={TYPES}
                            valeur={valeurs.type}
                            erreur={errors.type?.message}
                            onChange={(valeur) => setValue('type', valeur as Demande['type'], { shouldValidate: true, shouldTouch: true })}
                            prefixe="reaffectation-type"
                        />
                        <Field id="reaffectation-motif" label="Motif de la demande" required error={errors.motif?.message}>
                            <Controller
                                control={control}
                                name="motif"
                                render={({ field }) => (
                                    <Select value={field.value} onValueChange={field.onChange}>
                                        <SelectTrigger id="reaffectation-motif" invalid={!!errors.motif} onBlur={field.onBlur}>
                                            <SelectValue placeholder="Choisir un motif" />
                                        </SelectTrigger>
                                        <SelectContent>
                                            {formulaire.motifs.map((item) => (
                                                <SelectItem key={item.code} value={item.code}>
                                                    {item.libelle}
                                                </SelectItem>
                                            ))}
                                        </SelectContent>
                                    </Select>
                                )}
                            />
                        </Field>
                        {valeurs.motif === 'autre' && (
                            <Field
                                id="reaffectation-motif-precision"
                                label="Précisez le motif"
                                required
                                error={errors.motif_precision?.message}
                                hint={`${(valeurs.motif_precision ?? '').length} / ${MAX_PRECISION_MOTIF}`}
                            >
                                <Input
                                    id="reaffectation-motif-precision"
                                    maxLength={MAX_PRECISION_MOTIF}
                                    placeholder="Ex. : nuisances sonores dans le bâtiment"
                                    invalid={!!errors.motif_precision}
                                    {...register('motif_precision')}
                                />
                            </Field>
                        )}
                        <ChoixUnique
                            legende="Prise en charge souhaitée"
                            options={PRISES_EN_CHARGE}
                            valeur={valeurs.prise_en_charge}
                            erreur={errors.prise_en_charge?.message}
                            onChange={(valeur) => setValue('prise_en_charge', valeur as Demande['prise_en_charge'], { shouldValidate: true, shouldTouch: true })}
                            prefixe="reaffectation-prise"
                        />
                        {valeurs.prise_en_charge === 'date' && (
                            <Field
                                id="reaffectation-date"
                                label="Date de prise en charge"
                                required
                                error={errors.date_souhaitee?.message}
                                hint={`Au plus tôt le ${dateFr(formulaire.dateMin)}.`}
                            >
                                <Controller
                                    control={control}
                                    name="date_souhaitee"
                                    render={({ field }) => (
                                        <DatePicker id="reaffectation-date" value={field.value} onChange={field.onChange} min={formulaire.dateMin} invalid={!!errors.date_souhaitee} />
                                    )}
                                />
                            </Field>
                        )}
                    </>
                )}

                {etape === 1 && (
                    <>
                        {permutation && (
                            <Field
                                id="reaffectation-matricule"
                                label="Matricule de l’étudiant avec qui permuter"
                                required
                                error={errors.matricule_tiers?.message}
                                hint="Il doit occuper une chambre du CROU. Le service Accueil et Logements étudiera directement la permutation."
                            >
                                <Input id="reaffectation-matricule" maxLength={50} autoComplete="off" placeholder="Ex. : CI0123456789" invalid={!!errors.matricule_tiers} {...register('matricule_tiers')} />
                            </Field>
                        )}
                        <Field
                            id="reaffectation-details"
                            label="Expliquez votre situation"
                            required
                            error={errors.details?.message}
                            hint={
                                <span className={cn(longueur > MAX_DETAILS_REAFFECTATION - 100 && 'text-red-700')}>
                                    {longueur} / {MAX_DETAILS_REAFFECTATION}
                                </span>
                            }
                        >
                            <Textarea
                                id="reaffectation-details"
                                rows={5}
                                maxLength={MAX_DETAILS_REAFFECTATION}
                                placeholder={
                                    valeurs.motif === 'sante'
                                        ? 'Décrivez votre besoin (accessibilité, étage, chambre individuelle…) et les justificatifs dont vous disposez.'
                                        : 'Décrivez la situation et ce qui a déjà été tenté pour la régler.'
                                }
                                invalid={!!errors.details}
                                {...register('details')}
                            />
                        </Field>
                    </>
                )}

                {etape === 2 && (
                    <>
                        <dl className="grid gap-x-6 gap-y-2 rounded-brand bg-surface p-3 text-sm sm:grid-cols-2">
                            <Info libelle="Type de demande" valeur={TYPES.find((t) => t.valeur === valeurs.type)?.titre} />
                            <Info libelle="Motif" valeur={motif} />
                            <Info libelle="Prise en charge souhaitée" valeur={priseEnCharge} />
                            {permutation && <Info libelle="Matricule de l’autre étudiant" valeur={valeurs.matricule_tiers} />}
                        </dl>
                        <div>
                            <label
                                htmlFor="reaffectation-engagement"
                                className={cn(
                                    'flex cursor-pointer items-start gap-3 rounded-brand border p-3 text-sm text-gray-900',
                                    errors.engagement ? 'border-red-300 bg-red-50/40' : 'border-gray-300 hover:bg-surface',
                                )}
                            >
                                <Controller
                                    control={control}
                                    name="engagement"
                                    render={({ field }) => (
                                        <Checkbox
                                            id="reaffectation-engagement"
                                            checked={field.value}
                                            onCheckedChange={(v) => field.onChange(v === true)}
                                            aria-invalid={!!errors.engagement}
                                            className="mt-0.5"
                                        />
                                    )}
                                />
                                <span>
                                    Je certifie l’exactitude des informations fournies.
                                    <span className="ml-0.5 text-red-600">*</span>
                                </span>
                            </label>
                            {errors.engagement && (
                                <p role="alert" className="mt-1.5 text-xs font-medium text-red-600">
                                    {errors.engagement.message}
                                </p>
                            )}
                        </div>
                        {manquants.length > 0 && (
                            <p className="text-xs text-red-700">
                                À compléter : {manquants.map((m) => m.libelle).join(', ')}.
                            </p>
                        )}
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
                    <Button key="suivant" onClick={() => setEtape(etape + 1)} className="font-medium">
                        Suivant
                        <ChevronRight {...ICON} />
                    </Button>
                ) : (
                    <Button key="envoyer" type="submit" disabled={isSubmitting || manquants.length > 0} className="font-medium">
                        {isSubmitting ? <Loader2 {...ICON} className="animate-spin" /> : <Send {...ICON} />}
                        Envoyer la demande
                    </Button>
                )}
            </div>
        </form>
    );
}

/** Cases à cocher à choix unique : cocher une option décoche les autres. */
function ChoixUnique({
    legende,
    options,
    valeur,
    erreur,
    onChange,
    prefixe,
}: {
    legende: string;
    options: readonly { valeur: string; titre: ReactNode }[];
    valeur: string | undefined;
    erreur?: string;
    onChange: (valeur: string | undefined) => void;
    prefixe: string;
}) {
    return (
        <fieldset>
            <legend className="mb-2 text-sm font-medium text-gray-800">
                {legende} <span className="text-red-600">*</span>
            </legend>
            <div className="grid grid-cols-1 gap-2 sm:grid-cols-2">
                {options.map((option) => (
                    <label
                        key={option.valeur}
                        htmlFor={`${prefixe}-${option.valeur}`}
                        className={cn(
                            'flex cursor-pointer items-start gap-3 rounded-brand border p-3 text-sm',
                            valeur === option.valeur ? 'border-secondary bg-soft' : erreur ? 'border-red-300 bg-red-50/40' : 'border-gray-300 hover:bg-surface',
                        )}
                    >
                        <Checkbox
                            id={`${prefixe}-${option.valeur}`}
                            checked={valeur === option.valeur}
                            onCheckedChange={(coche) => onChange(coche === true ? option.valeur : undefined)}
                            aria-invalid={!!erreur}
                            className="mt-0.5"
                        />
                        <span className="min-w-0 font-medium text-gray-900">{option.titre}</span>
                    </label>
                ))}
            </div>
            {erreur && (
                <p role="alert" className="mt-1.5 text-xs font-medium text-red-600">
                    {erreur}
                </p>
            )}
        </fieldset>
    );
}

function Info({ libelle, valeur }: { libelle: string; valeur: string | null | undefined }) {
    return (
        <div className="min-w-0">
            <dt className="text-xs text-muted">{libelle}</dt>
            <dd className={cn('break-words', valeur ? 'text-gray-900' : 'text-gray-400')}>{valeur || 'Non renseigné'}</dd>
        </div>
    );
}
