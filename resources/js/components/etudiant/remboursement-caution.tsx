import { zodResolver } from '@hookform/resolvers/zod';
import { Banknote, Building2, ChevronLeft, ChevronRight, CircleAlert, Download, FileText, Info as InfoIcone, Landmark, Loader2, Send, Smartphone, Wallet } from 'lucide-react';
import { useState, type ReactNode } from 'react';
import { Controller, useForm, useWatch } from 'react-hook-form';
import { toast } from 'sonner';
import { Notice, Vide } from '@/components/etudiant/panneau';
import { ICON } from '@/components/layout/app-sidebar';
import { ChoixCarte } from '@/components/vie-residentielle/shared';
import { Badge } from '@/components/ui/badge';
import { Button, buttonVariants } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Field } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { Stepper } from '@/components/ui/stepper';
import { Textarea } from '@/components/ui/textarea';
import { champsManquants } from '@/lib/champs-manquants';
import { envoyer } from '@/lib/inertia-form';
import { avecFormatTelephone, formatTelephone, PROPS_TELEPHONE } from '@/lib/telephone';
import { cn } from '@/lib/utils';
import {
    CHAMPS_ETAPE_REMBOURSEMENT,
    demandeRemboursementSchema,
    MODES_MOBILES,
    ribNormalise,
    type DemandeRemboursement,
} from '@/schemas/remboursement-caution';

type Ton = 'success' | 'warning' | 'danger' | 'neutral' | 'info';
type EtatEtape = 'fait' | 'en_cours' | 'a_venir' | 'rejete';

type DossierRemboursement = {
    id: string;
    reference: string;
    statut: { code: string; libelle: string; ton: Ton };
    message: string | null;
    origine: 'etudiant' | 'administration';
    sortie: { chambre: string | null; residence: string | null; date: string | null };
    calcul: {
        estimation: boolean;
        caution: string | null;
        preavis: { requis: number; effectif: number; penalite: string | null; applique: boolean } | null;
        degradations: { libelle: string; montant: string | null }[];
        totalRetenues: string | null;
        aRembourser: string | null;
        soldeDebiteur: string | null;
    };
    /** Date limite du versement (décompte + délai de restitution du contrat), tant que le dossier est ouvert. */
    echeance: string | null;
    enRetard: boolean;
    delaiJours: number;
    coordonnees: { mode: string | null; telephone: string | null; titulaire: string | null; banque: string | null; rib: string | null };
    versement: { montant: string | null; mode: string; reference: string | null; date: string | null } | null;
    motifRejet: string | null;
    etapes: { cle: string; titre: string; date: string | null; etat: EtatEtape }[];
    urls: { recu: string | null; decompte: string | null };
};

type FormulaireRemboursement = {
    url: string;
    apresRejet: boolean;
    /** Dossier ouvert par le service : seules les coordonnées de versement sont demandées. */
    completer: boolean;
    nom: string | null;
    matricule: string | null;
    telephone: string | null;
    sortie: { chambre: string | null; residence: string | null; date: string | null; cloturee: boolean };
    montant: string;
    /** Montant du décompte de sortie (définitif) ou caution versée (estimation avant l'état des lieux). */
    montantDefinitif: boolean;
    modes: { code: string; libelle: string }[];
};

export type RemboursementCautionProps = {
    dossier: DossierRemboursement | null;
    formulaire: FormulaireRemboursement | null;
    message: string | null;
    precedents: { id: string; reference: string; statut: { libelle: string; ton: Ton }; montant: string | null; date: string | null; recuUrl: string | null }[];
};

const ICONES_MODE: Record<string, ReactNode> = {
    orange_money: <Smartphone {...ICON} />,
    mtn_money: <Smartphone {...ICON} />,
    moov_money: <Smartphone {...ICON} />,
    virement: <Landmark {...ICON} />,
    especes: <Banknote {...ICON} />,
};

const DESCRIPTIONS_MODE: Record<string, string> = {
    orange_money: 'Versement sur votre compte Orange Money.',
    mtn_money: 'Versement sur votre compte MTN Mobile Money.',
    moov_money: 'Versement sur votre compte Moov Money.',
    virement: 'Virement sur votre compte bancaire (RIB requis).',
    especes: 'Retrait à la caisse du CROU sur présentation d’une pièce d’identité.',
};

