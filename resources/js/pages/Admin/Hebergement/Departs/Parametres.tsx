import { zodResolver } from '@hookform/resolvers/zod';
import { ArrowLeft, ArrowRight, Ban, CalendarDays, Hammer, ListChecks, Loader2, Pencil, Plus, Save, Scale, Trash2 } from 'lucide-react';
import { useMemo, useState } from 'react';
import { Controller, useFieldArray, useForm, type Path } from 'react-hook-form';
import { MotifsCloture, type MotifCloture } from '@/components/departs/motifs-cloture';
import { fcfa } from '@/components/departs/shared';
import { AdminLayout } from '@/components/layout/admin-layout';
import { ICON } from '@/components/layout/app-sidebar';
import { Bloc, ErreurGenerale, Recap, useAssistant } from '@/components/parametrage-hebergement/shared';
import { Button } from '@/components/ui/button';
import { Dialog, DialogBody, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Field } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { PageHeader } from '@/components/ui/page-header';
import { StatCard } from '@/components/ui/stat-card';
import { Stepper } from '@/components/ui/stepper';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { champsManquants } from '@/lib/champs-manquants';
import { envoyer } from '@/lib/inertia-form';
import { symboleDevise } from '@/lib/systeme';
import { dateFr, nombre, saisieMilliers } from '@/lib/text';
import { enEntier, parametresSchema, type Parametres as Valeurs } from '@/schemas/departs';

type Props = {
    settings: {
        notice_days: number;
        unpaid_blocking_threshold: number;
        damage_retention_grid: { label: string; amount: number }[];
        updated_at: string | null;
    };
    motifs: MotifCloture[];
    onglet: 'regles' | 'motifs';
    urls: {
        update: string | null;
        departs: string | null;
        motif_store: string | null;
    };
};

const ETAPES = ['Préavis', 'Impayés', 'Grille des dégradations', 'Vérification'];

const CHAMPS: Path<Valeurs>[][] = [['notice_days'], ['unpaid_blocking_threshold'], ['grille'], []];

const enSaisie = (n: number) => saisieMilliers(String(Math.round(n)));

/**
 * Paramètres de clôture (remplace `depart-etat-des-lieux/settings.blade.php`) : règles de clôture des séjours
 * et motifs de clôture proposés dans « Libérer chambre ».
 */
export default function ParametresCloture({ settings, motifs, onglet: ongletInitial, urls }: Props) {
    const s = settings;
    const [onglet, setOnglet] = useState<string>(ongletInitial);
    // Règles enregistrées affichées d'abord ; l'assistant de modification s'ouvre à la demande.
    const [edition, setEdition] = useState(false);

    // L'onglet est conservé dans l'adresse (retour sur le même onglet après un rechargement).
    const changerOnglet = (valeur: string) => {
        setOnglet(valeur);
        const adresse = new URL(window.location.href);
        if (valeur === 'motifs') adresse.searchParams.set('onglet', 'motifs');
        else adresse.searchParams.delete('onglet');
        window.history.replaceState(window.history.state, '', adresse.toString());
    };

    return (
        <AdminLayout title="Paramètres de clôture">
            <PageHeader
                title="Paramètres de clôture"
                description="Règles appliquées automatiquement à l’enregistrement de l’état des lieux de sortie et motifs proposés à la libération d’une chambre."
            />

            <Tabs value={onglet} onValueChange={changerOnglet}>
                <TabsList aria-label="Paramètres de clôture">
                    <TabsTrigger value="regles">
                        <Scale {...ICON} aria-hidden /> Règles de clôture
                    </TabsTrigger>
                    <TabsTrigger value="motifs">
                        <ListChecks {...ICON} aria-hidden /> Motifs de clôture
                    </TabsTrigger>
                </TabsList>

                <TabsContent value="regles">
                    <div className="mb-4 grid grid-cols-1 gap-3 sm:grid-cols-3">
                        <StatCard tone="blue" label="Préavis exigé" value={`${nombre(s.notice_days)} j`} />
                        <StatCard tone="red" label="Seuil de blocage des impayés" value={fcfa(s.unpaid_blocking_threshold)} />
                        <StatCard
                            tone="plum"
                            label="Dégradations dans la grille"
                            value={nombre(s.damage_retention_grid.length)}
                            extra={s.updated_at ? `Modifié le ${dateFr(s.updated_at)}` : undefined}
                        />
                    </div>

                    <Consultation settings={s} onModifier={urls.update ? () => setEdition(true) : null} />
                    {/* Monté à chaque ouverture : l'assistant repart des règles enregistrées, à la première étape. */}
                    {edition && urls.update && <Formulaire settings={s} url={urls.update} onFermer={() => setEdition(false)} />}
                </TabsContent>

                <TabsContent value="motifs">
                    <MotifsCloture motifs={motifs} urlAjout={urls.motif_store} />
                </TabsContent>
            </Tabs>
        </AdminLayout>
    );
}

