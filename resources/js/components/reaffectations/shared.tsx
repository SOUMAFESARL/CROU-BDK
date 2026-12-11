import { zodResolver } from '@hookform/resolvers/zod';
import { ChevronLeft, ChevronRight, Loader2, Save } from 'lucide-react';
import { useEffect, useMemo, useState } from 'react';
import { Controller, useForm, useWatch } from 'react-hook-form';
import { ComparaisonChambres } from '@/components/reaffectations/comparaison-chambres';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Combobox } from '@/components/ui/combobox';
import { Dialog, DialogBody, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Field } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Stepper } from '@/components/ui/stepper';
import { Textarea } from '@/components/ui/textarea';
import { champsManquants } from '@/lib/champs-manquants';
import { envoyer } from '@/lib/inertia-form';
import { dateFr } from '@/lib/text';
import {
    CHAMPS_ETAPE_NOUVELLE,
    MAX_DETAILS_REAFFECTATION,
    MAX_PRECISION_MOTIF,
    nouvelleReaffectationSchema,
    traitementReaffectationSchema,
    type NouvelleReaffectation,
    type TraitementReaffectation,
} from '@/schemas/reaffectation';

export type Sexe = 'm' | 'f' | null;
type Ton = 'success' | 'warning' | 'danger' | 'neutral' | 'info';

export type EtudiantResume = { id: string; nom: string | null; matricule: string | null; sexe: Sexe; pmr: boolean };

/** Ligne de la liste (ReaffectationController::presenter). */
export type ReaffectationLigne = {
    id: string;
    numero: string;
    date: string | null;
    type: 'reaffectation' | 'permutation';
    motif: 'sante' | 'conflit' | 'autre';
    motif_precision: string | null;
    /** Prise en charge souhaitée par l'étudiant (« Dans l’immédiat », « À partir du … »). */
    prise_en_charge: string | null;
    details: string | null;
    origine: 'etudiant' | 'admin';
    statut: { code: string; libelle: string; ton: Ton };
    etudiant: EtudiantResume | null;
    tiers: EtudiantResume | null;
    chambre_origine: string | null;
    chambre_origine_id: string;
    lit_origine: number | null;
    chambre_tiers: string | null;
    chambre_destination: string | null;
    numero_chambre_origine: string | null;
    numero_chambre_tiers: string | null;
    numero_chambre_destination: string | null;
    lit_destination: number | null;
    commentaire_decision: string | null;
    traite_par: string | null;
    traite_at: string | null;
    execute_at: string | null;
    etapes: { id: number; libelle: string; date: string | null; auteur: string; commentaire: string | null }[];
    /** Conformité des deux chambres (JSON), pour une demande à traiter. */
    url_comparaison: string | null;
    url_traiter: string | null;
};

/** Chambre en service avec au moins un lit libre (ReaffectationController::chambresLibres). */
export type ChambreLibre = {
    id: string;
    numero: string;
    lieu: string;
    cite_id: string;
    type: string | null;
    pmr: boolean;
    /** Public accepté : 'mixte', 'm', 'f', 'incomplet' ou 'conflit' (AttributionRules::sexeRequis). */
    sexe: string;
    sexeOccupants: string | null;
    lits: number[];
};

export type Resident = { id: string; nom: string | null; matricule: string | null; sexe: Sexe; pmr: boolean; chambre_id: string; chambre: string | null; lit: number | null };

export const TYPES: Record<ReaffectationLigne['type'], string> = { reaffectation: 'Réaffectation', permutation: 'Permutation' };

/** Pré-contrôle à l'écran (PMR, sexe de la chambre et des occupants) ; le serveur refait la vérification complète. */
export function chambreCompatible(chambre: ChambreLibre, etudiant: { sexe: Sexe; pmr: boolean } | null): boolean {
    if (!etudiant) return true;
    if (chambre.pmr && !etudiant.pmr) return false;
    if (chambre.sexe !== 'mixte' && chambre.sexe !== etudiant.sexe) return false;
    return !chambre.sexeOccupants || chambre.sexeOccupants === etudiant.sexe;
}