/** Onglet « Remboursement de caution » de Mes demandes : suivi du dossier, formulaire de demande et dossiers précédents. */
export function RemboursementCautionEtudiant({ caution }: { caution: RemboursementCautionProps }) {
    const { dossier, formulaire, message, precedents } = caution;

    return (
        <div className="flex flex-col gap-4">
            {dossier && <SuiviRemboursement dossier={dossier} />}
            {formulaire && <DemandeRemboursementFormulaire formulaire={formulaire} />}
            {!dossier && !formulaire && <Vide icone={Wallet}>{message ?? 'Aucune caution à rembourser pour le moment.'}</Vide>}

            {precedents.length > 0 && (
                <div>
                    <h3 className="mb-1 text-sm font-medium text-gray-900">Remboursements précédents</h3>
                    <ul className="-mx-2 divide-y">
                        {precedents.map((item) => (
                            <li key={item.id} className="flex items-start gap-3 px-2 py-2.5">
                                <span className="grid size-10 shrink-0 place-items-center rounded-brand bg-surface text-muted">
                                    <Wallet {...ICON} />
                                </span>
                                <div className="min-w-0 flex-1">
                                    <div className="flex flex-wrap items-center justify-between gap-2">
                                        <strong className="text-sm font-medium text-gray-900">Dossier {item.reference}</strong>
                                        <Badge variant={item.statut.ton}>{item.statut.libelle}</Badge>
                                    </div>
                                    <p className="text-xs text-muted">{[item.montant, item.date].filter(Boolean).join(' · ')}</p>
                                    {item.recuUrl && (
                                        <a href={item.recuUrl} className="mt-1 inline-flex items-center gap-1.5 text-xs font-medium text-primary hover:underline">
                                            <Download {...ICON} />
                                            Reçu de remboursement
                                        </a>
                                    )}
                                </div>
                            </li>
                        ))}
                    </ul>
                </div>
            )}
        </div>
    );
}

