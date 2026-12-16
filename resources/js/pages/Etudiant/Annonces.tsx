import { router } from "@inertiajs/react";
import {
    Heart,
    Link2,
    Megaphone,
    Paperclip,
    Search,
} from "lucide-react";
import { useEffect, useState } from "react";
import { toast } from "sonner";
import { PiecesJointes, type PieceJointe } from "@/components/annonces/piece-jointe";
import {
    PaginationSimple,
    Panneau,
    Vide,
    type PaginationSimpleProps,
} from "@/components/etudiant/panneau";
import { ICON } from "@/components/layout/app-sidebar";
import { EtudiantLayout } from "@/components/layout/etudiant-layout";
import { Separator } from '@/components/ui/separator';
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { RichTextView } from "@/components/ui/rich-text-editor";
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from "@/components/ui/select";
import {
    Sheet,
    SheetContent,
    SheetDescription,
    SheetHeader,
    SheetTitle,
} from "@/components/ui/sheet";
import { StatCard } from "@/components/ui/stat-card";
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from "@/components/ui/table";
import { cn } from "@/lib/utils";
import type { SharedProps } from "@/types/global";

type Ton = "danger" | "warning" | "neutral";

type Option = { cle: string; libelle: string };

type Annonce = {
    id: string;
    titre: string;
    extrait: string;
    /** HTML de l'éditeur admin, rendu par RichTextView (schéma Tiptap). */
    contenu: string;
    priorite: { cle: string; libelle: string; ton: Ton };
    publieeLe: string | null;
    /** Dernière modification par l'administration après publication, null si inchangée. */
    modifieeLe: string | null;
    /** Date de la liste : heure si publiée aujourd'hui, sinon jour et mois (année si passée). */
    dateCourte: string | null;
    expireLe: string | null;
    piecesJointes: PieceJointe[];
    /** L'étudiant a déjà ouvert l'annonce. */
    lue: boolean;
    /** L'étudiant a aimé l'annonce. */
    aime: boolean;
    jaimes: number;
    urlJaime: string;
    urlLecture: string;
};

type FiltresAnnonces = { priorite: string; search: string };

type AnnoncesProps = {
    compteurs: { toutes: number; lues: number; nonLues: number };
    filtres: FiltresAnnonces;
    priorites: Option[];
    annonces: Annonce[];
    pagination: PaginationSimpleProps;
    /** Annonce ouverte par un lien partagé (`?annonce=`). */
    selection: Annonce | null;
    urls: { page: string };
};

/** Valeur « tous » des listes (Radix Select n'accepte pas de valeur vide). */
const TOUS = "tous";

/**
 * Marque l'annonce lue : compteurs, badge du menu et point « non lue » mis à jour sur place (aucune visite Inertia),
 * puis enregistrement en arrière-plan. En cas d'échec, le badge revient à la prochaine navigation.
 */
function marquerLue({ id, urlLecture }: Annonce) {
    const lue = (annonce: Annonce) => (annonce.id === id ? { ...annonce, lue: true } : annonce);
    router.replace<SharedProps & AnnoncesProps>({
        preserveScroll: true,
        preserveState: true,
        props: (props) => ({
            ...props,
            compteurs: {
                ...props.compteurs,
                lues: Math.min(props.compteurs.toutes, props.compteurs.lues + 1),
                nonLues: Math.max(0, props.compteurs.nonLues - 1),
            },
            annonces: props.annonces.map(lue),
            selection: props.selection && lue(props.selection),
            menuEtudiant: props.menuEtudiant.map((groupe) => ({
                ...groupe,
                items: groupe.items.map((item) =>
                    item.page === "annonce" ? { ...item, badge: Math.max(0, item.badge - 1) } : item,
                ),
            })),
        }),
    });

    const jeton = document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? "";
    // keepalive : l'envoi aboutit même si l'étudiant change de page aussitôt.
    void fetch(urlLecture, {
        method: "POST",
        keepalive: true,
        headers: { Accept: "application/json", "X-Requested-With": "XMLHttpRequest", "X-CSRF-TOKEN": jeton },
    }).catch(() => undefined);
}

