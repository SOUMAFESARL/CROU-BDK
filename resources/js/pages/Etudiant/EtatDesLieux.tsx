import { zodResolver } from "@hookform/resolvers/zod";
import {
    ArrowLeft,
    Building2,
    CalendarDays,
    ChevronRight,
    CircleCheck,
    ClipboardCheck,
    FileDown,
    Hourglass,
    Info,
    KeyRound,
    Loader2,
    LogIn,
    LogOut,
    PenLine,
    PenTool,
    TrendingDown,
} from "lucide-react";
import { type ReactNode, useState } from "react";
import { Controller, useForm } from "react-hook-form";
import { FormulaireEntreeEdl } from "@/components/etudiant/formulaire-entree-edl";
import { Ligne, Notice, Panneau, Vide } from "@/components/etudiant/panneau";
import { VignettesEdl } from "@/components/etudiant/photos-edl";
import { SignaturePad } from "@/components/etudiant/signature-pad";
import { ICON } from "@/components/layout/app-sidebar";
import { EtudiantLayout } from "@/components/layout/etudiant-layout";
import { Separator } from '@/components/ui/separator';
import { Badge } from "@/components/ui/badge";
import { Button, buttonVariants } from "@/components/ui/button";
import { Checkbox } from "@/components/ui/checkbox";
import { Field } from "@/components/ui/field";
import { StatCard, type KpiTone } from "@/components/ui/stat-card";
import { envoyer } from "@/lib/inertia-form";
import { cn } from "@/lib/utils";
import { ETATS, signatureSortieSchema, type EquipementFourni, type Etat, type SignatureSortie } from "@/schemas/etat-des-lieux";

export type Lieu = { idCite: string; idBatiment: string; idChambre: string };

type Photo = { chemin: string; url: string | null };

type ElementConstat = { nom: string; etat: Etat | null; observation: string | null; photo: Photo | null };

type PieceConstat = { nom: string; photos: Photo[]; elements: ElementConstat[] };

export type Constat = {
    id: string;
    lieu: Lieu;
    date: string | null;
    dateAffichee: string | null;
    cles: number | null;
    observation: string | null;
    signatureCrou: string | null;
    signatureEtudiant: string | null;
    pieces: PieceConstat[];
    pdf: string;
    modifier: string;
};

type Logement = { cite: string | null; batiment: string | null; numero: string | null };

type Chambre = Lieu & Logement;

/** Constat de la liste « Mes états des lieux » (toutes chambres) : type et logement en plus. */
type ConstatListe = Constat & { type: "entree" | "sortie"; logement: Logement };

type EtatDesLieuxProps = {
    etudiant: { id: string; nom: string };
    chambre: Chambre | null;
    /** Équipements fournis avec la chambre : ceux de son type puis ceux affectés ensuite (EquipementsChambreEdl). */
    equipements: EquipementFourni[];
    entree: Constat | null;
    sortie: Constat | null;
    historique: ConstatListe[];
    urls: { enregistrer: string; chambre: string; maintenance: string };
};

/** Vue affichée : la liste des constats ou le détail d'un constat (la saisie de l'entrée s'ouvre dans une fenêtre). */
type Vue = { type: "liste" } | { type: "detail"; id: string };

const libelleLogement = (logement: Logement) => [logement.numero && `Chambre ${logement.numero}`, logement.batiment].filter(Boolean).join(" · ");

const RANG: Record<Etat, number> = { bon: 0, moyen: 1, mauvais: 2 };

/** Statut affiché d'un constat : libellé, teinte du KPI et variante du badge. */
function statutEntree(entree: Constat | null): { libelle: string; ton: KpiTone; badge: "success" | "warning" | "info" } {
    if (!entree) return { libelle: "À compléter", ton: "amber", badge: "warning" };
    if (entree.signatureCrou) return { libelle: "Validé par le CROU", ton: "green", badge: "success" };
    return { libelle: "En attente du CROU", ton: "blue", badge: "info" };
}

function statutSortie(sortie: Constat | null): { libelle: string; ton: KpiTone; badge: "success" | "warning" | "info" } {
    if (!sortie) return { libelle: "Non établi", ton: "neutral", badge: "info" };
    if (!sortie.signatureEtudiant) return { libelle: "À signer", ton: "amber", badge: "warning" };
    return { libelle: "Signé", ton: "green", badge: "success" };
}

/**
 * Page « État des lieux » : liste de tous les constats de l'étudiant (entrée et sortie, toutes chambres), puis détail
 * d'un constat au clic ; saisie de l'état des lieux d'entrée de la chambre actuelle et signature de celui de sortie.
 */