function SuiviRemboursement({ dossier }: { dossier: DossierRemboursement }) {
    const { calcul, versement } = dossier;
    const quand = versement
        ? { libelle: 'Remboursée le', valeur: versement.date }
        : dossier.echeance
          ? { libelle: 'Versement prévu au plus tard le', valeur: dossier.echeance }
          : { libelle: 'Délai de versement', valeur: `${dossier.delaiJours} jours après l’état des lieux` };

    return (
        <div className="rounded-brand border p-4">
            <div className="flex flex-wrap items-start justify-between gap-2">
                <div className="min-w-0">
                    <p className="text-xs text-muted">Dossier de remboursement · réf. {dossier.reference}</p>
                    <p className="text-base font-medium text-gray-900">
                        Chambre {dossier.sortie.chambre ?? '—'}
                        {dossier.sortie.residence && <span className="text-sm font-normal text-muted"> · {dossier.sortie.residence}</span>}
                    </p>
                    {dossier.sortie.date && <p className="text-xs text-muted">Sortie le {dossier.sortie.date}</p>}
                </div>
                <Badge variant={dossier.statut.ton}>{dossier.statut.libelle}</Badge>
            </div>

            {dossier.message && (
                <Notice icone={InfoIcone} className="mt-3">
                    {dossier.message}
                </Notice>
            )}
            {dossier.motifRejet && (
                <div className="mt-3 flex items-start gap-2.5 rounded-brand bg-red-50 p-3 text-sm text-red-700">
                    <CircleAlert {...ICON} className="mt-0.5 shrink-0" />
                    <p>
                        <span className="font-medium">Motif du rejet : </span>
                        {dossier.motifRejet}
                    </p>
                </div>
            )}

            {/* Combien et quand : les deux réponses attendues par l'étudiant. */}
            <div className="mt-4 grid gap-3 sm:grid-cols-3">
                <Chiffre libelle={calcul.estimation ? 'Caution versée' : 'Caution prise en compte'} valeur={calcul.caution} />
                <Chiffre
                    libelle={versement ? 'Montant remboursé' : 'Montant à rembourser'}
                    valeur={versement?.montant ?? calcul.aRembourser ?? 'Calculé après l’état des lieux'}
                    fort
                />
                <Chiffre libelle={quand.libelle} valeur={quand.valeur} alerte={dossier.enRetard} />
            </div>

            <div className="mt-4 grid gap-5 lg:grid-cols-2">
                <div>
                    <h3 className="mb-2 text-sm font-medium text-gray-900">Calcul du remboursement</h3>
                    {calcul.estimation ? (
                        <p className="rounded-brand bg-surface p-3 text-sm text-muted">
                            Le calcul définitif sera établi lors de l’état des lieux de sortie : les éventuelles retenues (préavis non respecté, dégradations) seront déduites de votre
                            caution de {calcul.caution ?? '—'}.
                        </p>
                    ) : (
                        <dl className="divide-y rounded-brand border text-sm">
                            <LigneCalcul libelle="Caution versée" valeur={calcul.caution} />
                            {calcul.preavis?.applique && (
                                <LigneCalcul
                                    libelle={`Pénalité de préavis (${calcul.preavis.effectif} j sur ${calcul.preavis.requis} j requis)`}
                                    valeur={`− ${calcul.preavis.penalite}`}
                                    retenue
                                />
                            )}
                            {calcul.degradations.map((d, index) => (
                                <LigneCalcul key={`${d.libelle}-${index}`} libelle={`Dégradation : ${d.libelle}`} valeur={`− ${d.montant}`} retenue />
                            ))}
                            {!calcul.preavis?.applique && calcul.degradations.length === 0 && <LigneCalcul libelle="Retenues" valeur="Aucune" />}
                            <LigneCalcul libelle="Montant à rembourser" valeur={calcul.aRembourser} total />
                        </dl>
                    )}
                    {calcul.soldeDebiteur && (
                        <p className="mt-2 rounded-brand bg-amber-50 p-3 text-sm text-amber-800">
                            Les retenues dépassent la caution : {calcul.soldeDebiteur} restent à votre charge.
                        </p>
                    )}
                </div>

                <div>
                    <h3 className="mb-2 text-sm font-medium text-gray-900">Avancement</h3>
                    <ol className="flex flex-col gap-3 border-l border-gray-200 py-1 pl-4">
                        {dossier.etapes.map((etape) => (
                            <li key={etape.cle} className="relative">
                                <span
                                    aria-hidden
                                    className={cn(
                                        'absolute top-1.5 -left-[21px] size-2.5 rounded-full border-2 border-white',
                                        etape.etat === 'fait' ? 'bg-secondary' : etape.etat === 'en_cours' ? 'bg-accent' : etape.etat === 'rejete' ? 'bg-red-500' : 'bg-gray-300',
                                    )}
                                />
                                <p className={cn('text-sm', etape.etat === 'a_venir' ? 'text-muted' : 'font-medium text-gray-900', etape.etat === 'rejete' && 'text-red-700')}>
                                    {etape.titre}
                                </p>
                                <p className="text-xs text-muted">{etape.date ?? (etape.etat === 'en_cours' ? 'En cours' : 'À venir')}</p>
                            </li>
                        ))}
                    </ol>
                </div>
            </div>

            {(dossier.coordonnees.mode || versement) && (
                <dl className="mt-4 grid grid-cols-1 gap-x-6 gap-y-2 rounded-brand bg-surface p-3 text-sm sm:grid-cols-2">
                    <Info libelle="Mode de versement demandé" valeur={dossier.coordonnees.mode} />
                    {dossier.coordonnees.telephone && <Info libelle="Numéro Mobile Money" valeur={formatTelephone(dossier.coordonnees.telephone)} />}
                    {dossier.coordonnees.titulaire && <Info libelle="Titulaire du compte" valeur={dossier.coordonnees.titulaire} />}
                    {dossier.coordonnees.banque && <Info libelle="Banque" valeur={dossier.coordonnees.banque} />}
                    {dossier.coordonnees.rib && <Info libelle="RIB" valeur={dossier.coordonnees.rib} />}
                    {versement && <Info libelle="Versé par" valeur={[versement.mode, versement.reference && `réf. ${versement.reference}`].filter(Boolean).join(' · ')} />}
                </dl>
            )}

            {(dossier.urls.recu || dossier.urls.decompte) && (
                <div className="mt-4 flex flex-col gap-2 sm:flex-row">
                    {dossier.urls.recu && (
                        <a href={dossier.urls.recu} className={cn(buttonVariants(), 'font-medium')}>
                            <Download {...ICON} />
                            Télécharger le reçu de remboursement
                        </a>
                    )}
                    {dossier.urls.decompte && (
                        <a href={dossier.urls.decompte} target="_blank" rel="noopener noreferrer" className={cn(buttonVariants({ variant: 'secondary' }), 'font-medium')}>
                            <FileText {...ICON} />
                            Décompte de sortie
                        </a>
                    )}
                </div>
            )}
        </div>
    );
}