/** Page « Annonces » : actualités de la résidence adressées à l'étudiant, filtrables par priorité et recherche. */
export default function Annonces({
    compteurs,
    filtres,
    priorites,
    annonces,
    pagination,
    selection,
    urls,
}: AnnoncesProps) {
    const [saisie, setSaisie] = useState(filtres.search);
    // Annonce ouverte, retrouvée dans les props à chaque rechargement (compteur « J'aime » à jour).
    const [detailId, setDetailId] = useState<string | null>(selection?.id ?? null);
    const detail =
        annonces.find((a) => a.id === detailId) ?? (selection?.id === detailId ? selection : null);

    // Annonce ouverte (ligne ou lien partagé) : marquée lue sans recharger la page.
    useEffect(() => {
        if (detail && !detail.lue) marquerLue(detail);
    }, [detail?.id, detail?.lue]);

    /** Recharge la liste avec les filtres modifiés (la pagination repart de la première page). */
    const filtrer = (changement: Partial<FiltresAnnonces>) => {
        const url = new URL(urls.page, window.location.origin);
        Object.entries({ ...filtres, ...changement }).forEach(([cle, valeur]) => {
            if (valeur && valeur !== TOUS) url.searchParams.set(cle, valeur);
        });
        router.get(url.pathname + url.search, {}, {
            preserveState: true,
            preserveScroll: true,
            replace: true,
        });
    };

    // Recherche après une pause de frappe ; l'état de la page (saisie, panneau ouvert) est conservé.
    useEffect(() => {
        if (saisie.trim() === filtres.search) return;
        const minuterie = window.setTimeout(() => filtrer({ search: saisie.trim() }), 400);
        return () => window.clearTimeout(minuterie);
    }, [saisie]);

    const filtreActif = Boolean(filtres.priorite || filtres.search);

    return (
        <EtudiantLayout title="Annonces">
            <div className="flex flex-col gap-5">
                <header className="min-w-0">
                    <h1 className="page-title text-xl font-medium text-gray-900">Actualités</h1>
                    <p className="mt-2 text-sm text-muted">
                        Restez informé des dernières annonces de la résidence.
                    </p>
                </header>
                <Separator />

                <div className="grid gap-3 sm:grid-cols-3">
                    <StatCard label="Toutes les annonces" value={compteurs.toutes} tone="blue" />
                    <StatCard label="Lues" value={compteurs.lues} tone="green" />
                    <StatCard
                        label="Non lues"
                        value={compteurs.nonLues}
                        tone={compteurs.nonLues > 0 ? "amber" : "neutral"}
                    />
                </div>

                <Panneau
                    surtitre="Vie de la résidence"
                    titre="Fil d’actualité"
                    badge={`${pagination.total} annonce${pagination.total > 1 ? "s" : ""}`}
                >
                    <div className="mb-4 flex flex-col gap-2 sm:flex-row">
                        <div className="w-full sm:max-w-md">
                            <Input
                                value={saisie}
                                onChange={(event) => setSaisie(event.target.value)}
                                placeholder="Rechercher une annonce…"
                                aria-label="Rechercher une annonce"
                                maxLength={100}
                                icon={<Search {...ICON} />}
                                className="h-10"
                            />
                        </div>
                        <Select
                            value={filtres.priorite || TOUS}
                            onValueChange={(valeur) => filtrer({ priorite: valeur })}
                        >
                            <SelectTrigger className="h-10 w-full sm:w-48" aria-label="Filtrer par priorité">
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value={TOUS}>Toutes les priorités</SelectItem>
                                {priorites.map((priorite) => (
                                    <SelectItem key={priorite.cle} value={priorite.cle}>
                                        {priorite.libelle}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                    </div>
                    {annonces.length === 0 ? (
                        <Vide icone={Megaphone}>
                            {filtreActif
                                ? "Aucune annonce ne correspond à vos critères de recherche."
                                : "Aucune annonce ne vous est adressée pour le moment."}
                        </Vide>
                    ) : (
                        <Table containerClassName="rounded-brand border" className="table-fixed">
                            <TableHeader className="max-sm:hidden">
                                <TableRow>
                                    <TableHead>Annonce</TableHead>
                                    <TableHead className="hidden w-28 sm:table-cell">Priorité</TableHead>
                                    <TableHead className="w-28 text-right">Date</TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {annonces.map((annonce) => (
                                    <LigneAnnonce
                                        key={annonce.id}
                                        annonce={annonce}
                                        ouvrir={() => setDetailId(annonce.id)}
                                    />
                                ))}
                            </TableBody>
                        </Table>
                    )}
                    <PaginationSimple {...pagination} />
                </Panneau>
            </div>

            <DetailAnnonce annonce={detail} page={urls.page} fermer={() => setDetailId(null)} />
        </EtudiantLayout>
    );
}

/** Ligne façon boîte mail, entièrement cliquable : titre en gras ; non lue en noir sur fond blanc, lue en gris sur fond gris. */
function LigneAnnonce({ annonce, ouvrir }: { annonce: Annonce; ouvrir: () => void }) {
    const { cle, libelle, ton } = annonce.priorite;

    return (
        <TableRow onClick={ouvrir} className={cn("cursor-pointer", annonce.lue && "bg-surface")}>
            <TableCell className="max-sm:px-3">
                <div className="flex items-center gap-3">
                    <span
                        aria-hidden
                        className={cn("size-2 shrink-0 rounded-full", !annonce.lue && "bg-primary")}
                    />
                    <div className="min-w-0 flex-1 sm:flex sm:items-baseline sm:gap-2">
                        {/* Accès au clavier ; le clic est géré par la ligne. */}
                        <button
                            type="button"
                            className={cn(
                                "block max-w-full cursor-pointer truncate rounded-sm text-left font-semibold focus-visible:ring-2 focus-visible:ring-secondary focus-visible:outline-none sm:max-w-[60%] sm:shrink-0",
                                annonce.lue ? "text-muted" : "text-gray-900",
                            )}
                        >
                            {!annonce.lue && <span className="sr-only">Non lue : </span>}
                            {annonce.titre}
                        </button>
                        {annonce.extrait && (
                            <p className="min-w-0 truncate text-muted">{annonce.extrait}</p>
                        )}
                        {(cle !== "normale" || annonce.modifieeLe) && (
                            <div className="mt-1 flex flex-wrap gap-1.5 sm:hidden">
                                {cle !== "normale" && <Badge variant={ton}>{libelle}</Badge>}
                                {annonce.modifieeLe && <Badge variant="info">Modifiée</Badge>}
                            </div>
                        )}
                    </div>
                    {annonce.modifieeLe && (
                        <Badge
                            variant="info"
                            className="max-sm:hidden"
                            title={`Modifiée le ${annonce.modifieeLe}`}
                        >
                            Modifiée
                        </Badge>
                    )}
                    {annonce.piecesJointes.length > 0 && (
                        <span className="shrink-0 text-muted" title="Pièces jointes">
                            <Paperclip {...ICON} size={16} aria-hidden />
                            <span className="sr-only">Avec pièces jointes</span>
                        </span>
                    )}
                </div>
            </TableCell>
            <TableCell className="hidden w-28 sm:table-cell">
                <Badge variant={ton}>{libelle}</Badge>
            </TableCell>
            <TableCell
                title={annonce.publieeLe ?? undefined}
                className={cn(
                    "w-22 text-right text-xs tabular-nums max-sm:px-3 sm:w-28",
                    annonce.lue ? "text-muted" : "font-medium text-gray-900",
                )}
            >
                {annonce.dateCourte}
            </TableCell>
        </TableRow>
    );
}

function DetailAnnonce({
    annonce,
    page,
    fermer,
}: {
    annonce: Annonce | null;
    page: string;
    fermer: () => void;
}) {
    const partager = async (annonce: Annonce) => {
        const url = new URL(page, window.location.origin);
        url.searchParams.set("annonce", annonce.id);
        try {
            if (navigator.share) {
                await navigator.share({ title: annonce.titre, url: url.toString() });
                return;
            }
            await navigator.clipboard.writeText(url.toString());
            toast.success("Lien de l’annonce copié.");
        } catch (erreur) {
            // Partage annulé par l'utilisateur : rien à signaler.
            if (erreur instanceof DOMException && erreur.name === "AbortError") return;
            toast.error("Impossible de copier le lien de l’annonce.");
        }
    };

    return (
        <Sheet open={annonce !== null} onOpenChange={(ouvert) => !ouvert && fermer()}>
            <SheetContent className="w-full overflow-y-auto sm:max-w-lg">
                {annonce && (
                    <>
                        <SheetHeader>
                            <SheetTitle className="pr-6">{annonce.titre}</SheetTitle>
                            <SheetDescription asChild>
                                <div className="flex flex-wrap gap-2">
                                    <Badge variant={annonce.priorite.ton}>
                                        {annonce.priorite.libelle}
                                    </Badge>
                                    {annonce.modifieeLe && <Badge variant="info">Modifiée</Badge>}
                                </div>
                            </SheetDescription>
                        </SheetHeader>
                        <div className="flex flex-col gap-4 px-4 pb-6">
                            <ul className="flex flex-col gap-1.5 text-xs text-muted">
                                {annonce.publieeLe && (
                                    <li>Publiée le {annonce.publieeLe}</li>
                                )}
                                {annonce.modifieeLe && (
                                    <li className="text-sky-700">Modifiée le {annonce.modifieeLe}</li>
                                )}
                                {annonce.expireLe && (
                                    <li>Valable jusqu’au {annonce.expireLe}</li>
                                )}
                            </ul>
                            <RichTextView
                                html={annonce.contenu}
                                className="rounded-brand bg-surface p-3"
                            />
                            <PiecesJointes pieces={annonce.piecesJointes} />
                            <div className="flex flex-wrap items-center gap-2">
                                <BoutonJaime annonce={annonce} />
                                <Button variant="outline" onClick={() => partager(annonce)}>
                                    <Link2 {...ICON} />
                                    Partager le lien
                                </Button>
                            </div>
                        </div>
                    </>
                )}
            </SheetContent>
        </Sheet>
    );
}

/** « J'aime » de l'étudiant sur une annonce (route etudiants.annonce.jaime) ; le compteur revient du serveur. */
function BoutonJaime({ annonce }: { annonce: Annonce }) {
    const [envoi, setEnvoi] = useState(false);
    const basculer = () =>
        router.post(annonce.urlJaime, {}, {
            preserveScroll: true,
            preserveState: true,
            onStart: () => setEnvoi(true),
            onFinish: () => setEnvoi(false),
        });

    return (
        <Button
            variant="outline"
            onClick={basculer}
            disabled={envoi}
            aria-pressed={annonce.aime}
            title={annonce.aime ? "Retirer mon « J’aime »" : "J’aime"}
            className={cn(annonce.aime ? "text-red-600" : "text-muted")}
        >
            <Heart {...ICON} className={cn(annonce.aime && "fill-current")} />
            J’aime
            {annonce.jaimes > 0 && <span className="tabular-nums">· {annonce.jaimes}</span>}
        </Button>
    );
}
