import { zodResolver } from '@hookform/resolvers/zod';
import { ArrowLeft, ArrowRight, Building2, Check, Coins, DoorClosed, FileDown, Info, Landmark, Layers, Loader2, Save, ShieldAlert, User, X } from 'lucide-react';
import { useEffect, useMemo, useState, type ReactNode } from 'react';
import { Controller, useForm } from 'react-hook-form';
import { fcfa, StatutDemandeBadge, type Demande, type Option } from '@/components/departs/shared';
import { ConfirmDialog } from '@/components/feedback/confirm-dialog';
import { ICON } from '@/components/layout/app-sidebar';
import { Badge } from '@/components/ui/badge';
import { Button, buttonVariants } from '@/components/ui/button';
import { Combobox } from '@/components/ui/combobox';
import { DatePicker } from '@/components/ui/date-picker';
import { Dialog, DialogBody, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Field } from '@/components/ui/field';
import { InputSuggestions } from '@/components/ui/input-suggestions';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Stepper } from '@/components/ui/stepper';
import { Textarea } from '@/components/ui/textarea';
import { ChoixCarte, Encadre, Lignes } from '@/components/vie-residentielle/shared';
import { champsManquants } from '@/lib/champs-manquants';
import { envoyer } from '@/lib/inertia-form';
import { dateFr } from '@/lib/text';
import { cn } from '@/lib/utils';
import { aujourdHui } from '@/schemas/etat-des-lieux';
import {
    CHAMPS_DEMANDE,
    demandeSortieSchema,
    refusSchema,
    restitutionSchema,
    type DemandeSortie,
    type PorteeSortie,
    type Refus,
    type Restitution,
} from '@/schemas/departs';

export type ResidentSortie = {
    id: string;
    name: string;
    matricule: string | null;
    chambre: string | null;
    chambre_id: string;
    batiment: string | null;
    batiment_id: string | null;
    niveau: number | null;
    cite: string | null;
    cite_id: string | null;
    preavis: boolean;
};

const ETAPES_DEMANDE = ['Résidents', 'Sortie', 'Vérification'];

const PORTEES: { value: PorteeSortie; label: string; description: string; icone: ReactNode }[] = [
    { value: 'etudiant', label: 'Un étudiant', description: 'Un seul résident.', icone: <User {...ICON} /> },
    { value: 'chambre', label: 'Une chambre', description: 'Tous les occupants de la chambre.', icone: <DoorClosed {...ICON} /> },
    { value: 'etage', label: 'Un étage', description: 'Tous les résidents d’un niveau d’un bâtiment.', icone: <Layers {...ICON} /> },
    { value: 'batiment', label: 'Un bâtiment', description: 'Tous les résidents du bâtiment.', icone: <Building2 {...ICON} /> },
    { value: 'cite', label: 'Une cité', description: 'Tous les résidents de la cité.', icone: <Landmark {...ICON} /> },
];

const VIDE: DemandeSortie = { portee: 'etudiant', etudiant_id: '', chambre_id: '', batiment_id: '', niveau: '', cite_id: '', date_sortie_prevue: '', motif: '', observations: '' };

const CHAMPS_ENVOYES: (keyof DemandeSortie)[] = ['portee', 'etudiant_id', 'chambre_id', 'batiment_id', 'niveau', 'cite_id', 'date_sortie_prevue', 'motif', 'observations'];

const libelleNiveau = (niveau: number) => (niveau === 0 ? 'Rez-de-chaussée' : `Étage ${niveau}`);

const residentsTexte = (nombre: number) => `${nombre} résident${nombre > 1 ? 's' : ''}`;

/** Valeurs distinctes (clé → libellé et nombre de résidents), triées par libellé. */
function regrouper(residents: ResidentSortie[], cle: (r: ResidentSortie) => string | null, libelle: (r: ResidentSortie) => string, detail?: (r: ResidentSortie) => string | null) {
    const groupes = new Map<string, { value: string; label: string; detail: string | null; nombre: number }>();
    residents.forEach((r) => {
        const valeur = cle(r);
        if (!valeur) return;
        const groupe = groupes.get(valeur);
        if (groupe) groupe.nombre += 1;
        else groupes.set(valeur, { value: valeur, label: libelle(r), detail: detail?.(r) ?? null, nombre: 1 });
    });
    return [...groupes.values()].sort((a, b) => a.label.localeCompare(b.label, 'fr', { numeric: true }));
}

