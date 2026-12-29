import { zodResolver } from '@hookform/resolvers/zod';
import { CalendarOff, ChevronLeft, ChevronRight, Download, Eye, Info as InfoIcone, Loader2, Search, Send, X, XCircle } from 'lucide-react';
import { useMemo, useState } from 'react';
import { Controller, useForm, useWatch } from 'react-hook-form';
import { toast } from 'sonner';
import { AbsenceEntete, AbsencePanneau, Liste, Section, Texte } from '@/components/absences/details-sheet';
import { RowAction, RowActions } from '@/components/data-table/row-action';
import { Notice, Vide } from '@/components/etudiant/panneau';
import { ConfirmDialog } from '@/components/feedback/confirm-dialog';
import { ICON } from '@/components/layout/app-sidebar';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { DateTimePicker } from '@/components/ui/date-time-picker';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Field } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { StatCard } from '@/components/ui/stat-card';
import { Stepper } from '@/components/ui/stepper';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { Textarea } from '@/components/ui/textarea';
import { envoyer } from '@/lib/inertia-form';
import { dateFr, sansAccents } from '@/lib/text';
import { cn } from '@/lib/utils';
import { CHAMPS_ETAPE_ABSENCE, demandeAbsenceSchema, dureeAbsence, type DemandeAbsence, type TypeAbsence } from '@/schemas/absence';

type Ton = 'success' | 'warning' | 'danger' | 'neutral' | 'info';

/** Demande de l'étudiant connecté (App\Services\EtudiantAbsences::presenter). */
type Absence = {
    id: string;
    numero: string;
    deposeeLe: string | null;
    depart: string;
    retour: string;
    duree: string;
    type: string;
    motif: string;
    statut: { code: string; libelle: string; ton: Ton };
    decideeLe: string | null;
    commentaire: string | null;
    /** Demande supprimée par l'administration : elle reste visible par l'étudiant. */
    supprimeeLe: string | null;
    motifSuppression: string | null;
    urls: { fiche: string; annuler: string | null };
};

type FormulaireAbsence = {
    url: string;
    nom: string | null;
    matricule: string | null;
    /** Numéro de table au bac, donné seulement à défaut de matricule. */
    numero_table: string | null;
    chambre: string | null;
    residence: string | null;
    /** Heure du serveur, `aaaa-mm-jjThh:mm`. */
    maintenant: string;
    joursCourte: number;
    types: Record<TypeAbsence, string>;
};

export type AbsenceProps = {
    demandes: Absence[];
    /** Choix des filtres : code du statut ou du type → libellé. */
    filtres: { statuts: Record<string, string>; types: Record<TypeAbsence, string> };
    /** null si l'étudiant n'est pas logé en cité (raison dans `blocage`). */
    formulaire: FormulaireAbsence | null;
    blocage: string | null;
};

const TOUS = 'tous';

/** Indicateurs du haut de page : chacun filtre la liste sur ses demandes. */
const INDICATEURS = [
    { code: TOUS, label: 'Toutes mes demandes', tone: 'blue' },
    { code: 'en_attente', label: 'En attente', tone: 'amber' },
    { code: 'accordee', label: 'Accordées', tone: 'green' },
    { code: 'rejetee', label: 'Rejetées', tone: 'red' },
    { code: 'annulee', label: 'Annulées', tone: 'neutral' },
] as const;