export default function EtatDesLieux({ etudiant, chambre, equipements, entree, sortie, historique, urls }: EtatDesLieuxProps) {
    const [vue, setVue] = useState<Vue>({ type: "liste" });
    const [saisie, setSaisie] = useState(false);
    const se = statutEntree(entree);
    const ss = statutSortie(sortie);
    const elements = entree?.pieces.flatMap((p) => p.elements) ?? [];
    const aSurveiller = elements.filter((e) => e.etat === "moyen" || e.etat === "mauvais").length;
    const modifiable = !!chambre && (!entree || !entree.signatureCrou);
    const lieu = chambre ? [chambre.numero && `Chambre ${chambre.numero}`, chambre.batiment, chambre.cite].filter(Boolean).join(" · ") : null;
    const selection = vue.type === "detail" ? historique.find((c) => c.id === vue.id) ?? null : null;
    const retour = () => setVue({ type: "liste" });

    return (
        <EtudiantLayout title="État des lieux">
            <header className="mb-5 min-w-0">
                <h1 className="page-title text-xl font-medium text-gray-900">État des lieux</h1>
                <p className="mt-1 text-sm text-muted">
                    {lieu
                        ? `Constats de votre logement (${lieu}), annexés à votre contrat de location.`
                        : "Constats de votre logement à l’entrée et à la sortie, annexés à votre contrat de location."}
                </p>
            </header>
            <Separator className="mb-5" />

            <div className="flex flex-col gap-5">
                <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
                    <StatCard label="Entrée" value={<span className="text-base">{se.libelle}</span>} tone={se.ton} highlight={!entree && !!chambre} />
                    <StatCard label="Sortie" value={<span className="text-base">{ss.libelle}</span>} tone={ss.ton} highlight={ss.libelle === "À signer"} />
                    <StatCard label="Pièces inspectées" value={entree?.pieces.length ?? 0} tone="plum" extra={elements.length ? `${elements.length} éléments` : undefined} />
                    <StatCard label="Éléments à surveiller" value={aSurveiller} tone={aSurveiller > 0 ? "red" : "neutral"} extra={aSurveiller > 0 ? "Moyen ou mauvais" : undefined} />
                </div>

                {vue.type !== "liste" && (
                    <div>
                        <Button variant="ghost" size="sm" onClick={retour} className="font-medium">
                            <ArrowLeft {...ICON} />
                            Retour à la liste
                        </Button>
                    </div>
                )}

                {saisie && chambre && modifiable && (
                    <FormulaireEntreeEdl
                        key={entree?.id ?? "nouveau"}
                        entree={entree}
                        lieu={chambre}
                        equipements={equipements ?? []}
                        etudiantId={etudiant.id}
                        urlCreation={urls.enregistrer}
                        fermer={() => setSaisie(false)}
                    />
                )}

                {selection ? (
                    <DetailConstat
                        constat={selection}
                        historique={historique}
                        etudiantId={etudiant.id}
                        entreeActuelle={selection.id === entree?.id}
                        sortieActuelle={selection.id === sortie?.id}
                        modifiable={modifiable}
                        modifier={() => setSaisie(true)}
                    />
                ) : !chambre && historique.length === 0 ? (
                    <Panneau surtitre="Logement" titre="Aucune chambre attribuée">
                        <Vide icone={ClipboardCheck}>
                            L’état des lieux se remplit une fois votre chambre attribuée et votre entrée confirmée. Revenez sur cette page le jour de
                            votre arrivée.
                        </Vide>
                    </Panneau>
                ) : (
                    <ListeConstats
                        historique={historique}
                        aRemplir={!!chambre && !entree}
                        remplir={() => setSaisie(true)}
                        ouvrir={(id) => setVue({ type: "detail", id })}
                    />
                )}

                {chambre && (
                    <div className="flex flex-wrap gap-x-5 gap-y-2">
                        <a href={urls.chambre} className="inline-flex items-center gap-1 text-sm font-medium text-primary hover:underline">
                            Voir ma chambre
                            <ChevronRight {...ICON} size={16} />
                        </a>
                        <a href={urls.maintenance} className="inline-flex items-center gap-1 text-sm font-medium text-primary hover:underline">
                            Signaler un problème au service technique
                            <ChevronRight {...ICON} size={16} />
                        </a>
                    </div>
                )}
            </div>
        </EtudiantLayout>
    );
}

/** Statut d'un constat de la liste : celui de l'entrée (signature du CROU) ou de la sortie (signature de l'étudiant). */
const statutConstat = (constat: ConstatListe) => (constat.type === "entree" ? statutEntree(constat) : statutSortie(constat));

