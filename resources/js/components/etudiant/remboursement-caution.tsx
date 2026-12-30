import { zodResolver } from '@hookform/resolvers/zod';
import { BadgeCheck, Ban, CircleAlert, Eye, FileText, Info as InfoIcone, Loader2, Plus, ReceiptText, Send, Wallet } from 'lucide-react';
import { useState } from 'react';
import { Controller, useForm } from 'react-hook-form';
import { RowAction, RowActions } from '@/components/data-table/row-action';
import { Notice, Vide } from '@/components/etudiant/panneau';
import { ICON } from '@/components/layout/app-sidebar';
import { LienPdf } from '@/components/pdf/lien-pdf';
import { Badge } from '@/components/ui/badge';
import { Button, buttonVariants } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Field } from '@/components/ui/field';
import { Textarea } from '@/components/ui/textarea';
import { Dialog, DialogBody, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { Tooltip, TooltipContent, TooltipTrigger } from '@/components/ui/tooltip';
import { envoyer } from '@/lib/inertia-form';
import { cn } from '@/lib/utils';
import { demandeRemboursementSchema, refusSchema, type DemandeRemboursement, type RefusRemboursement } from '@/schemas/remboursement-caution';

type Ton = 'success' | 'warning' | 'danger' | 'neutral' | 'info';

type DossierRemboursement = {
    id: string;
    reference: string;
    statut: { code: string; libelle: string; ton: Ton };
    message: string | null;
    /** Montant refusé par l'étudiant, puis réponse du service (montant de nouveau à valider). */
    refus: { date: string | null; motif: string | null; reponse: string | null; enExamen: boolean } | null;
    origine: 'etudiant' | 'administration';
    deposeeLe: string | null;
    sortie: { chambre: string | null; residence: string | null; date: string | null };
    calcul: {
        estimation: boolean;
        caution: string | null;
        degradations: { libelle: string; montant: string | null }[];
        /** Loyers impayés à la sortie (vide avant le décompte). */
        loyers: { libelle: string; montant: string | null }[];
        totalRetenues: string | null;
        aRembourser: string | null;
        soldeDebiteur: string | null;
    };
    versement: { montant: string | null; mode: string; reference: string | null; date: string | null } | null;
    motifRejet: string | null;
    urls: { recu: string | null; decompte: string | null };
};

/** Données communes à la demande et à la validation du remboursement (versement en espèces, sans coordonnées). */
type AssistantRemboursement = {
    url: string;
    nom: string | null;
    matricule: string | null;
    sortie: { chambre: string | null; residence: string | null; date: string | null; cloturee: boolean };
    montant: string;
    /** Montant du décompte de sortie (définitif) ou caution versée (estimation avant l'état des lieux). */
    montantDefinitif: boolean;
    observations: string | null;
};

type FormulaireRemboursement = AssistantRemboursement & {
    apresRejet: boolean;
    /** Clôture d'une campagne : ce que l'étudiant perd en demandant le remboursement plutôt que de laisser sa caution. */
    avertissement: string | null;
};

/** Remboursement validé par le service : l'étudiant le valide à son tour. */
type ValidationRemboursement = AssistantRemboursement & { refusUrl: string };

export type RemboursementCautionProps = {
    dossier: DossierRemboursement | null;
    formulaire: FormulaireRemboursement | null;
    validation: ValidationRemboursement | null;
    message: string | null;
    precedents: { id: string; reference: string; chambre: string | null; statut: { libelle: string; ton: Ton }; montant: string | null; date: string | null; recuUrl: string | null }[];
};

/**
 * Onglet « Remboursement de caution » de Mes demandes : tableau des dossiers (le dossier suivi en tête), détail au clic
 * sur une ligne, formulaire de demande et validation du remboursement (après celle du service) en fenêtre modale.
 */
export function RemboursementCautionEtudiant({ caution }: { caution: RemboursementCautionProps }) {
    const { dossier, formulaire, validation, message, precedents } = caution;
    const [nouvelle, setNouvelle] = useState(false);
    const [suivi, setSuivi] = useState(false);
    const [aValider, setAValider] = useState(false);
    const [aRefuser, setARefuser] = useState(false);
    const titreFormulaire = formulaire?.apresRejet ? 'Nouvelle demande de remboursement' : 'Demander le remboursement de ma caution';
    const ouvrirValidation = () => {
        setSuivi(false);
        setAValider(true);
    };
    const ouvrirRefus = () => {
        setSuivi(false);
        setARefuser(true);
    };
    const montantDossier = dossier ? (dossier.versement?.montant ?? dossier.calcul.aRembourser ?? dossier.calcul.caution) : null;

    return (
        <div className="flex flex-col gap-4">
            <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                <div className="min-w-0">
                    <h3 className="text-sm font-medium text-gray-900">Demandes de remboursement de caution</h3>
                    {message && <p className="mt-0.5 text-xs text-muted">{message}</p>}                </div>
                <Button onClick={() => setNouvelle(true)} disabled={!formulaire} className="w-full font-medium sm:w-auto">
                    <Plus {...ICON} />
                    Nouvelle demande
                </Button>
            </div>

            {!dossier && precedents.length === 0 ? (
                <Vide icone={Wallet}>Vous n’avez déposé aucune demande de remboursement de caution.</Vide>
            ) : (
                <div className="overflow-hidden rounded-brand border">
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>Dossier</TableHead>
                                <TableHead>Chambre quittée</TableHead>
                                <TableHead>Montant</TableHead>
                                <TableHead>Date</TableHead>
                                <TableHead>Statut</TableHead>
                                <TableHead className="text-right">
                                    <span className="sr-only">Actions</span>
                                </TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {dossier && (
                                <TableRow onClick={() => setSuivi(true)} className={cn('cursor-pointer', validation && 'bg-accent/10 hover:bg-accent/20')}>
                                    <TableCell>
                                        <p className="font-medium whitespace-nowrap text-gray-900">Réf. {dossier.reference}</p>
                                        <p className="text-xs whitespace-nowrap text-muted">{dossier.origine === 'etudiant' ? 'Votre demande' : 'Ouvert par le service'}</p>
                                    </TableCell>
                                    <TableCell className="whitespace-nowrap">
                                        <p className="text-gray-900">Chambre {dossier.sortie.chambre ?? '—'}</p>
                                        {dossier.sortie.residence && <p className="text-xs text-muted">{dossier.sortie.residence}</p>}
                                    </TableCell>
                                    <TableCell className="whitespace-nowrap tabular-nums">
                                        <p className="text-gray-900">{montantDossier ?? '—'}</p>
                                        {!dossier.versement && dossier.calcul.estimation && <p className="text-xs text-muted">Caution versée (estimation)</p>}
                                    </TableCell>
                                    <TableCell className="whitespace-nowrap tabular-nums">{dossier.deposeeLe ?? '—'}</TableCell>
                                    <TableCell className="min-w-40 whitespace-normal">
                                        <Badge variant={dossier.statut.ton}>{dossier.statut.libelle}</Badge>
                                        {dossier.motifRejet && <p className="mt-1 text-xs text-red-700">Motif : {dossier.motifRejet}</p>}                                    </TableCell>
                                    <TableCell className="text-right" onClick={(e) => e.stopPropagation()}>
                                        <RowActions>
                                            <RowAction label="Voir le détail du dossier" icon={Eye} tone="view" onClick={() => setSuivi(true)} />
                                            {dossier.urls.recu && <RowAction label="Voir le reçu de remboursement" icon={ReceiptText} href={dossier.urls.recu} apercuPdf="Reçu de remboursement" />}
                                            {validation && (
                                                <>
                                                    <Tooltip>
                                                        <TooltipTrigger asChild>
                                                            <Button
                                                                variant="outline"
                                                                size="icon"
                                                                aria-label="Refuser le montant"
                                                                onClick={ouvrirRefus}
                                                                className="text-red-700 hover:bg-red-50 hover:text-red-700"
                                                            >
                                                                <Ban {...ICON} />
                                                            </Button>
                                                        </TooltipTrigger>
                                                        <TooltipContent sideOffset={4}>Refuser le montant</TooltipContent>
                                                    </Tooltip>
                                                    <Tooltip>
                                                        <TooltipTrigger asChild>
                                                            <Button size="icon" aria-label="Valider le remboursement" onClick={ouvrirValidation}>
                                                                <BadgeCheck {...ICON} />
                                                            </Button>
                                                        </TooltipTrigger>
                                                        <TooltipContent sideOffset={4}>Valider le remboursement</TooltipContent>
                                                    </Tooltip>
                                                </>
                                            )}
                                        </RowActions>
                                    </TableCell>
                                </TableRow>
                            )}
                            {precedents.map((item) => (
                                <TableRow key={item.id}>
                                    <TableCell>
                                        <p className="font-medium whitespace-nowrap text-gray-900">Réf. {item.reference}</p>
                                    </TableCell>
                                    <TableCell className="whitespace-nowrap">{item.chambre ? `Chambre ${item.chambre}` : '—'}</TableCell>
                                    <TableCell className="whitespace-nowrap tabular-nums">{item.montant ?? '—'}</TableCell>
                                    <TableCell className="whitespace-nowrap tabular-nums">{item.date ?? '—'}</TableCell>
                                    <TableCell>
                                        <Badge variant={item.statut.ton}>{item.statut.libelle}</Badge>
                                    </TableCell>
                                    <TableCell className="text-right">
                                        {item.recuUrl && (
                                            <RowActions>
                                                <RowAction label="Voir le reçu de remboursement" icon={ReceiptText} href={item.recuUrl} apercuPdf="Reçu de remboursement" />
                                            </RowActions>
                                        )}
                                    </TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                </div>
            )}

            {formulaire && (
                <Dialog open={nouvelle} onOpenChange={setNouvelle}>
                    <DialogContent className="max-w-2xl">
                        <DialogHeader>
                            <DialogTitle>{titreFormulaire}</DialogTitle>
                            <DialogDescription>Le remboursement est remis en espèces. Les champs marqués d’un astérisque (*) sont obligatoires.</DialogDescription>
                        </DialogHeader>
                        <DemandeRemboursementFormulaire formulaire={formulaire} avertissement={formulaire.avertissement} onEnvoyee={() => setNouvelle(false)} />
                    </DialogContent>
                </Dialog>
            )}
            {validation && (
                <Dialog open={aValider} onOpenChange={setAValider}>
                    <DialogContent className="max-w-2xl" aria-describedby={undefined}>
                        <DialogHeader>
                            <DialogTitle>Valider mon remboursement</DialogTitle>
                        </DialogHeader>
                        <DemandeRemboursementFormulaire
                            formulaire={validation}
                            validation
                            onEnvoyee={() => setAValider(false)}
                        />
                    </DialogContent>
                </Dialog>
            )}
            {validation && (
                <Dialog open={aRefuser} onOpenChange={setARefuser}>
                    <DialogContent className="max-w-lg">
                        <DialogHeader>
                            <DialogTitle>Refuser le montant proposé</DialogTitle>
                            <DialogDescription>
                                Montant proposé : {validation.montant}. Le service de l’hébergement réexaminera votre dossier ; aucun versement ne sera fait en attendant.
                            </DialogDescription>
                        </DialogHeader>
                        <RefusFormulaire url={validation.refusUrl} onAnnuler={() => setARefuser(false)} onEnvoye={() => setARefuser(false)} />
                    </DialogContent>
                </Dialog>
            )}
            {dossier && (
                <Dialog open={suivi} onOpenChange={setSuivi}>
                    <DialogContent className="max-w-3xl">
                        <DialogHeader>
                            <DialogTitle>Dossier de remboursement · réf. {dossier.reference}</DialogTitle>
                            <DialogDescription>
                                Chambre {dossier.sortie.chambre ?? '—'}
                                {dossier.sortie.residence ? ` · ${dossier.sortie.residence}` : ''}
                                {dossier.sortie.date ? ` · sortie le ${dossier.sortie.date}` : ''}
                            </DialogDescription>
                        </DialogHeader>
                        <DialogBody>
                            <SuiviRemboursement dossier={dossier} />
                        </DialogBody>
                        <DialogFooter>
                            <Button variant="outline" onClick={() => setSuivi(false)}>
                                Fermer
                            </Button>
                            {validation && (
                                <Button variant="outline" onClick={ouvrirRefus} className="font-medium text-red-700 hover:bg-red-50 hover:text-red-700">
                                    <Ban {...ICON} />
                                    Refuser le montant
                                </Button>
                            )}
                            {validation && (
                                <Button onClick={ouvrirValidation} className="font-medium">
                                    <BadgeCheck {...ICON} />
                                    Valider le remboursement
                                </Button>
                            )}
                        </DialogFooter>
                    </DialogContent>
                </Dialog>
            )}
        </div>
    );
}

function SuiviRemboursement({ dossier }: { dossier: DossierRemboursement }) {
    const { calcul, versement } = dossier;

    return (
        <div>
            <Badge variant={dossier.statut.ton}>{dossier.statut.libelle}</Badge>

            {dossier.message && (
                <Notice icone={InfoIcone} className="mt-3">
                    {dossier.message}
                </Notice>
            )}
            {dossier.refus && (
                <div className="mt-3 rounded-brand bg-amber-50 p-3 text-sm text-amber-800">
                    <p>
                        <span className="font-medium">Vous avez refusé le montant{dossier.refus.date ? ` le ${dossier.refus.date}` : ''} : </span>
                        {dossier.refus.motif}
                    </p>
                    {dossier.refus.enExamen && <p className="mt-1">Le service de l’hébergement réexamine votre dossier.</p>}
                    {dossier.refus.reponse && (
                        <p className="mt-1">
                            <span className="font-medium">Réponse du service : </span>
                            {dossier.refus.reponse}
                        </p>
                    )}
                </div>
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

            {/* Combien, et la date du versement une fois effectué (aucune date prévue n'est annoncée). */}
            <div className={cn('mt-4 grid gap-3', versement ? 'sm:grid-cols-3' : 'sm:grid-cols-2')}>
                <Chiffre libelle={calcul.estimation ? 'Caution versée' : 'Caution prise en compte'} valeur={calcul.caution} />
                <Chiffre
                    libelle={versement ? 'Montant remboursé' : 'Montant à rembourser'}
                    valeur={versement?.montant ?? calcul.aRembourser ?? 'Calculé après l’état des lieux'}
                    fort
                />
                {versement && <Chiffre libelle="Remboursée le" valeur={versement.date} />}
            </div>

            <div className="mt-4">
                <h3 className="mb-2 text-sm font-medium text-gray-900">Calcul du remboursement</h3>
                {calcul.estimation ? (
                    <p className="rounded-brand bg-surface p-3 text-sm text-muted">
                        Le calcul définitif sera établi lors de l’état des lieux de sortie : les éventuelles retenues pour dégradations seront déduites de votre
                        caution de {calcul.caution ?? '—'}.
                    </p>
                ) : (
                    <dl className="divide-y rounded-brand border text-sm">
                        <LigneCalcul libelle="Caution versée" valeur={calcul.caution} />
                        {calcul.degradations.map((d, index) => (
                            <LigneCalcul key={`${d.libelle}-${index}`} libelle={`Dégradation : ${d.libelle}`} valeur={`− ${d.montant}`} retenue />
                        ))}
                        {calcul.loyers.map((l) => (
                            <LigneCalcul key={l.libelle} libelle={l.libelle} valeur={`− ${l.montant}`} retenue />
                        ))}
                        {calcul.degradations.length === 0 && calcul.loyers.length === 0 && <LigneCalcul libelle="Retenues" valeur="Aucune" />}
                        <LigneCalcul libelle="Montant à rembourser" valeur={calcul.aRembourser} total />
                    </dl>
                )}
                {calcul.soldeDebiteur && (
                    <p className="mt-2 rounded-brand bg-amber-50 p-3 text-sm text-amber-800">
                        Les retenues dépassent la caution : {calcul.soldeDebiteur} restent à votre charge.
                    </p>
                )}
            </div>

            <dl className="mt-4 grid grid-cols-1 gap-x-6 gap-y-2 rounded-brand bg-surface p-3 text-sm sm:grid-cols-2">
                <Info libelle="Mode de versement" valeur={versement?.mode ?? 'Espèces'} />
                {versement?.reference && <Info libelle="N° de bordereau" valeur={versement.reference} />}
            </dl>

            {(dossier.urls.recu || dossier.urls.decompte) && (
                <div className="mt-4 flex flex-col gap-2 sm:flex-row">
                    {dossier.urls.recu && (
                        <LienPdf href={dossier.urls.recu} titre="Reçu de remboursement" description={`Dossier ${dossier.reference}`} className={cn(buttonVariants(), 'font-medium')}>
                            <ReceiptText {...ICON} />
                            Voir le reçu de remboursement
                        </LienPdf>
                    )}
                    {dossier.urls.decompte && (
                        <LienPdf href={dossier.urls.decompte} titre="Décompte de sortie" description={`Dossier ${dossier.reference}`} className={cn(buttonVariants({ variant: 'secondary' }), 'font-medium')}>
                            <FileText {...ICON} />
                            Voir le décompte de sortie
                        </LienPdf>
                    )}
                </div>
            )}
        </div>
    );
}

/**
 * Demande (route etudiants.remboursement-caution.store) ou validation (etudiants.remboursement-caution.valider) du
 * remboursement, en fenêtre modale. Aucun mode à choisir : l'administration rembourse en espèces. `onEnvoyee` : après
 * un envoi réussi.
 */
function DemandeRemboursementFormulaire({
    formulaire,
    avertissement = null,
    validation = false,
    onEnvoyee,
}: {
    formulaire: AssistantRemboursement;
    avertissement?: string | null;
    validation?: boolean;
    onEnvoyee: () => void;
}) {
    const {
        control,
        handleSubmit,
        setError,
        reset,
        formState: { errors, isSubmitting },
    } = useForm<DemandeRemboursement>({
        resolver: zodResolver(demandeRemboursementSchema),
        defaultValues: { observations: formulaire.observations ?? '', certification: false },
    });

    const soumettre = handleSubmit(async (donnees) => {
        await envoyer<DemandeRemboursement>(
            formulaire.url,
            { ...donnees, certification: donnees.certification ? 1 : 0 },
            {
                setError,
                champs: ['observations', 'certification'],
                onSuccess: () => {
                    reset();
                    onEnvoyee();
                },
            },
        );
    });

    return (
        <form onSubmit={soumettre} noValidate className="flex min-h-0 flex-col">
            <div className="flex min-h-0 flex-1 flex-col gap-4 overflow-y-auto p-4 px-6">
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
                {avertissement && (
                    <div className="flex items-start gap-2.5 rounded-brand bg-amber-50 p-3 text-sm text-amber-800">
                        <CircleAlert {...ICON} className="mt-0.5 shrink-0" />
                        <p>{avertissement}</p>
                    </div>
                )}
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
                            {validation
                                ? 'J’accepte ce montant, calculé par le décompte de sortie après déduction des retenues.'
                                : 'Je sais que le montant remboursé est celui du décompte de sortie, après déduction des retenues, et qu’il me sera remis en espèces.'}
                            <span className="ml-0.5 text-red-600">*</span>
                        </span>
                    </label>
                    {errors.certification && (
                        <p role="alert" className="mt-1.5 text-xs font-medium text-red-600">
                            {errors.certification.message}
                        </p>
                    )}
                </div>
            </div>

            <div className="flex justify-end border-t p-4 px-6">
                <Button type="submit" disabled={isSubmitting} className="w-full font-medium sm:w-auto">
                    {isSubmitting ? <Loader2 {...ICON} className="animate-spin" /> : validation ? <BadgeCheck {...ICON} /> : <Send {...ICON} />}
                    {validation ? 'Valider le remboursement' : 'Envoyer ma demande'}
                </Button>
            </div>
        </form>
    );
}

/** Refus du montant (etudiants.remboursement-caution.refuser), motif obligatoire. */
function RefusFormulaire({ url, onAnnuler, onEnvoye }: { url: string; onAnnuler: () => void; onEnvoye: () => void }) {
    const {
        register,
        handleSubmit,
        setError,
        formState: { errors, isSubmitting },
    } = useForm<RefusRemboursement>({ resolver: zodResolver(refusSchema), defaultValues: { motif_refus: '' } });

    const soumettre = handleSubmit(async (donnees) => {
        await envoyer<RefusRemboursement>(url, donnees, { setError, champs: ['motif_refus'], onSuccess: onEnvoye });
    });

    return (
        <form onSubmit={soumettre} noValidate className="flex min-h-0 flex-col">
            <DialogBody>
                <Field id="refus-motif" label="Motif du refus" required error={errors.motif_refus?.message}>
                    <Textarea
                        id="refus-motif"
                        rows={4}
                        maxLength={1000}
                        placeholder="Ex. : le loyer de novembre a déjà été payé."
                        invalid={!!errors.motif_refus}
                        {...register('motif_refus')}
                    />
                </Field>
            </DialogBody>
            <DialogFooter>
                <Button variant="outline" onClick={onAnnuler}>
                    Annuler
                </Button>
                <Button type="submit" disabled={isSubmitting} className="bg-red-600 font-medium hover:bg-red-700">
                    {isSubmitting ? <Loader2 {...ICON} className="animate-spin" /> : <Ban {...ICON} />}
                    Refuser le montant
                </Button>
            </DialogFooter>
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