/** Contenu de la page « Autorisation d'absence » : indicateurs par statut, historique avec les détails et la fiche de chaque demande, formulaire en fenêtre modale. */
export function AbsencesEtudiant({ absence, nouvelle, onNouvelle }: { absence: AbsenceProps; nouvelle: boolean; onNouvelle: (ouvert: boolean) => void }) {
    const { demandes, filtres, formulaire, blocage } = absence;
    const [recherche, setRecherche] = useState('');
    const [statut, setStatut] = useState(TOUS);
    const [type, setType] = useState(TOUS);
    const [detail, setDetail] = useState<Absence | null>(null);
    const [aAnnuler, setAAnnuler] = useState<Absence | null>(null);
    const [envoi, setEnvoi] = useState(false);

    const filtreActif = recherche.trim() !== '' || statut !== TOUS || type !== TOUS;
    const visibles = useMemo(() => {
        const terme = sansAccents(recherche.trim());
        return demandes.filter(
            (item) =>
                (statut === TOUS || item.statut.code === statut) &&
                (type === TOUS || item.type === filtres.types[type as TypeAbsence]) &&
                (!terme || sansAccents(`${item.numero} ${item.motif} ${item.depart} ${item.retour}`).includes(terme)),
        );
    }, [demandes, filtres, recherche, statut, type]);
    const reinitialiser = () => {
        setRecherche('');
        setStatut(TOUS);
        setType(TOUS);
    };

    const annuler = async () => {
        if (!aAnnuler?.urls.annuler) return;
        setEnvoi(true);
        await envoyer(aAnnuler.urls.annuler, {});
        setEnvoi(false);
        setAAnnuler(null);
    };

    return (
        <>
            <div className="mb-5 grid grid-cols-2 gap-3 lg:grid-cols-5">
                {INDICATEURS.map(({ code, label, tone }) => (
                    <StatCard
                        key={code}
                        label={label}
                        value={code === TOUS ? demandes.length : demandes.filter((item) => item.statut.code === code).length}
                        tone={tone}
                        selected={statut === code}
                        onClick={() => setStatut(code)}
                        className={code === TOUS ? 'col-span-2 lg:col-span-1' : undefined}
                    />
                ))}
            </div>

            <section aria-label="Demandes d’autorisation d’absence" className="flex flex-col gap-4 rounded-brand border bg-white p-4 md:p-5">
                {blocage && <Notice icone={InfoIcone}>{blocage}</Notice>}

                {demandes.length > 0 && (
                    <div className="flex flex-col gap-3 sm:flex-row sm:flex-wrap sm:items-center">
                        <div className="w-full sm:w-64">
                            <Input
                                type="search"
                                icon={<Search {...ICON} />}
                                value={recherche}
                                onChange={(event) => setRecherche(event.target.value)}
                                placeholder="N° de demande, motif ou date"
                                aria-label="Rechercher une demande"
                                className="h-10"
                            />
                        </div>
                        <Filtre tous="Tous les statuts" aria="Filtrer par statut" valeur={statut} options={filtres.statuts} onChange={setStatut} />
                        <Filtre tous="Toutes les durées" aria="Filtrer par durée" valeur={type} options={filtres.types} onChange={setType} />
                        {filtreActif && (
                            <Button variant="ghost" size="sm" className="h-10" onClick={reinitialiser}>
                                <X className="size-4" aria-hidden /> Réinitialiser
                            </Button>
                        )}
                    </div>
                )}

                {visibles.length === 0 ? (
                    <Vide icone={CalendarOff}>{demandes.length ? 'Aucune demande ne correspond à ces critères.' : 'Vous n’avez déposé aucune demande d’absence.'}</Vide>
                ) : (
                    <div className="overflow-hidden rounded-brand border">
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead>Demande</TableHead>
                                    <TableHead>Départ</TableHead>
                                    <TableHead>Retour</TableHead>
                                    <TableHead>Durée</TableHead>
                                    <TableHead>Statut</TableHead>
                                    <TableHead className="text-right">
                                        <span className="sr-only">Actions</span>
                                    </TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {visibles.map((item) => (
                                    <TableRow key={item.id} onClick={() => setDetail(item)} className="cursor-pointer">
                                        <TableCell className="whitespace-nowrap">
                                            <p className="font-medium text-gray-900">{item.numero}</p>
                                            <p className="text-xs text-muted">{item.deposeeLe}</p>
                                        </TableCell>
                                        <TableCell className="whitespace-nowrap text-gray-900 tabular-nums">{item.depart}</TableCell>
                                        <TableCell className="whitespace-nowrap text-gray-900 tabular-nums">{item.retour}</TableCell>
                                        <TableCell className="whitespace-nowrap">
                                            <p className="text-gray-900">{item.duree}</p>
                                            <p className="text-xs text-muted">{item.type}</p>
                                        </TableCell>
                                        <TableCell className="min-w-44 whitespace-normal">
                                            <Badge variant={item.statut.ton}>{item.statut.libelle}</Badge>
                                            {item.decideeLe && <p className="mt-1 text-xs text-muted">Le {item.decideeLe}</p>}
                                            {item.commentaire && (
                                                <p className={cn('mt-1 text-xs break-words', item.statut.ton === 'danger' ? 'text-red-700' : 'text-muted')}>
                                                    {item.statut.ton === 'danger' ? 'Motif' : 'Observation'} : {item.commentaire}
                                                </p>
                                            )}
                                            {item.supprimeeLe && <p className="mt-1 text-xs text-red-700">Supprimée par l’administration le {item.supprimeeLe}</p>}
                                        </TableCell>
                                        <TableCell className="text-right" onClick={(e) => e.stopPropagation()}>
                                            <RowActions>
                                                <RowAction label="Voir les détails de la demande" icon={Eye} tone="view" onClick={() => setDetail(item)} />
                                                <RowAction label="Télécharger la fiche de demande" icon={Download} href={item.urls.fiche} />
                                                {item.urls.annuler && <RowAction label="Annuler la demande" icon={XCircle} tone="danger" onClick={() => setAAnnuler(item)} />}
                                            </RowActions>
                                        </TableCell>
                                    </TableRow>
                                ))}
                            </TableBody>
                        </Table>
                    </div>
                )}
            </section>

            <AbsencePanneau ouvert={detail !== null} onClose={() => setDetail(null)}>
                {detail && <Details absence={detail} />}
            </AbsencePanneau>
            {formulaire && (
                <Dialog open={nouvelle} onOpenChange={onNouvelle}>
                    <DialogContent className="max-w-2xl">
                        <DialogHeader>
                            <DialogTitle>Demander une autorisation d’absence</DialogTitle>
                            <DialogDescription>Pour quitter Bondoukou. Les champs marqués d’un astérisque (*) sont obligatoires.</DialogDescription>
                        </DialogHeader>
                        <FormulaireDemande formulaire={formulaire} onEnvoyee={() => onNouvelle(false)} />
                    </DialogContent>
                </Dialog>
            )}
            <ConfirmDialog
                open={!!aAnnuler}
                onOpenChange={(ouvert) => !ouvert && setAAnnuler(null)}
                title="Annuler cette demande d’absence ?"
                description={`La demande ${aAnnuler?.numero ?? ''} ne sera plus étudiée. Vous pourrez en déposer une autre.`}
                confirmLabel="Annuler la demande"
                onConfirm={annuler}
                processing={envoi}
                danger
            />
        </>
    );
}