const ETAPES = ['Mode de versement', 'Coordonnées', 'Confirmation'];

/** Assistant en 3 étapes de demande de remboursement (route etudiants.remboursement-caution.store). */
function DemandeRemboursementFormulaire({ formulaire }: { formulaire: FormulaireRemboursement }) {
    const [etape, setEtape] = useState(0);
    const {
        register,
        control,
        handleSubmit,
        setError,
        formState: { errors, isSubmitting },
    } = useForm<DemandeRemboursement>({
        resolver: zodResolver(demandeRemboursementSchema),
        defaultValues: {
            mode_versement: '',
            telephone_versement: formatTelephone(formulaire.telephone),
            titulaire: formulaire.nom ?? '',
            banque: '',
            rib: '',
            observations: '',
            certification: false,
        },
        mode: 'onTouched',
    });
    const valeurs = useWatch({ control });
    const manquants = champsManquants(demandeRemboursementSchema, valeurs, CHAMPS_ETAPE_REMBOURSEMENT, {
        mode_versement: 'Mode de versement',
        telephone_versement: 'Numéro Mobile Money',
        titulaire: 'Titulaire du compte',
        banque: 'Banque',
        rib: 'RIB',
        certification: 'Certification des informations',
    });
    const mode = valeurs.mode_versement ?? '';
    const mobile = MODES_MOBILES.includes(mode);
    const libelleMode = formulaire.modes.find((m) => m.code === mode)?.libelle;

    const soumettre = handleSubmit(
        async (donnees) => {
            await envoyer(
                formulaire.url,
                { ...donnees, rib: ribNormalise(donnees.rib), certification: donnees.certification ? 1 : 0 },
                {
                    onError: (erreurs) => {
                        // Erreurs serveur sous le champ concerné, puis retour à l'étape du premier champ fautif.
                        let fautive = -1;
                        Object.entries(erreurs).forEach(([cle, message]) => {
                            const index = CHAMPS_ETAPE_REMBOURSEMENT.findIndex((champs) => (champs as string[]).includes(cle));
                            if (index < 0) {
                                toast.error(message);
                                return;
                            }
                            setError(cle as keyof DemandeRemboursement, { type: 'server', message });
                            if (fautive < 0 || index < fautive) fautive = index;
                        });
                        if (fautive >= 0) setEtape(fautive);
                    },
                },
            );
        },
        (fautes) => setEtape(Math.max(0, CHAMPS_ETAPE_REMBOURSEMENT.findIndex((champs) => champs.some((champ) => fautes[champ])))),
    );

    return (
        <form onSubmit={soumettre} noValidate className="rounded-brand border">
            <div className="px-4 pt-4">
                <h3 className="text-sm font-medium text-gray-900">{formulaire.completer ? 'Indiquer où recevoir mon remboursement' : formulaire.apresRejet ? 'Nouvelle demande de remboursement' : 'Demander le remboursement de ma caution'}</h3>
                <p className="mt-0.5 text-xs text-muted">
                    Étape {etape + 1} sur {ETAPES.length} · Les champs marqués <span className="text-red-600">*</span> sont obligatoires.
                </p>
            </div>
            <Stepper steps={ETAPES} current={etape} reached={ETAPES.length - 1} onStepClick={setEtape} className="mt-3 px-4" />

            <div className="flex flex-col gap-4 p-4">
                {etape === 0 && (
                    <>
                        <dl className="grid gap-x-6 gap-y-2 rounded-brand bg-surface p-3 text-sm sm:grid-cols-2">
                            <Info libelle="Nom complet" valeur={formulaire.nom} />
                            <Info libelle="Matricule étudiant" valeur={formulaire.matricule} />
                            <Info libelle="Chambre quittée" valeur={formulaire.sortie.chambre ? `Chambre ${formulaire.sortie.chambre}${formulaire.sortie.residence ? ` · ${formulaire.sortie.residence}` : ''}` : null} />
                            <Info libelle={formulaire.sortie.cloturee ? 'Sortie le' : 'Sortie prévue le'} valeur={formulaire.sortie.date} />
                        </dl>
                        <Notice icone={Wallet}>
                            {formulaire.montantDefinitif ? (
                                <>
                                    Montant à rembourser selon votre décompte de sortie : <strong className="font-medium">{formulaire.montant}</strong>.
                                </>
                            ) : (
                                <>
                                    Caution versée : <strong className="font-medium">{formulaire.montant}</strong>. Le montant définitif sera calculé après l’état des lieux de sortie
                                    (retenues éventuelles déduites).
                                </>
                            )}
                        </Notice>
                        <Field id="remboursement-mode" label="Comment souhaitez-vous être remboursé ?" required error={errors.mode_versement?.message}>
                            <Controller
                                control={control}
                                name="mode_versement"
                                render={({ field }) => (
                                    <div id="remboursement-mode" role="radiogroup" aria-label="Mode de versement" className="grid gap-2 sm:grid-cols-2">
                                        {formulaire.modes.map((m) => (
                                            <ChoixCarte
                                                key={m.code}
                                                actif={field.value === m.code}
                                                onClick={() => field.onChange(m.code)}
                                                titre={m.libelle}
                                                description={DESCRIPTIONS_MODE[m.code]}
                                                icone={ICONES_MODE[m.code] ?? <Wallet {...ICON} />}
                                            />
                                        ))}
                                    </div>
                                )}
                            />
                        </Field>
                    </>
                )}

                {etape === 1 && (
                    <>
                        {!mode && <Vide icone={InfoIcone}>Choisissez d’abord le mode de versement à l’étape précédente.</Vide>}
                        {mode === 'especes' && (
                            <Notice icone={Banknote}>
                                Le remboursement vous sera remis à la caisse du CROU. Présentez-vous muni de votre pièce d’identité et de la référence de votre dossier.
                            </Notice>
                        )}
                        {mobile && (
                            <div className="grid gap-4 sm:grid-cols-2">
                                <Field id="remboursement-telephone" label={`Numéro ${libelleMode ?? 'Mobile Money'}`} required error={errors.telephone_versement?.message}>
                                    <Input
                                        id="remboursement-telephone"
                                        {...PROPS_TELEPHONE}
                                        invalid={!!errors.telephone_versement}
                                        {...avecFormatTelephone(register('telephone_versement'))}
                                    />
                                </Field>
                                <Field id="remboursement-titulaire" label="Titulaire du compte" required error={errors.titulaire?.message}>
                                    <Input id="remboursement-titulaire" placeholder="Nom inscrit sur le compte" invalid={!!errors.titulaire} {...register('titulaire')} />
                                </Field>
                            </div>
                        )}
                        {mode === 'virement' && (
                            <div className="grid gap-4 sm:grid-cols-2">
                                <Field id="remboursement-titulaire" label="Titulaire du compte" required error={errors.titulaire?.message}>
                                    <Input id="remboursement-titulaire" placeholder="Nom inscrit sur le compte" invalid={!!errors.titulaire} {...register('titulaire')} />
                                </Field>
                                <Field id="remboursement-banque" label="Banque" required error={errors.banque?.message}>
                                    <Input id="remboursement-banque" placeholder="Ex. : Société Générale Côte d’Ivoire" icon={<Building2 className="size-4" />} invalid={!!errors.banque} {...register('banque')} />
                                </Field>
                                <div className="sm:col-span-2">
                                    <Field id="remboursement-rib" label="RIB" required error={errors.rib?.message} hint="Code banque, guichet, numéro de compte et clé (24 caractères pour un RIB ivoirien).">
                                        <Input id="remboursement-rib" placeholder="CI000 00000 000000000000 00" autoComplete="off" invalid={!!errors.rib} {...register('rib')} />
                                    </Field>
                                </div>
                            </div>
                        )}
                        {mode && (
                            <Field id="remboursement-observations" label="Informations complémentaires" hint="Facultatif" error={errors.observations?.message}>
                                <Textarea id="remboursement-observations" rows={3} maxLength={1000} placeholder="Ex. : disponibilités pour un retrait à la caisse." invalid={!!errors.observations} {...register('observations')} />
                            </Field>
                        )}
                    </>
                )}

                {etape === 2 && (
                    <>
                        <dl className="grid gap-x-6 gap-y-2 rounded-brand bg-surface p-3 text-sm sm:grid-cols-2">
                            <Info libelle="Mode de versement" valeur={libelleMode} />
                            {mobile && <Info libelle="Numéro" valeur={valeurs.telephone_versement} />}
                            {mode && mode !== 'especes' && <Info libelle="Titulaire" valeur={valeurs.titulaire} />}
                            {mode === 'virement' && <Info libelle="Banque" valeur={valeurs.banque} />}
                            {mode === 'virement' && <Info libelle="RIB" valeur={valeurs.rib ? ribNormalise(valeurs.rib) : null} />}
                            <Info libelle={formulaire.montantDefinitif ? 'Montant à rembourser' : 'Caution versée'} valeur={formulaire.montant} />
                        </dl>
                        <div>
                            <label
                                htmlFor="remboursement-certification"
                                className={cn(
                                    'flex cursor-pointer items-start gap-3 rounded-brand border p-3 text-sm text-gray-900',
                                    errors.certification ? 'border-red-300 bg-red-50/40' : 'border-gray-300 hover:bg-surface',
                                )}
                            >
                                <Controller
                                    control={control}
                                    name="certification"
                                    render={({ field }) => (
                                        <Checkbox
                                            id="remboursement-certification"
                                            checked={field.value}
                                            onCheckedChange={(v) => field.onChange(v === true)}
                                            aria-invalid={!!errors.certification}
                                            className="mt-0.5"
                                        />
                                    )}
                                />
                                <span>
                                    Je certifie l’exactitude des informations de versement. Je sais que le montant remboursé est celui du décompte de sortie, après déduction des retenues.
                                    <span className="ml-0.5 text-red-600">*</span>
                                </span>
                            </label>
                            {errors.certification && (
                                <p role="alert" className="mt-1.5 text-xs font-medium text-red-600">
                                    {errors.certification.message}
                                </p>
                            )}
                        </div>
                        {manquants.length > 0 && (
                            <p className="rounded-brand bg-amber-50 p-3 text-sm text-amber-800">
                                À compléter : {manquants.map((m) => m.libelle).join(', ')}.
                            </p>
                        )}
                    </>
                )}
            </div>

            <div className="flex flex-col-reverse gap-2 border-t p-4 sm:flex-row sm:justify-between">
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
                        Envoyer ma demande
                    </Button>
                )}
            </div>
        </form>
    );
}

function Chiffre({ libelle, valeur, fort, alerte }: { libelle: string; valeur: string | null; fort?: boolean; alerte?: boolean }) {
    return (
        <div className={cn('rounded-brand border p-3', fort ? 'border-secondary/50 bg-soft' : 'bg-white', alerte && 'border-accent bg-accent/10')}>
            <p className="text-xs text-muted">{libelle}</p>
            <p className={cn('mt-0.5 text-sm text-gray-900', fort && 'text-base font-medium text-primary')}>{valeur ?? '—'}</p>
        </div>
    );
}

function LigneCalcul({ libelle, valeur, retenue, total }: { libelle: string; valeur: string | null; retenue?: boolean; total?: boolean }) {
    return (
        <div className={cn('flex items-baseline justify-between gap-4 px-3 py-2', total && 'bg-soft')}>
            <dt className={cn('min-w-0', total ? 'font-medium text-primary' : 'text-muted')}>{libelle}</dt>
            <dd className={cn('shrink-0 tabular-nums', retenue ? 'text-red-700' : 'text-gray-900', total && 'font-medium text-primary')}>{valeur ?? '—'}</dd>
        </div>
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