function optionsChambres(chambres: ChambreLibre[], etudiant: { sexe: Sexe; pmr: boolean } | null, exclue: string | null) {
    return chambres
        .filter((c) => c.id !== exclue && chambreCompatible(c, etudiant))
        .map((c) => ({
            value: c.id,
            label: `Chambre ${c.numero}`,
            description: [c.lieu, c.type, `${c.lits.length} lit${c.lits.length > 1 ? 's' : ''} libre${c.lits.length > 1 ? 's' : ''}`, c.pmr ? 'PMR' : null].filter(Boolean).join(' · '),
        }));
}

/** Choix de la chambre d'arrivée et du lit (lits libres de la chambre choisie). */
function ChoixChambre({
    chambres,
    etudiant,
    exclue,
    chambreId,
    numeroLit,
    onChambre,
    onLit,
    erreurChambre,
    erreurLit,
}: {
    chambres: ChambreLibre[];
    etudiant: { sexe: Sexe; pmr: boolean } | null;
    exclue: string | null;
    chambreId: string;
    numeroLit: string;
    onChambre: (id: string) => void;
    onLit: (lit: string) => void;
    erreurChambre?: string;
    erreurLit?: string;
}) {
    const options = useMemo(() => optionsChambres(chambres, etudiant, exclue), [chambres, etudiant, exclue]);
    const lits = chambres.find((c) => c.id === chambreId)?.lits ?? [];

    return (
        <div className="grid gap-4 sm:grid-cols-[1fr_10rem]">
            <Field id="reaffectation-chambre" label="Nouvelle chambre" required error={erreurChambre} hint={`${options.length} chambre${options.length > 1 ? 's' : ''} compatible${options.length > 1 ? 's' : ''} (sexe, PMR, lits libres).`}>
                <Combobox
                    id="reaffectation-chambre"
                    value={chambreId}
                    onChange={(valeur) => {
                        onChambre(valeur);
                        onLit('');
                    }}
                    options={options}
                    placeholder="Choisir une chambre"
                    searchPlaceholder="Numéro, bâtiment ou cité"
                    emptyMessage="Aucune chambre compatible avec un lit libre."
                    invalid={!!erreurChambre}
                />
            </Field>
            <Field id="reaffectation-lit" label="Lit" error={erreurLit} hint="Premier lit libre par défaut.">
                <Select value={numeroLit || 'auto'} onValueChange={(valeur) => onLit(valeur === 'auto' ? '' : valeur)} disabled={!chambreId}>
                    <SelectTrigger id="reaffectation-lit" invalid={!!erreurLit}>
                        <SelectValue />
                    </SelectTrigger>
                    <SelectContent>
                        <SelectItem value="auto">Automatique</SelectItem>
                        {lits.map((lit) => (
                            <SelectItem key={lit} value={String(lit)}>
                                Lit {lit}
                            </SelectItem>
                        ))}
                    </SelectContent>
                </Select>
            </Field>
        </div>
    );
}

/** Historique des étapes d'une demande. */
export function EtapesReaffectation({ etapes }: { etapes: ReaffectationLigne['etapes'] }) {
    return (
        <ol className="flex flex-col gap-3 border-l border-gray-200 py-1 pl-4">
            {etapes.map((etape) => (
                <li key={etape.id} className="relative">
                    <span aria-hidden className="absolute top-1.5 -left-[21px] size-2.5 rounded-full border-2 border-white bg-secondary" />
                    <p className="text-sm text-gray-900">
                        <span className="font-medium">{etape.libelle}</span>
                        <span className="text-muted"> · {etape.auteur}</span>
                    </p>
                    <p className="text-xs text-muted tabular-nums">{etape.date}</p>
                    {etape.commentaire && <p className="mt-1 rounded-brand bg-surface p-2 text-sm break-words whitespace-pre-line text-gray-900">{etape.commentaire}</p>}
                </li>
            ))}
        </ol>
    );
}

function Info({ libelle, valeur }: { libelle: string; valeur: string | null | undefined }) {
    return (
        <div className="min-w-0">
            <dt className="text-xs text-muted">{libelle}</dt>
            <dd className={valeur ? 'text-gray-900' : 'text-gray-400'}>{valeur || 'Non renseigné'}</dd>
        </div>
    );
}