/** Liste « Mes états des lieux » : une ligne par constat, cliquable pour en voir le détail. */
function ListeConstats({ historique, aRemplir, remplir, ouvrir }: { historique: ConstatListe[]; aRemplir: boolean; remplir: () => void; ouvrir: (id: string) => void }) {
    return (
        <Panneau surtitre="Historique" titre="Mes états des lieux">
            <div className="flex flex-col gap-3">
                {aRemplir && (
                    <Notice className="bg-amber-50 text-amber-800">
                        <span className="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between sm:gap-4">
                            <span>Votre état des lieux d’entrée n’est pas encore rempli. Faites-le dès votre arrivée dans la chambre.</span>
                            <Button size="sm" onClick={remplir} className="shrink-0 font-medium">
                                <PenLine {...ICON} />
                                Remplir l’état des lieux d’entrée
                            </Button>
                        </span>
                    </Notice>
                )}
                {historique.length === 0 ? (
                    <Vide icone={ClipboardCheck}>Aucun état des lieux enregistré pour le moment.</Vide>
                ) : (
                    <ul className="divide-y rounded-brand border">
                        {historique.map((constat) => {
                            const statut = statutConstat(constat);
                            const Icone = constat.type === "entree" ? LogIn : LogOut;
                            return (
                                <li key={constat.id}>
                                    <button
                                        type="button"
                                        onClick={() => ouvrir(constat.id)}
                                        className="flex w-full cursor-pointer items-center gap-3 px-3 py-3 text-left transition-colors hover:bg-surface focus-visible:bg-surface focus-visible:outline-none"
                                    >
                                        <span className="grid size-9 shrink-0 place-items-center rounded-brand bg-soft text-primary">
                                            <Icone {...ICON} />
                                        </span>
                                        <span className="grid min-w-0 flex-1 gap-1 sm:grid-cols-[10rem_1fr_8rem] sm:items-center sm:gap-4">
                                            <span className="text-sm font-medium text-gray-900">État des lieux {constat.type === "entree" ? "d’entrée" : "de sortie"}</span>
                                            <span className="min-w-0 truncate text-sm text-muted">
                                                {[libelleLogement(constat.logement), constat.logement.cite].filter(Boolean).join(" · ") || "—"}
                                            </span>
                                            <span className="text-sm text-muted tabular-nums">{constat.dateAffichee ?? "—"}</span>
                                        </span>
                                        <Badge variant={statut.badge} className="hidden shrink-0 sm:inline-flex">
                                            {statut.libelle}
                                        </Badge>
                                        <ChevronRight {...ICON} className="shrink-0 text-muted" aria-hidden />
                                        <span className="sr-only">Voir le détail</span>
                                    </button>
                                </li>
                            );
                        })}
                    </ul>
                )}
            </div>
        </Panneau>
    );
}

type DetailProps = {
    constat: ConstatListe;
    historique: ConstatListe[];
    etudiantId: string;
    /** Entrée de la chambre actuelle : modifiable tant que le CROU ne l'a pas signée. */
    entreeActuelle: boolean;
    /** Sortie de la chambre actuelle : à signer par l'étudiant. */
    sortieActuelle: boolean;
    modifiable: boolean;
    modifier: () => void;
};

/** Détail d'un constat de la liste ; la sortie est comparée à l'entrée de la même chambre. */
function DetailConstat({ constat, historique, etudiantId, entreeActuelle, sortieActuelle, modifiable, modifier }: DetailProps) {
    const pdf = (
        <a href={constat.pdf} target="_blank" rel="noopener noreferrer" className={cn(buttonVariants({ variant: "secondary" }), "font-medium")}>
            <FileDown {...ICON} />
            Télécharger le PDF
        </a>
    );

    if (constat.type === "entree") {
        const enAttente = entreeActuelle && modifiable;
        return (
            <>
                {enAttente && (
                    <Notice icone={Hourglass} className="bg-sky-50 text-sky-800">
                        Constat enregistré, en attente de la signature du CROU. Vous pouvez encore le modifier jusque-là.
                    </Notice>
                )}
                <ConsultationConstat
                    titre="État des lieux d’entrée"
                    constat={constat}
                    logement={constat.logement}
                    libelleCles="Clés remises"
                    actions={
                        <>
                            {enAttente && (
                                <Button onClick={modifier} className="font-medium">
                                    <PenLine {...ICON} />
                                    Modifier le constat
                                </Button>
                            )}
                            {pdf}
                        </>
                    }
                />
            </>
        );
    }

    const reference = historique.find((c) => c.type === "entree" && c.lieu.idChambre === constat.lieu.idChambre) ?? null;
    return (
        <>
            {constat.signatureEtudiant ? (
                <Notice icone={CircleCheck}>Vous avez signé l’état des lieux de sortie.</Notice>
            ) : sortieActuelle ? (
                <Notice icone={Info} className="bg-amber-50 text-amber-800">
                    Le CROU a établi l’état des lieux de sortie. Relisez les constatations, comparées à votre état d’entrée, puis signez en bas de
                    page.
                </Notice>
            ) : null}
            <ConsultationConstat titre="État des lieux de sortie" constat={constat} reference={reference} logement={constat.logement} libelleCles="Clés rendues" actions={pdf} />
            {sortieActuelle && !constat.signatureEtudiant && <SignerSortie sortie={constat} etudiantId={etudiantId} />}
        </>
    );
}