/** Résidents visés par la portée choisie (le serveur refait la même sélection sur les séjours en cours). */
function residentsConcernes(residents: ResidentSortie[], v: DemandeSortie): ResidentSortie[] {
    switch (v.portee) {
        case 'etudiant':
            return residents.filter((r) => r.id === v.etudiant_id);
        case 'chambre':
            return v.chambre_id ? residents.filter((r) => r.chambre_id === v.chambre_id) : [];
        case 'etage':
            return v.batiment_id && v.niveau !== '' ? residents.filter((r) => r.batiment_id === v.batiment_id && r.niveau === Number(v.niveau)) : [];
        case 'batiment':
            return v.batiment_id ? residents.filter((r) => r.batiment_id === v.batiment_id) : [];
        case 'cite':
            return v.cite_id ? residents.filter((r) => r.cite_id === v.cite_id) : [];
    }
}

/**
 * Nouvelle demande de sortie (préavis) saisie par l'administration, en 3 étapes : pour un étudiant, ou pour tous les résidents
 * en séjour d'une chambre, d'un étage d'un bâtiment, d'un bâtiment ou d'une cité (une demande par résident).
 * Le motif est choisi parmi les propositions ou saisi librement.
 */
export function NouvelleDemandeDialog({ open, onClose, url, residents, motifs }: { open: boolean; onClose: () => void; url: string; residents: ResidentSortie[]; motifs: Option[] }) {
    const [etape, setEtape] = useState(0);
    const {
        control,
        register,
        watch,
        reset,
        setValue,
        setError,
        clearErrors,
        getFieldState,
        handleSubmit,
        formState: { errors, isSubmitting },
    } = useForm<DemandeSortie>({ resolver: zodResolver(demandeSortieSchema), mode: 'onTouched', defaultValues: VIDE });

    useEffect(() => {
        if (open) {
            reset(VIDE);
            setEtape(0);
        }
    }, [open, reset]);

    const v = watch();
    const concernes = residentsConcernes(residents, v);
    const dejaEnPreavis = concernes.filter((r) => r.preavis).length;

    // Seuls les logements occupés sont proposés : une demande de sortie vise des résidents en séjour.
    const chambres = useMemo(
        () => regrouper(residents, (r) => r.chambre_id, (r) => `Chambre ${r.chambre ?? '—'}`, (r) => [r.batiment, r.cite].filter(Boolean).join(' · ') || null),
        [residents],
    );
    const batiments = useMemo(() => regrouper(residents, (r) => r.batiment_id, (r) => r.batiment ?? 'Bâtiment sans nom', (r) => r.cite), [residents]);
    const cites = useMemo(() => regrouper(residents, (r) => r.cite_id, (r) => r.cite ?? 'Cité sans nom'), [residents]);
    const niveaux = useMemo(
        () =>
            [...new Set(residents.filter((r) => r.batiment_id === v.batiment_id && r.niveau !== null).map((r) => r.niveau as number))]
                .sort((a, b) => a - b)
                .map((n) => ({ value: String(n), label: libelleNiveau(n), nombre: residents.filter((r) => r.batiment_id === v.batiment_id && r.niveau === n).length })),
        [residents, v.batiment_id],
    );

    const choisirPortee = (portee: PorteeSortie) => {
        setValue('portee', portee);
        clearErrors(['etudiant_id', 'chambre_id', 'batiment_id', 'niveau', 'cite_id']);
    };

    const libelleCible = (): string => {
        const r = concernes[0];
        switch (v.portee) {
            case 'etudiant':
                return r ? `${r.name}${r.matricule ? ` (${r.matricule})` : ''}` : '—';
            case 'chambre':
                return chambres.find((c) => c.value === v.chambre_id)?.label ?? '—';
            case 'etage': {
                const batiment = batiments.find((b) => b.value === v.batiment_id)?.label;
                return batiment && v.niveau !== '' ? `${libelleNiveau(Number(v.niveau))} · ${batiment}` : '—';
            }
            case 'batiment':
                return batiments.find((b) => b.value === v.batiment_id)?.label ?? '—';
            case 'cite':
                return cites.find((c) => c.value === v.cite_id)?.label ?? '—';
        }
    };

    // Navigation libre entre les étapes ; l'enregistrement exige les champs obligatoires (`manquants`) et au moins un résident.
    const allerA = (cible: number) => setEtape(cible);
    const manquants = champsManquants(demandeSortieSchema, v, CHAMPS_DEMANDE, {
        etudiant_id: 'Résident',
        chambre_id: 'Chambre',
        batiment_id: 'Bâtiment',
        niveau: 'Étage',
        cite_id: 'Cité',
        date_sortie_prevue: 'Date de sortie prévue',
        motif: 'Motif',
    });

    const enregistrer = handleSubmit(async (valeurs) => {
        const ok = await envoyer<DemandeSortie>(
            url,
            { ...valeurs, observations: valeurs.observations.trim() || null },
            {
                setError,
                champs: CHAMPS_ENVOYES,
                onError: () => undefined,
            },
        );
        if (ok) onClose();
        else {
            // Retour à la première étape fautive (erreurs serveur placées sous les champs).
            const index = CHAMPS_DEMANDE.findIndex((champs) => champs.some((champ) => getFieldState(champ).error));
            if (index >= 0) setEtape(index);
        }
    }, (fautes) => setEtape(Math.max(0, CHAMPS_DEMANDE.findIndex((champs) => champs.some((champ) => fautes[champ])))));

    return (
        <Dialog open={open} onOpenChange={(ouvert) => !ouvert && !isSubmitting && onClose()}>
            <DialogContent className="max-w-xl" aria-describedby={undefined}>
                <DialogHeader>
                    <DialogTitle>Nouvelle demande de sortie</DialogTitle>
                </DialogHeader>
                <Stepper steps={ETAPES_DEMANDE} current={etape} reached={ETAPES_DEMANDE.length - 1} onStepClick={allerA} />
                <form
                    noValidate
                    className="flex min-h-0 flex-1 flex-col"
                    onSubmit={(event) => {
                        event.preventDefault();
                        if (etape < ETAPES_DEMANDE.length - 1) void allerA(etape + 1);
                        else void enregistrer();
                    }}
                >
                    <DialogBody className="space-y-4">
                        {etape === 0 && (
                            <>
                                <fieldset>
                                    <legend className="mb-2 text-sm font-medium text-gray-800">
                                        Demande pour <span className="text-red-600">*</span>
                                    </legend>
                                    <div role="radiogroup" className="grid grid-cols-1 gap-2 sm:grid-cols-2">
                                        {PORTEES.map((p) => (
                                            <ChoixCarte key={p.value} actif={v.portee === p.value} onClick={() => choisirPortee(p.value)} titre={p.label} description={p.description} icone={p.icone} />
                                        ))}
                                    </div>
                                </fieldset>

                                {v.portee === 'etudiant' && (
                                    <Field id="ds-resident" label="Résident" required error={errors.etudiant_id?.message} hint="Seuls les résidents ayant un séjour en cours sont proposés.">
                                        <Controller
                                            control={control}
                                            name="etudiant_id"
                                            render={({ field }) => (
                                                <Combobox
                                                    id="ds-resident"
                                                    value={field.value}
                                                    onChange={field.onChange}
                                                    onBlur={field.onBlur}
                                                    invalid={!!errors.etudiant_id}
                                                    placeholder="Choisir le résident"
                                                    searchPlaceholder="Nom, matricule ou chambre…"
                                                    emptyMessage="Aucun résident en séjour."
                                                    options={residents.map((r) => ({
                                                        value: r.id,
                                                        label: r.name,
                                                        description: [r.matricule, r.chambre ? `Chambre ${r.chambre}` : null, r.preavis ? 'préavis déjà enregistré' : null].filter(Boolean).join(' · '),
                                                    }))}
                                                />
                                            )}
                                        />
                                    </Field>
                                )}

                                {v.portee === 'chambre' && (
                                    <Field id="ds-chambre" label="Chambre" required error={errors.chambre_id?.message} hint="Seules les chambres occupées sont proposées.">
                                        <Controller
                                            control={control}
                                            name="chambre_id"
                                            render={({ field }) => (
                                                <Combobox
                                                    id="ds-chambre"
                                                    value={field.value}
                                                    onChange={field.onChange}
                                                    onBlur={field.onBlur}
                                                    invalid={!!errors.chambre_id}
                                                    placeholder="Choisir la chambre"
                                                    searchPlaceholder="Numéro, bâtiment ou cité…"
                                                    emptyMessage="Aucune chambre occupée."
                                                    options={chambres.map((c) => ({ value: c.value, label: c.label, description: [c.detail, residentsTexte(c.nombre)].filter(Boolean).join(' · ') }))}
                                                />
                                            )}
                                        />
                                    </Field>
                                )}

                                {(v.portee === 'batiment' || v.portee === 'etage') && (
                                    <div className={cn('grid gap-4', v.portee === 'etage' && 'sm:grid-cols-2')}>
                                        <Field id="ds-batiment" label="Bâtiment" required error={errors.batiment_id?.message} hint="Seuls les bâtiments occupés sont proposés.">
                                            <Controller
                                                control={control}
                                                name="batiment_id"
                                                render={({ field }) => (
                                                    <Combobox
                                                        id="ds-batiment"
                                                        value={field.value}
                                                        onChange={(valeur) => {
                                                            field.onChange(valeur);
                                                            setValue('niveau', '');
                                                        }}
                                                        onBlur={field.onBlur}
                                                        invalid={!!errors.batiment_id}
                                                        placeholder="Choisir le bâtiment"
                                                        searchPlaceholder="Bâtiment ou cité…"
                                                        emptyMessage="Aucun bâtiment occupé."
                                                        options={batiments.map((b) => ({ value: b.value, label: b.label, description: [b.detail, residentsTexte(b.nombre)].filter(Boolean).join(' · ') }))}
                                                    />
                                                )}
                                            />
                                        </Field>
                                        {v.portee === 'etage' && (
                                            <Field id="ds-niveau" label="Étage" required error={errors.niveau?.message} hint={v.batiment_id ? undefined : 'Choisissez d’abord le bâtiment.'}>
                                                <Controller
                                                    control={control}
                                                    name="niveau"
                                                    render={({ field }) => (
                                                        <Select value={field.value || undefined} onValueChange={field.onChange} disabled={!v.batiment_id}>
                                                            <SelectTrigger id="ds-niveau" invalid={!!errors.niveau}>
                                                                <SelectValue placeholder="Choisir l’étage" />
                                                            </SelectTrigger>
                                                            <SelectContent>
                                                                {niveaux.map((n) => (
                                                                    <SelectItem key={n.value} value={n.value}>
                                                                        {n.label} · {residentsTexte(n.nombre)}
                                                                    </SelectItem>
                                                                ))}
                                                            </SelectContent>
                                                        </Select>
                                                    )}
                                                />
                                            </Field>
                                        )}
                                    </div>
                                )}

                                {v.portee === 'cite' && (
                                    <Field id="ds-cite" label="Cité" required error={errors.cite_id?.message} hint="Seules les cités occupées sont proposées.">
                                        <Controller
                                            control={control}
                                            name="cite_id"
                                            render={({ field }) => (
                                                <Select value={field.value || undefined} onValueChange={field.onChange}>
                                                    <SelectTrigger id="ds-cite" invalid={!!errors.cite_id}>
                                                        <SelectValue placeholder="Choisir la cité" />
                                                    </SelectTrigger>
                                                    <SelectContent>
                                                        {cites.map((c) => (
                                                            <SelectItem key={c.value} value={c.value}>
                                                                {c.label} · {residentsTexte(c.nombre)}
                                                            </SelectItem>
                                                        ))}
                                                    </SelectContent>
                                                </Select>
                                            )}
                                        />
                                    </Field>
                                )}

                                {dejaEnPreavis > 0 && (
                                    <Encadre ton="warning" icone={<Info {...ICON} />}>
                                        {v.portee === 'etudiant'
                                            ? 'Une demande est déjà en attente pour ce résident : elle sera remplacée par celle-ci.'
                                            : `${residentsTexte(dejaEnPreavis)} ${dejaEnPreavis > 1 ? 'ont' : 'a'} déjà une demande en attente : elle sera remplacée par celle-ci.`}
                                    </Encadre>
                                )}
                            </>
                        )}

                        {etape === 1 && (
                            <>
                                <div className="grid gap-4 sm:grid-cols-2">
                                    <Field id="ds-date" label="Date de sortie prévue" required error={errors.date_sortie_prevue?.message}>
                                        <Controller
                                            control={control}
                                            name="date_sortie_prevue"
                                            render={({ field }) => (
                                                <DatePicker id="ds-date" value={field.value} onChange={field.onChange} min={aujourdHui()} invalid={!!errors.date_sortie_prevue} />
                                            )}
                                        />
                                    </Field>
                                    <Field id="ds-motif" label="Motif" required error={errors.motif?.message} hint="Choisissez une proposition ou saisissez le motif.">
                                        <Controller
                                            control={control}
                                            name="motif"
                                            render={({ field }) => (
                                                <InputSuggestions
                                                    id="ds-motif"
                                                    name={field.name}
                                                    ref={field.ref}
                                                    value={field.value}
                                                    valeur={field.value}
                                                    maxLength={100}
                                                    placeholder="Ex. : Travaux de rénovation"
                                                    invalid={!!errors.motif}
                                                    suggestions={motifs.map((m) => m.label)}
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
                                <Field id="ds-obs" label="Observations" error={errors.observations?.message} hint="Facultatif : informations complémentaires.">
                                    <Textarea id="ds-obs" rows={3} maxLength={2000} placeholder="Ex. : Départ en stage à Abidjan." invalid={!!errors.observations} {...register('observations')} />
                                </Field>
                            </>
                        )}

                        {etape === 2 && (
                            <>
                                <Lignes
                                    lignes={[
                                        ['Demande pour', PORTEES.find((p) => p.value === v.portee)?.label ?? '—'],
                                        [v.portee === 'etudiant' ? 'Résident' : 'Logement', libelleCible()],
                                        ...(v.portee === 'etudiant'
                                            ? [['Chambre', concernes[0]?.chambre ?? '—'] as [string, string]]
                                            : [['Résidents concernés', concernes.length ? residentsTexte(concernes.length) : '—'] as [string, string]]),
                                        ['Sortie prévue', dateFr(v.date_sortie_prevue)],
                                        ['Motif', v.motif.trim() || '—'],
                                        ['Observations', v.observations.trim() || '—'],
                                    ]}
                                />
                                {concernes.length === 0 && manquants.length === 0 && (
                                    <Encadre ton="warning" icone={<Info {...ICON} />}>
                                        Aucun résident en séjour pour ce choix.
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
                            <Button type="submit" size="sm" className="h-10" disabled={isSubmitting || (etape === ETAPES_DEMANDE.length - 1 && (manquants.length > 0 || concernes.length === 0))}>
                                {etape < ETAPES_DEMANDE.length - 1 ? (
                                    <>
                                        Suivant <ArrowRight className="size-4" aria-hidden />
                                    </>
                                ) : (
                                    <>
                                        {isSubmitting ? <Loader2 className="size-4 animate-spin" aria-hidden /> : <Save className="size-4" aria-hidden />}
                                        Enregistrer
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

/** Approbation d'une demande : l'état des lieux de sortie devient possible. */
export function ApprobationDialog({ demande, onClose }: { demande: Demande | null; onClose: () => void }) {
    const [envoi, setEnvoi] = useState(false);
    const approuver = async () => {
        if (!demande?.urls.decision) return;
        setEnvoi(true);
        const ok = await envoyer(demande.urls.decision, { decision: 'approuvee' }, { method: 'put' });
        setEnvoi(false);
        if (ok) onClose();
    };

    return (
        <ConfirmDialog
            open={!!demande}
            onOpenChange={(ouvert) => !ouvert && onClose()}
            title="Approuver la demande de sortie ?"
            description={
                demande && (
                    <>
                        Sortie de <strong className="font-medium text-gray-900">{demande.etudiant}</strong> prévue le {dateFr(demande.date_sortie)}. L’état des lieux de sortie pourra
                        ensuite être réalisé ; il clôturera le séjour.
                    </>
                )
            }
            confirmLabel="Approuver"
            confirmIcon={<Check className="size-4" aria-hidden />}
            processing={envoi}
            onConfirm={() => void approuver()}
        />
    );
}

/** Refus d'une demande : motif obligatoire, communiqué dans l'historique. */
export function RefusDialog({ demande, onClose }: { demande: Demande | null; onClose: () => void }) {
    const {
        register,
        reset,
        setError,
        handleSubmit,
        formState: { errors, isSubmitting },
    } = useForm<Refus>({ resolver: zodResolver(refusSchema), defaultValues: { motif_decision: '' } });

    useEffect(() => {
        if (demande) reset({ motif_decision: '' });
    }, [demande, reset]);

    const refuser = handleSubmit(async (valeurs) => {
        if (!demande?.urls.decision) return;
        const ok = await envoyer<Refus>(
            demande.urls.decision,
            { decision: 'refusee', motif_decision: valeurs.motif_decision.trim() },
            { method: 'put', setError, champs: ['motif_decision'], onError: (autres) => Object.values(autres)[0] && setError('motif_decision', { type: 'server', message: Object.values(autres)[0] }) },
        );
        if (ok) onClose();
    });

    return (
        <ConfirmDialog
            open={!!demande}
            onOpenChange={(ouvert) => !ouvert && onClose()}
            title="Refuser la demande de sortie ?"
            description={demande && <>Le séjour de {demande.etudiant} se poursuit ; la demande passe dans l’historique.</>}
            confirmLabel="Refuser la demande"
            confirmIcon={<X className="size-4" aria-hidden />}
            danger
            processing={isSubmitting}
            onConfirm={() => void refuser()}
        >
            <Field id="refus-motif" label="Motif du refus" required error={errors.motif_decision?.message}>
                <Textarea id="refus-motif" rows={3} maxLength={2000} placeholder="Ex. : Préavis incomplet, loyers à régulariser." invalid={!!errors.motif_decision} {...register('motif_decision')} />
            </Field>
        </ConfirmDialog>
    );
}

/** Restitution de la caution restante après clôture du séjour. */
export function RestitutionDialog({ demande, modes, onClose }: { demande: Demande | null; modes: Option[]; onClose: () => void }) {
    const {
        control,
        reset,
        setError,
        handleSubmit,
        formState: { errors, isSubmitting },
    } = useForm<Restitution>({ resolver: zodResolver(restitutionSchema), defaultValues: { methode_paiement: '' } });

    useEffect(() => {
        if (demande) reset({ methode_paiement: '' });
    }, [demande, reset]);

    const restituer = handleSubmit(async (valeurs) => {
        if (!demande?.urls.restitution) return;
        const ok = await envoyer<Restitution>(demande.urls.restitution, valeurs, {
            setError,
            champs: ['methode_paiement'],
            onError: (autres) => Object.values(autres)[0] && setError('methode_paiement', { type: 'server', message: Object.values(autres)[0] }),
        });
        if (ok) onClose();
    });

    return (
        <ConfirmDialog
            open={!!demande}
            onOpenChange={(ouvert) => !ouvert && onClose()}
            title="Restituer la caution"
            description={
                demande && (
                    <>
                        <strong className="font-medium text-gray-900">{fcfa(demande.decompte?.caution_a_restituer)}</strong> à restituer à {demande.etudiant}. Un paiement « remboursé » est
                        enregistré.
                    </>
                )
            }
            confirmLabel="Enregistrer la restitution"
            confirmIcon={<Coins className="size-4" aria-hidden />}
            processing={isSubmitting}
            onConfirm={() => void restituer()}
        >
            <Field id="restitution-mode" label="Mode de restitution" required error={errors.methode_paiement?.message}>
                <Controller
                    control={control}
                    name="methode_paiement"
                    render={({ field }) => (
                        <Select value={field.value || undefined} onValueChange={field.onChange}>
                            <SelectTrigger id="restitution-mode" invalid={!!errors.methode_paiement}>
                                <SelectValue placeholder="Choisir le mode" />
                            </SelectTrigger>
                            <SelectContent>
                                {modes.map((m) => (
                                    <SelectItem key={m.value} value={m.value}>
                                        {m.label}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                    )}
                />
            </Field>
        </ConfirmDialog>
    );
}

/** Fiche d'une demande : informations, décision et décompte final. */
export function DetailDemandeDialog({ demande, onClose }: { demande: Demande | null; onClose: () => void }) {
    const d = demande?.decompte;

    return (
        <Dialog open={!!demande} onOpenChange={(ouvert) => !ouvert && onClose()}>
            <DialogContent className="max-w-2xl">
                {demande && (
                    <>
                        <DialogHeader>
                            <DialogTitle className="flex flex-wrap items-center gap-2">
                                Demande de sortie de {demande.etudiant} <StatutDemandeBadge statut={demande.statut} />
                            </DialogTitle>
                            <DialogDescription>{demande.matricule ?? 'Matricule non renseigné'}</DialogDescription>
                        </DialogHeader>
                        <DialogBody className="space-y-4">
                            {demande.expulsion && (
                                <Encadre ton="danger" icone={<ShieldAlert {...ICON} />}>
                                    Sortie consécutive à une expulsion{demande.expulsion_active ? ' (sanction active : la demande ne peut pas être refusée ici)' : ''}.
                                </Encadre>
                            )}
                            <Lignes
                                lignes={[
                                    ['Logement', [demande.chambre && `Chambre ${demande.chambre}`, demande.batiment, demande.cite].filter(Boolean).join(' · ')],
                                    ['Demande du', dateFr(demande.date_demande)],
                                    ['Sortie prévue le', dateFr(demande.date_sortie)],
                                    ['Motif', demande.motif],
                                    ['Observations', demande.observations],
                                    ...(demande.motif_decision ? [['Motif de la décision', demande.motif_decision] as [string, string]] : []),
                                ]}
                            />
                            {d && (
                                <section aria-labelledby="decompte-titre" className="space-y-2">
                                    <h3 id="decompte-titre" className="text-sm font-medium text-gray-900">
                                        Décompte final
                                    </h3>
                                    <Lignes
                                        lignes={[
                                            [`Pénalité de préavis (${d.preavis_effectif} / ${d.preavis_requis} jours)`, fcfa(d.penalite_preavis)],
                                            ...d.degradations.map((r) => [`Dégradation : ${r.element}${r.piece ? ` (${r.piece})` : ''}`, fcfa(r.montant)] as [string, string]),
                                            ['Total des retenues', <strong key="t" className="font-medium">{fcfa(d.total_retenues)}</strong>],
                                            ['Imputé sur la caution', fcfa(d.impute_caution)],
                                            ['Solde débiteur de l’étudiant', <span key="s" className={cn(d.solde_debiteur > 0 && 'font-medium text-red-700')}>{fcfa(d.solde_debiteur)}</span>],
                                            ['Caution à restituer', fcfa(d.caution_a_restituer)],
                                            [
                                                'Restitution',
                                                d.date_restitution ? (
                                                    <Badge key="r" variant="success">
                                                        {fcfa(d.caution_restituee)} le {dateFr(d.date_restitution)}
                                                        {d.mode_restitution ? ` · ${d.mode_restitution}` : ''}
                                                    </Badge>
                                                ) : d.caution_a_restituer > 0 ? (
                                                    <Badge key="r" variant="warning">En attente</Badge>
                                                ) : (
                                                    'Aucune caution à restituer'
                                                ),
                                            ],
                                        ]}
                                    />
                                </section>
                            )}
                        </DialogBody>
                        <DialogFooter>
                            {demande.urls.pdf && (
                                <a href={demande.urls.pdf} className={cn(buttonVariants({ variant: 'outline', size: 'sm' }), 'h-10')}>
                                    <FileDown {...ICON} aria-hidden /> Décompte PDF
                                </a>
                            )}
                            <Button size="sm" className="h-10" onClick={onClose}>
                                Fermer
                            </Button>
                        </DialogFooter>
                    </>
                )}
            </DialogContent>
        </Dialog>
    );
}