/** Panneau latéral : détails d'une demande de l'étudiant et décision prise. */
function Details({ absence }: { absence: Absence }) {
    const rejetee = absence.statut.code === 'rejetee';

    return (
        <>
            <AbsenceEntete titre={`Demande ${absence.numero}`} detail={absence.deposeeLe ? `Déposée le ${absence.deposeeLe}` : 'Demande d’absence'} statut={absence.statut} />
            <div className="min-h-0 flex-1 space-y-6 overflow-y-auto px-5 py-5">
                <Section titre="Absence demandée">
                    <Liste
                        lignes={[
                            ['Départ', absence.depart],
                            ['Retour', absence.retour],
                            ['Durée', absence.duree],
                            ['Type', absence.type],
                        ]}
                    />
                </Section>
                <Section titre="Motif">
                    <Texte>{absence.motif}</Texte>
                </Section>
                {absence.decideeLe && (
                    <Section titre="Décision">
                        <Liste
                            lignes={[[rejetee ? 'Rejetée le' : 'Accordée le', absence.decideeLe]]}
                            className={rejetee ? 'border-red-200 bg-red-50' : 'border-secondary/40 bg-soft'}
                        />
                        {absence.commentaire && (
                            <div className="mt-3">
                                <p className="mb-1 text-xs text-muted">{rejetee ? 'Motif du rejet' : 'Observation'}</p>
                                <Texte className={rejetee ? 'bg-red-50' : 'bg-soft'}>{absence.commentaire}</Texte>
                            </div>
                        )}
                    </Section>
                )}
                {absence.supprimeeLe && (
                    <Section titre="Suppression par l’administration">
                        <Liste lignes={[['Supprimée le', absence.supprimeeLe]]} className="border-red-200 bg-red-50" />
                        {absence.motifSuppression && (
                            <div className="mt-3">
                                <p className="mb-1 text-xs text-muted">Motif de la suppression</p>
                                <Texte className="bg-red-50">{absence.motifSuppression}</Texte>
                            </div>
                        )}
                    </Section>
                )}
            </div>
        </>
    );
}