/** Élément correspondant de l'état d'entrée : même pièce et même nom, à défaut même position. */
function correspondant(reference: Constat | null | undefined, pieceIndex: number, piece: PieceConstat, elementIndex: number, element: ElementConstat) {
    if (!reference) return undefined;
    const meme = (a: string, b: string) => a.trim().toLowerCase() === b.trim().toLowerCase();
    const pieceRef = reference.pieces.find((p) => meme(p.nom, piece.nom)) ?? reference.pieces[pieceIndex];
    return pieceRef?.elements.find((e) => meme(e.nom, element.nom)) ?? pieceRef?.elements[elementIndex];
}

function BadgeEtat({ etat }: { etat: Etat | null }) {
    const option = ETATS.find((e) => e.code === etat);
    return <Badge variant={option?.ton ?? "neutral"}>{option?.libelle ?? "Non renseigné"}</Badge>;
}

type ConsultationProps = {
    titre: string;
    constat: Constat;
    /** État d'entrée, pour comparer chaque élément de la sortie. */
    reference?: Constat | null;
    logement: Logement;
    libelleCles: string;
    actions: ReactNode;
};

/** Constat en lecture seule : informations, pièces et éléments, observations et signatures. */
function ConsultationConstat({ titre, constat, reference, logement, libelleCles, actions }: ConsultationProps) {
    return (
        <Panneau surtitre={constat.dateAffichee ? `Constat du ${constat.dateAffichee}` : "Constat"} titre={titre}>
            <div className="flex flex-col gap-5">
                <ul className="-mx-2 grid sm:grid-cols-3">
                    <Ligne icone={Building2} libelle="Logement" titre={libelleLogement(logement) || "—"} detail={logement.cite} />
                    <Ligne icone={CalendarDays} libelle="Date" titre={constat.dateAffichee ?? "—"} />
                    <Ligne icone={KeyRound} libelle={libelleCles} titre={constat.cles ?? "—"} />
                </ul>

                {constat.pieces.length === 0 ? (
                    <Vide icone={ClipboardCheck}>Aucune pièce n’a été détaillée dans ce constat.</Vide>
                ) : (
                    <div className="flex flex-col gap-3">
                        {constat.pieces.map((piece, i) => (
                            <section key={`${piece.nom}-${i}`} className="rounded-brand border" aria-label={piece.nom}>
                                <h3 className="flex items-center justify-between gap-2 border-b bg-surface px-3 py-2.5 text-sm font-medium text-gray-900">
                                    {piece.nom || `Pièce ${i + 1}`}
                                    <span className="text-xs font-normal text-muted">
                                        {piece.elements.length} élément{piece.elements.length > 1 ? "s" : ""}
                                    </span>
                                </h3>
                                <ul className="divide-y">
                                    {piece.elements.map((element, j) => {
                                        const ref = correspondant(reference, i, piece, j, element);
                                        const degrade = !!(ref?.etat && element.etat && RANG[element.etat] > RANG[ref.etat]);
                                        return (
                                            <li key={`${element.nom}-${j}`} className="flex items-start gap-3 px-3 py-2.5">
                                                <div className="min-w-0 flex-1">
                                                    <p className="text-sm text-gray-900">{element.nom || `Élément ${j + 1}`}</p>
                                                    {element.observation && <p className="mt-0.5 text-xs text-muted">{element.observation}</p>}
                                                    {reference !== undefined && (
                                                        <p className={cn("mt-1 inline-flex items-center gap-1 text-xs", degrade ? "font-medium text-red-700" : "text-muted")}>
                                                            {degrade && <TrendingDown {...ICON} size={14} />}
                                                            À l’entrée : {ETATS.find((e) => e.code === ref?.etat)?.libelle ?? "non renseigné"}
                                                        </p>
                                                    )}
                                                </div>
                                                {element.photo?.url && (
                                                    <VignettesEdl photos={[element.photo]} libelle={`Photo de ${element.nom}`} />
                                                )}
                                                <BadgeEtat etat={element.etat} />
                                            </li>
                                        );
                                    })}
                                </ul>
                                {piece.photos.length > 0 && (
                                    <div className="border-t p-3">
                                        <p className="mb-2 text-xs text-muted">Photos de la pièce</p>
                                        <VignettesEdl photos={piece.photos} libelle={`Photo ${piece.nom}`} />
                                    </div>
                                )}
                            </section>
                        ))}
                    </div>
                )}

                {constat.observation && (
                    <section>
                        <h3 className="mb-1 text-xs text-muted">Observations générales</h3>
                        <p className="rounded-brand bg-surface p-3 text-sm whitespace-pre-line text-gray-900">{constat.observation}</p>
                    </section>
                )}

                <section className="grid gap-3 sm:grid-cols-2" aria-label="Signatures">
                    <CadreSignature libelle="Le CROU" image={constat.signatureCrou} attente="En attente de la signature du CROU" />
                    <CadreSignature libelle="L’étudiant" image={constat.signatureEtudiant} attente="En attente de votre signature" />
                </section>

                <div className="flex flex-wrap gap-2 border-t pt-4">{actions}</div>
            </div>
        </Panneau>
    );
}