/** Libellé du motif, avec la précision saisie pour « Autre motif ». */
export const libelleMotif = (ligne: Pick<ReaffectationLigne, 'motif' | 'motif_precision'>, motifs: Record<string, string>) =>
    `${motifs[ligne.motif] ?? ligne.motif}${ligne.motif === 'autre' && ligne.motif_precision ? ` : ${ligne.motif_precision}` : ''}`;

const nomEtudiant = (e: EtudiantResume | null) => (e ? [e.nom, e.matricule].filter(Boolean).join(' · ') : null);

/** Fiche d'une demande : résidents, chambres, explications et historique des étapes. */
export function DetailsDialog({ ligne, motifs, onClose }: { ligne: ReaffectationLigne | null; motifs: Record<string, string>; onClose: () => void }) {
    return (
        <Dialog open={ligne !== null} onOpenChange={(ouvert) => !ouvert && onClose()}>
            <DialogContent className="max-w-2xl">
                <DialogHeader>
                    <DialogTitle>
                        {ligne ? TYPES[ligne.type] : ''} {ligne?.numero}
                    </DialogTitle>
                    <DialogDescription>
                        {ligne?.origine === 'admin' ? 'Décidée par le service' : 'Demandée par l’étudiant'} le {dateFr(ligne?.date)}
                    </DialogDescription>
                </DialogHeader>
                {ligne && (
                    <DialogBody className="space-y-4">
                        <div className="flex flex-wrap items-center gap-2">
                            <Badge variant={ligne.statut.ton}>{ligne.statut.libelle}</Badge>
                        </div>
                        <dl className="grid grid-cols-1 gap-x-6 gap-y-3 text-sm sm:grid-cols-2">
                            <Info libelle={ligne.type === 'permutation' ? 'Premier résident' : 'Résident'} valeur={nomEtudiant(ligne.etudiant)} />
                            <Info libelle="Chambre de départ" valeur={ligne.chambre_origine ? `${ligne.chambre_origine}${ligne.lit_origine ? ` · lit ${ligne.lit_origine}` : ''}` : null} />
                            {ligne.type === 'permutation' && (
                                <>
                                    <Info libelle="Second résident" valeur={nomEtudiant(ligne.tiers)} />
                                    <Info libelle="Chambre du second résident" valeur={ligne.chambre_tiers} />
                                </>
                            )}
                            {ligne.prise_en_charge && <Info libelle="Prise en charge souhaitée" valeur={ligne.prise_en_charge} />}
                            {ligne.chambre_destination && (
                                <Info libelle="Chambre d’arrivée" valeur={`${ligne.chambre_destination}${ligne.lit_destination ? ` · lit ${ligne.lit_destination}` : ''}`} />
                            )}
                            {ligne.traite_par && <Info libelle="Traitée par" valeur={`${ligne.traite_par} · ${dateFr(ligne.traite_at)}`} />}
                        </dl>
                        <div>
                            <p className="mb-1.5 text-sm font-medium text-gray-800">Motif</p>
                            <p className="rounded-brand bg-surface p-3 text-sm break-words whitespace-pre-line text-gray-900">{libelleMotif(ligne, motifs)}</p>
                        </div>
                        {ligne.details && (
                            <div>
                                <p className="mb-1.5 text-sm font-medium text-gray-800">Explications</p>
                                <p className="max-h-40 overflow-y-auto rounded-brand bg-surface p-3 text-sm break-words whitespace-pre-line text-gray-900">{ligne.details}</p>
                            </div>
                        )}
                        <div>
                            <p className="mb-1.5 text-sm font-medium text-gray-800">Historique</p>
                            <EtapesReaffectation etapes={ligne.etapes} />
                        </div>
                    </DialogBody>
                )}
                <DialogFooter>
                    <Button variant="outline" size="sm" className="h-10" onClick={onClose}>
                        Fermer
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

/** Traitement d'une demande d'étudiant : validation (exécution immédiate) ou rejet motivé. */
export function TraiterDialog({ ligne, chambres, motifs, onClose }: { ligne: ReaffectationLigne | null; chambres: ChambreLibre[]; motifs: Record<string, string>; onClose: () => void }) {
    const permutation = ligne?.type === 'permutation';
    const {
        control,
        handleSubmit,
        reset,
        setValue,
        setError,
        formState: { errors, isSubmitting },
    } = useForm<TraitementReaffectation>({ resolver: zodResolver(traitementReaffectationSchema(permutation)), mode: 'onTouched' });
    const [decision, chambreId, numeroLit] = useWatch({ control, name: ['decision', 'chambre_id', 'numero_lit'] });
    // Faux si le contrôle des chambres a relevé un blocage : le serveur refuserait la validation.
    const [conforme, setConforme] = useState(true);

    useEffect(() => {
        setConforme(true);
        if (ligne) reset({ decision: undefined, commentaire: '', chambre_id: '', numero_lit: '' });
    }, [ligne, reset]);

    const onSubmit = async (valeurs: TraitementReaffectation) => {
        if (!ligne?.url_traiter) return;
        await envoyer<TraitementReaffectation>(
            ligne.url_traiter,
            { ...valeurs, numero_lit: valeurs.numero_lit || null, chambre_id: valeurs.chambre_id || null },
            { method: 'put', setError, champs: ['decision', 'commentaire', 'chambre_id', 'numero_lit'], onSuccess: onClose },
        );
    };

    return (
        <Dialog open={ligne !== null} onOpenChange={(ouvert) => !ouvert && !isSubmitting && onClose()}>
            <DialogContent className="max-w-3xl">
                <form onSubmit={handleSubmit(onSubmit)} noValidate className="flex min-h-0 flex-col">
                    <DialogHeader>
                        <DialogTitle>Traiter la demande {ligne?.numero}</DialogTitle>
                        <DialogDescription>
                            {ligne ? TYPES[ligne.type] : ''} · {nomEtudiant(ligne?.etudiant ?? null)}
                        </DialogDescription>
                    </DialogHeader>
                    <DialogBody className="space-y-4">
                        {ligne && (
                            <div>
                                <p className="mb-1.5 text-sm font-medium text-gray-800">Motif</p>
                                <p className="rounded-brand bg-surface p-3 text-sm break-words whitespace-pre-line text-gray-900">{libelleMotif(ligne, motifs)}</p>
                            </div>
                        )}
                        {ligne?.details && (
                            <div>
                                <p className="mb-1.5 text-sm font-medium text-gray-800">Explications de l’étudiant</p>
                                <p className="max-h-32 overflow-y-auto rounded-brand bg-surface p-3 text-sm break-words whitespace-pre-line text-gray-900">{ligne.details}</p>
                            </div>
                        )}
                        <dl className="grid grid-cols-1 gap-x-6 gap-y-2 text-sm sm:grid-cols-2">
                            <Info libelle="Chambre actuelle" valeur={ligne?.chambre_origine} />
                            {ligne?.prise_en_charge && <Info libelle="Prise en charge souhaitée" valeur={ligne.prise_en_charge} />}
                            {permutation && <Info libelle={`Chambre de ${ligne?.tiers?.nom ?? 'l’autre résident'}`} valeur={ligne?.chambre_tiers} />}
                        </dl>
                        {permutation && ligne?.url_comparaison && <ComparaisonChambres url={ligne.url_comparaison} onConforme={setConforme} />}
                        <fieldset>
                            <legend className="mb-2 text-sm font-medium text-gray-800">
                                Décision <span className="text-red-600">*</span>
                            </legend>
                            <div role="radiogroup" className="grid grid-cols-1 gap-2 sm:grid-cols-2">
                                {(
                                    [
                                        ['valider', permutation ? 'Valider : permuter les chambres' : 'Valider : réaffecter'],
                                        ['rejeter', 'Rejeter la demande'],
                                    ] as const
                                ).map(([valeur, libelle]) => (
                                    <label
                                        key={valeur}
                                        htmlFor={`traitement-decision-${valeur}`}
                                        className={`flex items-center gap-2.5 rounded-brand border p-3 text-sm transition-colors ${valeur === 'valider' && permutation && !conforme ? 'cursor-not-allowed text-gray-400' : 'cursor-pointer text-gray-900'} ${decision === valeur ? 'border-primary bg-[#EBF8DE]' : 'border-gray-200 hover:bg-surface'}`}
                                    >
                                        <Checkbox
                                            id={`traitement-decision-${valeur}`}
                                            role="radio"
                                            checked={decision === valeur}
                                            disabled={valeur === 'valider' && permutation && !conforme}
                                            onCheckedChange={(coche) => coche === true && setValue('decision', valeur, { shouldValidate: true })}
                                            aria-invalid={!!errors.decision || undefined}
                                        />
                                        {libelle}
                                    </label>
                                ))}
                            </div>
                            {errors.decision?.message && <p className="mt-1.5 text-xs font-medium text-red-600">{errors.decision.message}</p>}
                        </fieldset>
                        {decision === 'valider' && !permutation && ligne && (
                            <ChoixChambre
                                chambres={chambres}
                                etudiant={ligne.etudiant}
                                exclue={ligne.chambre_origine_id}
                                chambreId={chambreId ?? ''}
                                numeroLit={numeroLit ?? ''}
                                onChambre={(id) => setValue('chambre_id', id, { shouldValidate: true })}
                                onLit={(lit) => setValue('numero_lit', lit)}
                                erreurChambre={errors.chambre_id?.message}
                                erreurLit={errors.numero_lit?.message}
                            />
                        )}
                        {decision === 'valider' && !permutation && chambreId && ligne?.url_comparaison && (
                            <ComparaisonChambres url={ligne.url_comparaison} chambreId={chambreId} onConforme={setConforme} />
                        )}
                        {decision && (
                            <Field
                                id="traitement-commentaire"
                                label={decision === 'rejeter' ? 'Motif du rejet' : 'Commentaire'}
                                required={decision === 'rejeter'}
                                error={errors.commentaire?.message}
                                hint={decision === 'rejeter' ? 'Visible par l’étudiant.' : 'Facultatif · gardé dans l’historique.'}
                            >
                                <Controller
                                    control={control}
                                    name="commentaire"
                                    render={({ field }) => <Textarea id="traitement-commentaire" rows={3} maxLength={2000} invalid={!!errors.commentaire} {...field} />}
                                />
                            </Field>
                        )}
                    </DialogBody>
                    <DialogFooter>
                        <Button variant="outline" size="sm" className="h-10" onClick={onClose} disabled={isSubmitting}>
                            Annuler
                        </Button>
                        <Button type="submit" size="sm" className="h-10" disabled={isSubmitting || !decision || (decision === 'valider' && !conforme)}>
                            {isSubmitting ? <Loader2 className="size-4 animate-spin" aria-hidden /> : <Save className="size-4" aria-hidden />}
                            Enregistrer
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

const ETAPES_NOUVELLE = ['Opération', 'Chambre', 'Justification'];

/** Réaffectation ou permutation décidée par le service (conflit, raison de santé…), en 3 étapes ; exécutée à l'enregistrement. */
export function NouvelleDialog({
    ouvert,
    url,
    residents,
    chambres,
    motifs,
    onClose,
}: {
    ouvert: boolean;
    url: string;
    residents: Resident[];
    chambres: ChambreLibre[];
    motifs: Record<string, string>;
    onClose: () => void;
}) {
    const [etape, setEtape] = useState(0);
    const {
        control,
        handleSubmit,
        reset,
        setValue,
        setError,
        formState: { errors, isSubmitting },
    } = useForm<NouvelleReaffectation>({ resolver: zodResolver(nouvelleReaffectationSchema), mode: 'onTouched' });
    const valeurs = useWatch({ control });
    const resident = residents.find((r) => r.id === valeurs.etudiant_id) ?? null;
    const second = residents.find((r) => r.id === valeurs.etudiant_tiers_id) ?? null;
    const permutation = valeurs.type === 'permutation';
    const manquants = champsManquants(nouvelleReaffectationSchema, valeurs, CHAMPS_ETAPE_NOUVELLE, {
        type: 'Type d’opération',
        motif: 'Motif',
        motif_precision: 'Précision du motif',
        etudiant_id: 'Résident',
        etudiant_tiers_id: 'Second résident',
        chambre_id: 'Nouvelle chambre',
        details: 'Description de la situation',
    });

    useEffect(() => {
        if (ouvert) {
            reset({ type: undefined, motif: undefined, motif_precision: '', details: '', etudiant_id: '', etudiant_tiers_id: '', chambre_id: '', numero_lit: '' });
            setEtape(0);
        }
    }, [ouvert, reset]);

    const optionsResidents = (exclu: string | undefined) =>
        residents
            .filter((r) => r.id !== exclu)
            .map((r) => ({ value: r.id, label: r.nom ?? 'Résident', description: [r.matricule, r.chambre, r.lit ? `lit ${r.lit}` : null].filter(Boolean).join(' · ') }));

    const onSubmit = async (donnees: NouvelleReaffectation) => {
        await envoyer<NouvelleReaffectation>(
            url,
            {
                ...donnees,
                etudiant_tiers_id: donnees.type === 'permutation' ? donnees.etudiant_tiers_id : null,
                chambre_id: donnees.type === 'reaffectation' ? donnees.chambre_id : null,
                numero_lit: donnees.type === 'reaffectation' && donnees.numero_lit ? donnees.numero_lit : null,
            },
            {
                setError,
                champs: ['type', 'motif', 'motif_precision', 'details', 'etudiant_id', 'etudiant_tiers_id', 'chambre_id', 'numero_lit'],
                onSuccess: onClose,
            },
        );
    };
    const enErreur = (fautes: Partial<Record<keyof NouvelleReaffectation, unknown>>) =>
        setEtape(Math.max(0, CHAMPS_ETAPE_NOUVELLE.findIndex((champs) => champs.some((champ) => fautes[champ]))));
    const longueur = (valeurs.details ?? '').length;

    return (
        <Dialog open={ouvert} onOpenChange={(valeur) => !valeur && !isSubmitting && onClose()}>
            <DialogContent className="max-w-2xl">
                <form onSubmit={handleSubmit(onSubmit, enErreur)} noValidate className="flex min-h-0 flex-col">
                    <DialogHeader>
                        <DialogTitle>Nouvelle réaffectation ou permutation</DialogTitle>
                        <DialogDescription>Décision du service Accueil et Logements, exécutée dès l’enregistrement et gardée dans l’historique.</DialogDescription>
                    </DialogHeader>
                    <Stepper steps={ETAPES_NOUVELLE} current={etape} reached={ETAPES_NOUVELLE.length - 1} onStepClick={setEtape} />
                    <DialogBody className="space-y-4">
                        {etape === 0 && (
                            <>
                                <fieldset>
                                    <legend className="mb-2 text-sm font-medium text-gray-800">
                                        Type d’opération <span className="text-red-600">*</span>
                                    </legend>
                                    <div role="radiogroup" className="grid grid-cols-1 gap-2 sm:grid-cols-2">
                                        {(
                                            [
                                                ['reaffectation', 'Réaffectation', 'Le résident change de chambre.'],
                                                ['permutation', 'Permutation', 'Deux résidents échangent leurs chambres.'],
                                            ] as const
                                        ).map(([valeur, titre, description]) => (
                                            <label
                                                key={valeur}
                                                htmlFor={`nouvelle-type-${valeur}`}
                                                className={`flex cursor-pointer items-start gap-2.5 rounded-brand border p-3 transition-colors ${valeurs.type === valeur ? 'border-primary bg-[#EBF8DE]' : 'border-gray-200 hover:bg-surface'}`}
                                            >
                                                <Checkbox
                                                    id={`nouvelle-type-${valeur}`}
                                                    role="radio"
                                                    className="mt-0.5"
                                                    checked={valeurs.type === valeur}
                                                    onCheckedChange={(coche) => coche === true && setValue('type', valeur, { shouldValidate: true })}
                                                    aria-invalid={!!errors.type || undefined}
                                                />
                                                <span className="min-w-0">
                                                    <span className={`block text-sm ${valeurs.type === valeur ? 'font-medium text-primary' : 'text-gray-900'}`}>{titre}</span>
                                                    <span className="mt-0.5 block text-xs text-muted">{description}</span>
                                                </span>
                                            </label>
                                        ))}
                                    </div>
                                    {errors.type?.message && <p className="mt-1.5 text-xs font-medium text-red-600">{errors.type.message}</p>}
                                </fieldset>
                                <div className="grid gap-4 sm:grid-cols-2">
                                    <Field id="nouvelle-motif" label="Motif" required error={errors.motif?.message}>
                                        <Controller
                                            control={control}
                                            name="motif"
                                            render={({ field }) => (
                                                <Select value={field.value ?? ''} onValueChange={field.onChange}>
                                                    <SelectTrigger id="nouvelle-motif" invalid={!!errors.motif} onBlur={field.onBlur}>
                                                        <SelectValue placeholder="Choisir un motif" />
                                                    </SelectTrigger>
                                                    <SelectContent>
                                                        {Object.entries(motifs).map(([code, libelle]) => (
                                                            <SelectItem key={code} value={code}>
                                                                {libelle}
                                                            </SelectItem>
                                                        ))}
                                                    </SelectContent>
                                                </Select>
                                            )}
                                        />
                                    </Field>
                                    <Field id="nouvelle-etudiant" label={permutation ? 'Premier résident' : 'Résident'} required error={errors.etudiant_id?.message}>
                                        <Combobox
                                            id="nouvelle-etudiant"
                                            value={valeurs.etudiant_id ?? ''}
                                            onChange={(valeur) => {
                                                setValue('etudiant_id', valeur, { shouldValidate: true });
                                                setValue('chambre_id', '');
                                                setValue('numero_lit', '');
                                            }}
                                            options={optionsResidents(undefined)}
                                            placeholder="Choisir un résident"
                                            searchPlaceholder="Nom, matricule ou chambre"
                                            emptyMessage="Aucun résident."
                                            invalid={!!errors.etudiant_id}
                                        />
                                    </Field>
                                </div>
                                {valeurs.motif === 'autre' && (
                                    <Field id="nouvelle-motif-precision" label="Précisez le motif" required error={errors.motif_precision?.message}>
                                        <Controller
                                            control={control}
                                            name="motif_precision"
                                            render={({ field }) => (
                                                <Input
                                                    id="nouvelle-motif-precision"
                                                    maxLength={MAX_PRECISION_MOTIF}
                                                    invalid={!!errors.motif_precision}
                                                    {...field}
                                                    value={field.value ?? ''}
                                                />
                                            )}
                                        />
                                    </Field>
                                )}
                            </>
                        )}

                        {etape === 1 && (
                            <>
                                {resident && (
                                    <dl className="grid gap-x-6 gap-y-2 rounded-brand bg-surface p-3 text-sm sm:grid-cols-2">
                                        <Info libelle="Résident" valeur={[resident.nom, resident.matricule].filter(Boolean).join(' · ')} />
                                        <Info libelle="Chambre actuelle" valeur={resident.chambre ? `${resident.chambre}${resident.lit ? ` · lit ${resident.lit}` : ''}` : null} />
                                    </dl>
                                )}
                                {!valeurs.type && <p className="text-sm text-muted">Choisissez d’abord le type d’opération.</p>}
                                {permutation && (
                                    <Field id="nouvelle-tiers" label="Second résident" required error={errors.etudiant_tiers_id?.message} hint="Il prendra la chambre du premier résident, qui prendra la sienne.">
                                        <Combobox
                                            id="nouvelle-tiers"
                                            value={valeurs.etudiant_tiers_id ?? ''}
                                            onChange={(valeur) => setValue('etudiant_tiers_id', valeur, { shouldValidate: true })}
                                            options={optionsResidents(valeurs.etudiant_id).filter((o) => residents.find((r) => r.id === o.value)?.chambre_id !== resident?.chambre_id)}
                                            placeholder="Choisir un résident"
                                            searchPlaceholder="Nom, matricule ou chambre"
                                            emptyMessage="Aucun résident."
                                            invalid={!!errors.etudiant_tiers_id}
                                        />
                                    </Field>
                                )}
                                {valeurs.type === 'reaffectation' && (
                                    <ChoixChambre
                                        chambres={chambres}
                                        etudiant={resident}
                                        exclue={resident?.chambre_id ?? null}
                                        chambreId={valeurs.chambre_id ?? ''}
                                        numeroLit={valeurs.numero_lit ?? ''}
                                        onChambre={(id) => setValue('chambre_id', id, { shouldValidate: true })}
                                        onLit={(lit) => setValue('numero_lit', lit)}
                                        erreurChambre={errors.chambre_id?.message}
                                        erreurLit={errors.numero_lit?.message}
                                    />
                                )}
                            </>
                        )}

                        {etape === 2 && (
                            <>
                                <dl className="grid gap-x-6 gap-y-2 rounded-brand bg-surface p-3 text-sm sm:grid-cols-2">
                                    <Info libelle="Opération" valeur={valeurs.type ? TYPES[valeurs.type] : null} />
                                    <Info
                                        libelle="Motif"
                                        valeur={valeurs.motif ? libelleMotif({ motif: valeurs.motif, motif_precision: valeurs.motif_precision ?? null }, motifs) : null}
                                    />
                                    <Info libelle={permutation ? 'Premier résident' : 'Résident'} valeur={resident ? `${resident.nom ?? ''} · ${resident.chambre ?? ''}` : null} />
                                    {permutation ? (
                                        <Info libelle="Second résident" valeur={second ? `${second.nom ?? ''} · ${second.chambre ?? ''}` : null} />
                                    ) : (
                                        <Info
                                            libelle="Nouvelle chambre"
                                            valeur={(() => {
                                                const c = chambres.find((x) => x.id === valeurs.chambre_id);
                                                return c ? `Chambre ${c.numero} · ${c.lieu}${valeurs.numero_lit ? ` · lit ${valeurs.numero_lit}` : ''}` : null;
                                            })()}
                                        />
                                    )}
                                </dl>
                                <Field id="nouvelle-details" label="Description de la situation" required error={errors.details?.message} hint={`${longueur} / ${MAX_DETAILS_REAFFECTATION}`}>
                                    <Controller
                                        control={control}
                                        name="details"
                                        render={({ field }) => (
                                            <Textarea
                                                id="nouvelle-details"
                                                rows={4}
                                                maxLength={MAX_DETAILS_REAFFECTATION}
                                                placeholder="Ex. : conflit signalé le…, avis médical du…, mesures déjà prises."
                                                invalid={!!errors.details}
                                                {...field}
                                                value={field.value ?? ''}
                                            />
                                        )}
                                    />
                                </Field>
                                {manquants.length > 0 && <p className="text-xs text-red-700">À compléter : {manquants.map((m) => m.libelle).join(', ')}.</p>}
                            </>
                        )}
                    </DialogBody>
                    <DialogFooter className="sm:justify-between">
                        {etape > 0 ? (
                            <Button variant="outline" size="sm" className="h-10" onClick={() => setEtape(etape - 1)} disabled={isSubmitting}>
                                <ChevronLeft className="size-4" aria-hidden /> Précédent
                            </Button>
                        ) : (
                            <Button variant="outline" size="sm" className="h-10" onClick={onClose} disabled={isSubmitting}>
                                Annuler
                            </Button>
                        )}
                        {etape < ETAPES_NOUVELLE.length - 1 ? (
                            <Button key="suivant" size="sm" className="h-10" onClick={() => setEtape(etape + 1)}>
                                Suivant <ChevronRight className="size-4" aria-hidden />
                            </Button>
                        ) : (
                            <Button key="enregistrer" type="submit" size="sm" className="h-10" disabled={isSubmitting || manquants.length > 0}>
                                {isSubmitting ? <Loader2 className="size-4 animate-spin" aria-hidden /> : <Save className="size-4" aria-hidden />}
                                Exécuter
                            </Button>
                        )}
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