function Filtre({ tous, aria, valeur, options, onChange }: { tous: string; aria: string; valeur: string; options: Record<string, string>; onChange: (valeur: string) => void }) {
    return (
        <Select value={valeur} onValueChange={onChange}>
            <SelectTrigger className="h-10 w-full sm:w-48" aria-label={aria}>
                <SelectValue />
            </SelectTrigger>
            <SelectContent>
                <SelectItem value={TOUS}>{tous}</SelectItem>
                {Object.entries(options).map(([cle, libelle]) => (
                    <SelectItem key={cle} value={cle}>
                        {libelle}
                    </SelectItem>
                ))}
            </SelectContent>
        </Select>
    );
}

const ETAPES = ['Absence', 'Vérification'];

function FormulaireDemande({ formulaire, onEnvoyee }: { formulaire: FormulaireAbsence; onEnvoyee: () => void }) {
    const [etape, setEtape] = useState(0);
    const {
        register,
        control,
        handleSubmit,
        setError,
        trigger,
        getValues,
        setValue,
        formState: { errors, isSubmitting },
    } = useForm<DemandeAbsence>({
        resolver: zodResolver(demandeAbsenceSchema(formulaire.maintenant, formulaire.joursCourte)),
        defaultValues: { type: '', date_depart: '', date_retour: '', motif: '' },
        mode: 'onChange',
    });
    const valeurs = useWatch({ control });
    const type = valeurs.type as TypeAbsence | '';

    const allerA = async (cible: number) => {
        if (cible === 0 || (await trigger(CHAMPS_ETAPE_ABSENCE[0]))) setEtape(cible);
    };

    const soumettre = handleSubmit(
        async (donnees) => {
            await envoyer<DemandeAbsence>(formulaire.url, donnees, {
                onSuccess: onEnvoyee,
                onError: (erreurs) =>
                    Object.entries(erreurs).forEach(([cle, message]) => {
                        if (!(CHAMPS_ETAPE_ABSENCE[0] as string[]).includes(cle)) {
                            toast.error(message);
                            return;
                        }
                        setError(cle as keyof DemandeAbsence, { type: 'server', message });
                        setEtape(0);
                    }),
            });
        },
        () => setEtape(0),
    );

    return (
        <form
            noValidate
            onSubmit={(e) => {
                // Entrée à la première étape : passe à la vérification au lieu d'envoyer.
                if (etape === 0) {
                    e.preventDefault();
                    void allerA(1);
                } else void soumettre(e);
            }}
            className="flex min-h-0 flex-col"
        >
            <Stepper steps={ETAPES} current={etape} reached={ETAPES.length - 1} onStepClick={(cible) => void allerA(cible)} className="px-6" />

            <div className="flex min-h-0 flex-1 flex-col gap-4 overflow-y-auto p-4 px-6">
                {etape === 0 ? (
                    <>
                        <fieldset>
                            <legend className="mb-2 text-sm font-medium text-gray-800">
                                Type d’absence <span className="text-red-600">*</span>
                            </legend>
                            <div role="radiogroup" className="grid grid-cols-1 gap-2 sm:grid-cols-2">
                                {(Object.keys(formulaire.types) as TypeAbsence[]).map((valeur) => (
                                    <label
                                        key={valeur}
                                        htmlFor={`absence-type-${valeur}`}
                                        className={cn(
                                            'flex cursor-pointer items-center gap-2.5 rounded-brand border p-3 text-sm text-gray-900 transition-colors',
                                            type === valeur ? 'border-primary bg-soft' : errors.type ? 'border-red-500' : 'border-gray-200 hover:bg-surface',
                                        )}
                                    >
                                        <Checkbox
                                            id={`absence-type-${valeur}`}
                                            role="radio"
                                            checked={type === valeur}
                                            onCheckedChange={(coche) => {
                                                if (coche !== true) return;
                                                setValue('type', valeur, { shouldValidate: true });
                                                // Les dates doivent correspondre au type choisi.
                                                if (getValues('date_retour')) void trigger('date_retour');
                                            }}
                                            aria-invalid={!!errors.type || undefined}
                                        />
                                        {formulaire.types[valeur]}
                                    </label>
                                ))}
                            </div>
                            {errors.type?.message && (
                                <p role="alert" className="mt-1.5 text-xs font-medium text-red-600">
                                    {errors.type.message}
                                </p>
                            )}
                        </fieldset>
                        <Field id="absence-depart" label="Date et heure de départ" required error={errors.date_depart?.message}>
                            <Controller
                                control={control}
                                name="date_depart"
                                render={({ field }) => (
                                    <DateTimePicker
                                        id="absence-depart"
                                        value={field.value}
                                        onChange={(valeur) => {
                                            field.onChange(valeur);
                                            // La cohérence du retour dépend du départ.
                                            if (getValues('date_retour')) void trigger('date_retour');
                                        }}
                                        onBlur={field.onBlur}
                                        min={formulaire.maintenant}
                                        invalid={!!errors.date_depart}
                                    />
                                )}
                            />
                        </Field>
                        <Field id="absence-retour" label="Date et heure de retour" required error={errors.date_retour?.message}>
                            <Controller
                                control={control}
                                name="date_retour"
                                render={({ field }) => (
                                    <DateTimePicker
                                        id="absence-retour"
                                        value={field.value}
                                        onChange={field.onChange}
                                        onBlur={field.onBlur}
                                        min={valeurs.date_depart || formulaire.maintenant}
                                        heureParDefaut="18:00"
                                        invalid={!!errors.date_retour}
                                    />
                                )}
                            />
                        </Field>
                        <Field id="absence-motif" label="Motif de l’absence" required error={errors.motif?.message}>
                            <Textarea id="absence-motif" rows={4} placeholder="Ex. : visite familiale à Abidjan." invalid={!!errors.motif} {...register('motif')} />
                        </Field>
                    </>
                ) : (
                    <dl className="grid gap-x-6 gap-y-3 rounded-brand bg-surface p-3 text-sm sm:grid-cols-2">
                        <Info libelle="Nom complet" valeur={formulaire.nom} />
                        <Info libelle={formulaire.numero_table ? 'N° de table au bac' : 'Matricule étudiant'} valeur={formulaire.numero_table ?? formulaire.matricule} />
                        <Info libelle="Chambre" valeur={formulaire.chambre} />
                        <Info libelle="Cité" valeur={formulaire.residence} />
                        <Info libelle="Type d’absence" valeur={type && formulaire.types[type]} />
                        <Info libelle="Départ" valeur={dateHeure(valeurs.date_depart)} />
                        <Info libelle="Retour" valeur={dateHeure(valeurs.date_retour)} />
                        <Info libelle="Durée" valeur={dureeAbsence(valeurs.date_depart!, valeurs.date_retour!)} />
                        <div className="sm:col-span-2">
                            <Info libelle="Motif" valeur={valeurs.motif} />
                        </div>
                    </dl>
                )}
            </div>

            <div className="flex flex-col-reverse gap-2 border-t p-4 px-6 sm:flex-row sm:justify-between">
                {etape > 0 ? (
                    <Button variant="outline" onClick={() => setEtape(0)} disabled={isSubmitting} className="font-medium">
                        <ChevronLeft {...ICON} />
                        Précédent
                    </Button>
                ) : (
                    <span />
                )}
                {etape === 0 ? (
                    <Button key="suivant" onClick={() => void allerA(1)} className="font-medium">
                        Suivant
                        <ChevronRight {...ICON} />
                    </Button>
                ) : (
                    <Button key="envoyer" type="submit" disabled={isSubmitting} className="font-medium">
                        {isSubmitting ? <Loader2 {...ICON} className="animate-spin" /> : <Send {...ICON} />}
                        Envoyer la demande
                    </Button>
                )}
            </div>
        </form>
    );
}

const dateHeure = (valeur: string | undefined) => (valeur ? `${dateFr(valeur)} à ${valeur.slice(11, 16)}` : null);

function Info({ libelle, valeur }: { libelle: string; valeur: string | null | undefined }) {
    return (
        <div className="min-w-0">
            <dt className="text-xs text-muted">{libelle}</dt>
            <dd className={cn('break-words whitespace-pre-line', valeur ? 'text-gray-900' : 'text-gray-400')}>{valeur || 'Non renseigné'}</dd>
        </div>
    );
}