/** Règles enregistrées, en lecture ; « Modifier les règles » ouvre l'assistant (null sans le droit de modification). */
function Consultation({ settings, onModifier }: { settings: Props['settings']; onModifier: (() => void) | null }) {
    const grille = settings.damage_retention_grid;

    return (
        <div className="space-y-4">
            <div className="flex flex-col gap-3 rounded-brand border bg-white px-4 py-3 sm:flex-row sm:items-center sm:justify-between">
                <div className="min-w-0">
                    <h2 className="text-sm font-medium text-gray-900">Règles enregistrées</h2>
                    <p className="text-xs text-muted">
                        {settings.updated_at ? `Dernière modification le ${dateFr(settings.updated_at)}.` : 'Valeurs par défaut, jamais modifiées.'}
                        {!onModifier && ' Vous pouvez consulter ces règles mais pas les modifier.'}
                    </p>
                </div>
                {onModifier && (
                    <Button size="sm" className="h-10 shrink-0" onClick={onModifier}>
                        <Pencil {...ICON} aria-hidden /> Modifier les règles
                    </Button>
                )}
            </div>

            <div className="grid gap-4 lg:grid-cols-2">
                <Bloc titre="Préavis" icone={<CalendarDays {...ICON} />}>
                    <div className="space-y-2 px-4 py-4">
                        <p className="text-2xl font-medium text-gray-900 tabular-nums">
                            {nombre(settings.notice_days)} jour
                            {settings.notice_days > 1 ? 's' : ''}
                        </p>
                        <p className="text-sm text-muted">Délai minimal entre la demande de sortie et la date de sortie, compté jusqu’à l’état des lieux de sortie.</p>
                    </div>
                </Bloc>
                <Bloc titre="Impayés" icone={<Ban {...ICON} />}>
                    <div className="space-y-2 px-4 py-4">
                        <p className="text-2xl font-medium text-gray-900 tabular-nums">{fcfa(settings.unpaid_blocking_threshold)}</p>
                        <p className="text-sm text-muted">
                            {settings.unpaid_blocking_threshold > 0
                                ? 'Quand les loyers impayés du résident atteignent ce seuil, l’état des lieux de sortie est refusé : le solde doit d’abord être régularisé.'
                                : 'Les loyers impayés ne bloquent jamais l’état des lieux de sortie.'}
                        </p>
                    </div>
                </Bloc>
            </div>

            <Bloc titre={`Grille des dégradations (${nombre(grille.length)})`} icone={<Hammer {...ICON} />}>
                {grille.length === 0 ? (
                    <p className="px-4 py-8 text-center text-sm text-muted">Aucune dégradation : aucune retenue n’est appliquée pour les éléments en mauvais état.</p>
                ) : (
                    <div className="overflow-x-auto">
                        <table className="w-full text-sm">
                            <caption className="sr-only">Retenue sur la caution par dégradation constatée à la sortie</caption>
                            <thead className="bg-[#F8F8F8] text-left text-xs text-muted">
                                <tr>
                                    <th scope="col" className="px-4 py-2.5 font-medium">
                                        Dégradation
                                    </th>
                                    <th scope="col" className="px-4 py-2.5 text-right font-medium">
                                        Retenue
                                    </th>
                                </tr>
                            </thead>
                            <tbody className="divide-y">
                                {grille.map((ligne, index) => (
                                    <tr key={`${ligne.label}-${index}`}>
                                        <td className="px-4 py-2.5 text-gray-900">{ligne.label}</td>
                                        <td className="px-4 py-2.5 text-right whitespace-nowrap text-gray-900 tabular-nums">
                                            {ligne.amount > 0 ? fcfa(ligne.amount) : <span className="text-muted">Aucune retenue</span>}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
                <p className="border-t px-4 py-3 text-xs text-muted">
                    Un élément constaté en mauvais état à la sortie entraîne la retenue indiquée lorsque son nom correspond à une ligne de la grille (ex. « Serrure » pour l’élément « Serrure de la
                    porte »).
                </p>
            </Bloc>
        </div>
    );
}

/** Assistant de modification des règles, dans une fenêtre modale ; « Annuler » ou l'enregistrement réussi la ferment. */
function Formulaire({ settings, url, onFermer }: { settings: Props['settings']; url: string; onFermer: () => void }) {
    const initiales = useMemo<Valeurs>(
        () => ({
            notice_days: String(settings.notice_days),
            unpaid_blocking_threshold: enSaisie(settings.unpaid_blocking_threshold),
            grille: settings.damage_retention_grid.map((r) => ({
                label: r.label,
                amount: enSaisie(r.amount),
            })),
        }),
        [settings],
    );
    const [erreur, setErreur] = useState<string | null>(null);
    const {
        register,
        control,
        trigger,
        watch,
        setError,
        handleSubmit,
        formState: { errors, isSubmitting },
    } = useForm<Valeurs>({
        resolver: zodResolver(parametresSchema),
        mode: 'onTouched',
        defaultValues: initiales,
    });
    const grille = useFieldArray({ control, name: 'grille' });
    const { etape, atteinte, aller, allerA, toutValider, derniere } = useAssistant<Valeurs>(CHAMPS, trigger, true);
    const v = watch();
    const manquants = champsManquants(parametresSchema, v, CHAMPS, {
        notice_days: 'Durée du préavis',
        unpaid_blocking_threshold: 'Seuil de blocage des impayés',
    });

    const enregistrer = (valeurs: Valeurs) =>
        envoyer<Valeurs>(
            url,
            {
                notice_days: Number(valeurs.notice_days),
                unpaid_blocking_threshold: enEntier(valeurs.unpaid_blocking_threshold),
                damage_labels: valeurs.grille.map((r) => r.label.trim()),
                damage_amounts: valeurs.grille.map((r) => enEntier(r.amount)),
            },
            {
                method: 'put',
                onSuccess: onFermer,
                onError: (erreurs) => {
                    // `damage_labels.2` → `grille.2.label` ; retour à l'étape du premier champ fautif.
                    let fautive = -1;
                    const autres: string[] = [];
                    Object.entries(erreurs).forEach(([cle, message]) => {
                        const [racine, rang] = cle.split('.');
                        const champ = (racine === 'damage_labels' ? `grille.${rang}.label` : racine === 'damage_amounts' ? `grille.${rang}.amount` : racine) as Path<Valeurs>;
                        const index = CHAMPS.findIndex((liste) => liste.some((c) => champ === c || champ.startsWith(`${c}.`)));
                        if (index < 0) {
                            autres.push(message);
                            return;
                        }
                        setError(champ, { type: 'server', message });
                        fautive = fautive < 0 ? index : Math.min(fautive, index);
                    });
                    if (fautive >= 0) aller(fautive);
                    setErreur(autres.length ? autres.join(' ') : null);
                },
            },
        );

    const montant = (nom: Path<Valeurs>, id: string, invalide: boolean, placeholder: string) => (
        <Controller
            control={control}
            name={nom}
            render={({ field }) => (
                <Input
                    id={id}
                    inputMode="numeric"
                    placeholder={placeholder}
                    invalid={invalide}
                    trailing={<span className="text-xs text-muted">{symboleDevise()}</span>}
                    value={field.value as string}
                    onBlur={field.onBlur}
                    onChange={(event) => field.onChange(saisieMilliers(event.target.value))}
                />
            )}
        />
    );

    return (
        <Dialog open onOpenChange={(ouvert) => !ouvert && !isSubmitting && onFermer()}>
            <DialogContent className="max-w-2xl">
                <form
                    noValidate
                    className="flex min-h-0 min-w-0 flex-col"
                    onSubmit={async (event) => {
                        event.preventDefault();
                        setErreur(null);
                        if (!derniere) await allerA(etape + 1);
                        else if (await toutValider()) await handleSubmit(enregistrer)();
                    }}
                >
                    <DialogHeader>
                        <div className="flex items-start gap-3">
                            <span className="flex size-10 shrink-0 items-center justify-center rounded-brand bg-soft text-primary" aria-hidden>
                                <Scale {...ICON} />
                            </span>
                            <div className="min-w-0">
                                <DialogTitle>Modifier les règles de clôture</DialogTitle>
                                <DialogDescription>
                                    Étape {etape + 1} sur {ETAPES.length}. Les nouvelles règles s’appliquent aux états des lieux de sortie enregistrés ensuite.
                                </DialogDescription>
                            </div>
                        </div>
                    </DialogHeader>
                    <Stepper steps={ETAPES} current={etape} reached={atteinte} onStepClick={(index) => void allerA(index)} className="overflow-x-auto" />
                    <DialogBody className="space-y-4">
                        <ErreurGenerale message={erreur} />
                        <p className="text-xs text-muted">
                            Les champs marqués <span className="text-red-600">*</span> sont obligatoires.
                        </p>

                        {etape === 0 && (
                            <>
                                <div className="max-w-sm">
                                    <Field id="pc-preavis" label="Durée du préavis (jours)" required error={errors.notice_days?.message} hint="Entre 0 et 365 jours.">
                                        <Input
                                            id="pc-preavis"
                                            inputMode="numeric"
                                            maxLength={3}
                                            placeholder="Ex. 30"
                                            icon={<CalendarDays />}
                                            invalid={!!errors.notice_days}
                                            {...register('notice_days')}
                                        />
                                    </Field>
                                </div>
                            </>
                        )}

                        {etape === 1 && (
                            <>
                                <div className="max-w-sm">
                                    <Field id="pc-seuil" label="Seuil d’impayés bloquant la clôture" required error={errors.unpaid_blocking_threshold?.message} hint="0 pour ne jamais bloquer.">
                                        {montant('unpaid_blocking_threshold', 'pc-seuil', !!errors.unpaid_blocking_threshold, 'Ex. 50 000')}
                                    </Field>
                                </div>
                            </>
                        )}

                        {etape === 2 && (
                            <>
                                {grille.fields.length === 0 ? (
                                    <p className="rounded-brand border border-dashed px-4 py-8 text-center text-sm text-muted">
                                        Aucune dégradation : aucune retenue ne sera appliquée pour les éléments en mauvais état.
                                    </p>
                                ) : (
                                    <ul className="space-y-2">
                                        {grille.fields.map((ligne, index) => {
                                            const e = errors.grille?.[index];
                                            return (
                                                <li key={ligne.id} className="grid gap-2 rounded-brand border p-3 sm:grid-cols-[minmax(0,1fr)_220px_auto] sm:items-start">
                                                    <div>
                                                        <label htmlFor={`pc-label-${index}`} className="sr-only">
                                                            Dégradation {index + 1}
                                                        </label>
                                                        <Input
                                                            id={`pc-label-${index}`}
                                                            placeholder="Ex. Serrure endommagée"
                                                            maxLength={255}
                                                            invalid={!!e?.label}
                                                            {...register(`grille.${index}.label`)}
                                                        />
                                                        {e?.label && (
                                                            <p role="alert" className="mt-1 text-xs font-medium text-red-600">
                                                                {e.label.message}
                                                            </p>
                                                        )}
                                                    </div>
                                                    <div>
                                                        <label htmlFor={`pc-montant-${index}`} className="sr-only">
                                                            Montant retenu pour la dégradation {index + 1}
                                                        </label>
                                                        {montant(`grille.${index}.amount`, `pc-montant-${index}`, !!e?.amount, 'Montant')}
                                                        {e?.amount && (
                                                            <p role="alert" className="mt-1 text-xs font-medium text-red-600">
                                                                {e.amount.message}
                                                            </p>
                                                        )}
                                                    </div>
                                                    <Button
                                                        variant="ghost"
                                                        size="icon"
                                                        onClick={() => grille.remove(index)}
                                                        aria-label={`Retirer la dégradation ${index + 1}`}
                                                        className="size-11 text-red-700 hover:bg-red-50 hover:text-red-700"
                                                    >
                                                        <Trash2 {...ICON} aria-hidden />
                                                    </Button>
                                                </li>
                                            );
                                        })}
                                    </ul>
                                )}
                                <Button
                                    variant="secondary"
                                    size="sm"
                                    className="h-10"
                                    onClick={() =>
                                        grille.append({
                                            label: '',
                                            amount: '0',
                                        })
                                    }
                                >
                                    <Plus {...ICON} aria-hidden /> Ajouter une dégradation
                                </Button>
                            </>
                        )}

                        {etape === 3 && (
                            <>
                                <Recap
                                    lignes={[
                                        {
                                            label: 'Durée du préavis',
                                            valeur: `${nombre(Number(v.notice_days))} jour(s)`,
                                        },
                                        {
                                            label: 'Seuil de blocage des impayés',
                                            valeur: fcfa(enEntier(v.unpaid_blocking_threshold)),
                                        },
                                        {
                                            label: 'Grille des dégradations',
                                            valeur:
                                                v.grille.length === 0 ? (
                                                    'Aucune ligne'
                                                ) : (
                                                    <ul className="space-y-0.5">
                                                        {v.grille.map((r, i) => (
                                                            <li key={i}>
                                                                {r.label} : {fcfa(enEntier(r.amount))}
                                                            </li>
                                                        ))}
                                                    </ul>
                                                ),
                                        },
                                    ]}
                                />
                            </>
                        )}
                    </DialogBody>
                    <DialogFooter className="sm:justify-between">
                        <Button variant="outline" size="sm" className="h-10" onClick={onFermer} disabled={isSubmitting}>
                            Annuler
                        </Button>
                        <div className="flex flex-col-reverse gap-2 sm:flex-row">
                            {etape > 0 && (
                                <Button variant="outline" size="sm" className="h-10" onClick={() => aller(etape - 1)} disabled={isSubmitting}>
                                    <ArrowLeft className="size-4" aria-hidden /> Précédent
                                </Button>
                            )}
                            <Button type="submit" size="sm" className="h-10" disabled={isSubmitting || (derniere && manquants.length > 0)}>
                                {derniere ? (
                                    <>
                                        {isSubmitting ? <Loader2 className="size-4 animate-spin" aria-hidden /> : <Save className="size-4" aria-hidden />}
                                        Enregistrer les paramètres
                                    </>
                                ) : (
                                    <>
                                        Suivant <ArrowRight className="size-4" aria-hidden />
                                    </>
                                )}
                            </Button>
                        </div>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