function CadreSignature({ libelle, image, attente }: { libelle: string; image: string | null; attente: string }) {
    return (
        <div className="rounded-brand border p-3">
            <p className="mb-2 flex items-center gap-1.5 text-xs text-muted">
                <PenTool {...ICON} size={14} />
                {libelle}
            </p>
            {image ? (
                <img src={image} alt={`Signature : ${libelle}`} className="h-16 w-full object-contain" />
            ) : (
                <p className="grid h-16 place-items-center rounded-brand bg-surface text-xs text-muted">{attente}</p>
            )}
        </div>
    );
}

/** Signature de l'état des lieux de sortie établi par le CROU (dashboardController::updateEdl : l'étudiant n'ajoute que sa signature). */
function SignerSortie({ sortie, etudiantId }: { sortie: Constat; etudiantId: string }) {
    const {
        control,
        handleSubmit,
        formState: { errors, isSubmitting },
    } = useForm<SignatureSortie>({
        resolver: zodResolver(signatureSortieSchema),
        defaultValues: { signature_etudiant: null, lu: false as unknown as true },
    });

    const signer = handleSubmit(async ({ signature_etudiant }) => {
        await envoyer(
            sortie.modifier,
            {
                type_etat: "sortie",
                id_cite: sortie.lieu.idCite,
                id_batiment: sortie.lieu.idBatiment,
                id_chambre: sortie.lieu.idChambre,
                id_etudiant: etudiantId,
                signature_etudiant: signature_etudiant ?? "",
            },
            { method: "put" },
        );
    });

    return (
        <Panneau surtitre="Validation" titre="Signer l’état des lieux de sortie">
            <form onSubmit={signer} noValidate className="flex flex-col gap-4">
                <Controller
                    control={control}
                    name="lu"
                    render={({ field }) => (
                        <div className="space-y-1.5">
                            <label className="flex cursor-pointer items-start gap-2.5 text-sm text-gray-900">
                                <Checkbox checked={field.value === true} onCheckedChange={(v) => field.onChange(v === true)} aria-invalid={!!errors.lu || undefined} className="mt-0.5" />
                                J’ai relu les constatations du CROU et je confirme l’état des lieux de sortie.
                            </label>
                            {errors.lu && (
                                <p role="alert" className="text-xs font-medium text-red-600">
                                    {errors.lu.message}
                                </p>
                            )}
                        </div>
                    )}
                />
                <Field id="edl-signature-sortie" label="Votre signature" required error={errors.signature_etudiant?.message}>
                    <Controller
                        control={control}
                        name="signature_etudiant"
                        render={({ field }) => (
                            <SignaturePad id="edl-signature-sortie" value={field.value} onChange={field.onChange} invalid={!!errors.signature_etudiant} />
                        )}
                    />
                </Field>
                <Button type="submit" disabled={isSubmitting} className="w-full font-medium sm:w-fit">
                    {isSubmitting ? <Loader2 {...ICON} className="animate-spin" /> : <PenLine {...ICON} />}
                    Signer l’état des lieux de sortie
                </Button>
            </form>
        </Panneau>
    );
}
