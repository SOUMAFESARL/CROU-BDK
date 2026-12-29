import {
    Calculator,
    ChevronRight,
    ClipboardCheck,
    Download,
    Eye,
    FileText,
    Paperclip,
    Receipt,
    Signature,
    type LucideIcon,
} from "lucide-react";
import { useEffect, useState, type MouseEvent, type ReactNode } from "react";
import { ICON } from "@/components/layout/app-sidebar";
import { EtudiantLayout } from "@/components/layout/etudiant-layout";
import { LienOuPdf } from "@/components/pdf/lien-pdf";
import { Separator } from '@/components/ui/separator';
import { Badge } from "@/components/ui/badge";
import { StatCard } from "@/components/ui/stat-card";
import { cn } from "@/lib/utils";

type MesDocumentsProps = {
    contrat: { pdfUrl: string; approbationUrl: string } | null;
    etatsDesLieux: {
        id: string;
        type: "entree" | "sortie";
        date: string | null;
        url: string;
    }[];
    recus: {
        id: string;
        restitution: boolean;
        date: string | null;
        numero: string;
        montant: string;
        url: string;
    }[];
    justificatifs: {
        id: string;
        type: string;
        date: string | null;
        statut: string;
        statutLibelle: string;
        url: string;
    }[];
    decomptes: { id: string; date: string | null; url: string }[];
};

const RUBRIQUES = [
    ["contrat", "Contrat"],
    ["etats-des-lieux", "États des lieux"],
    ["recus", "Reçus"],
    ["justificatifs", "Justificatifs"],
    ["decomptes", "Décomptes"],
] as const;

type Ancre = (typeof RUBRIQUES)[number][0];

const estAncre = (valeur: string): valeur is Ancre =>
    RUBRIQUES.some(([ancre]) => ancre === valeur);

/** Défile en douceur jusqu'à la rubrique (sans animation si l'utilisateur a réduit les animations). */
function defilerVers(ancre: Ancre) {
    const reduit = window.matchMedia("(prefers-reduced-motion: reduce)").matches;
    document
        .getElementById(ancre)
        ?.scrollIntoView({ behavior: reduit ? "auto" : "smooth", block: "start" });
}

const STATUT_BADGE: Record<
    string,
    "success" | "warning" | "danger" | "neutral"
> = {
    valide: "success",
    en_verification: "warning",
    rejete: "danger",
};

/** Page « Mes documents » : contrat, états des lieux, reçus, justificatifs et décomptes de l'étudiant connecté. */
export default function MesDocuments({
    contrat,
    etatsDesLieux,
    recus,
    justificatifs,
    decomptes,
}: MesDocumentsProps) {
    const enVerification = justificatifs.filter(
        (item) => item.statut === "en_verification",
    ).length;

    // Rubrique visible (pastille active) et rubrique tout juste atteinte (mise en avant passagère).
    const [active, setActive] = useState<Ancre>(RUBRIQUES[0][0]);
    const [cible, setCible] = useState<Ancre | null>(null);

    // Arrivée sur /etudiant/mes-documents#contrat : la page est rendue après le chargement,
    // le navigateur n'a donc pas pu défiler ; on le fait une fois le rendu terminé.
    useEffect(() => {
        const ancre = decodeURIComponent(window.location.hash.slice(1));
        if (!estAncre(ancre)) return;
        setActive(ancre);
        setCible(ancre);
        const frame = requestAnimationFrame(() => defilerVers(ancre));
        return () => cancelAnimationFrame(frame);
    }, []);

    useEffect(() => {
        if (!cible) return;
        const minuteur = window.setTimeout(() => setCible(null), 1600);
        return () => window.clearTimeout(minuteur);
    }, [cible]);

    // Suit la rubrique lue pendant le défilement.
    useEffect(() => {
        const observateur = new IntersectionObserver(
            (entrees) => {
                const visible = entrees.find((entree) => entree.isIntersecting);
                if (visible && estAncre(visible.target.id)) setActive(visible.target.id);
            },
            { rootMargin: "-30% 0px -65% 0px" },
        );
        RUBRIQUES.forEach(([ancre]) => {
            const section = document.getElementById(ancre);
            if (section) observateur.observe(section);
        });
        return () => observateur.disconnect();
    }, []);

    const allerA = (ancre: Ancre) => (event: MouseEvent<HTMLAnchorElement>) => {
        event.preventDefault();
        // L'URL garde l'ancre (lien partageable) sans nouvelle entrée d'historique.
        window.history.replaceState(window.history.state, "", `#${ancre}`);
        setActive(ancre);
        setCible(ancre);
        defilerVers(ancre);
    };

    return (
        <EtudiantLayout title="Mes documents">
            <div className="entete-page mb-5 flex flex-col gap-5">
                <header>
                    <h1 className="page-title text-xl font-medium text-gray-900">
                        Mes documents
                    </h1>
                </header>
                <Separator />
            </div>

            <div className="mb-5 grid grid-cols-2 gap-3 lg:grid-cols-4">
                <a
                    href="#contrat"
                    onClick={allerA("contrat")}
                    className="rounded-md transition-transform duration-200 hover:-translate-y-0.5 focus-visible:ring-2 focus-visible:ring-secondary focus-visible:outline-none"
                >
                    <StatCard
                        label="Contrat"
                        value={contrat ? "Disponible" : "Aucun"}
                        tone="green"
                    />
                </a>
                <a
                    href="#etats-des-lieux"
                    onClick={allerA("etats-des-lieux")}
                    className="rounded-md transition-transform duration-200 hover:-translate-y-0.5 focus-visible:ring-2 focus-visible:ring-secondary focus-visible:outline-none"
                >
                    <StatCard
                        label="États des lieux"
                        value={etatsDesLieux.length}
                        tone="blue"
                    />
                </a>
                <a
                    href="#recus"
                    onClick={allerA("recus")}
                    className="rounded-md transition-transform duration-200 hover:-translate-y-0.5 focus-visible:ring-2 focus-visible:ring-secondary focus-visible:outline-none"
                >
                    <StatCard label="Reçus" value={recus.length} tone="amber" />
                </a>
                <a
                    href="#justificatifs"
                    onClick={allerA("justificatifs")}
                    className="rounded-md transition-transform duration-200 hover:-translate-y-0.5 focus-visible:ring-2 focus-visible:ring-secondary focus-visible:outline-none"
                >
                    <StatCard
                        label="Justificatifs"
                        value={justificatifs.length}
                        tone="plum"
                        extra={
                            enVerification
                                ? `${enVerification} en vérification`
                                : undefined
                        }
                        highlight={enVerification > 0}
                    />
                </a>
            </div>

            <div className="flex w-full flex-col gap-5">
                {/* Accès rapide aux rubriques : barre défilante, collée sous le titre de la page (lui-même collé sous la barre du haut). */}
                <nav
                    aria-label="Rubriques"
                    className="sticky top-[8.75rem] z-[5] -mx-4 overflow-x-auto bg-surface px-4 py-2 [scrollbar-width:none]! [&::-webkit-scrollbar]:hidden! md:-mx-6 md:px-6"
                >
                    <ul className="flex gap-2">
                        {RUBRIQUES.map(([ancre, libelle]) => (
                            <li key={ancre}>
                                <a
                                    href={`#${ancre}`}
                                    onClick={allerA(ancre)}
                                    aria-current={active === ancre ? "location" : undefined}
                                    className={cn(
                                        "inline-flex h-9 items-center rounded-full border px-3.5 text-sm whitespace-nowrap transition-colors duration-200 hover:border-secondary hover:text-primary focus-visible:ring-2 focus-visible:ring-secondary focus-visible:outline-none",
                                        active === ancre
                                            ? "border-secondary bg-soft text-primary"
                                            : "bg-white text-muted",
                                    )}
                                >
                                    {libelle}
                                </a>
                            </li>
                        ))}
                    </ul>
                </nav>

                <Section
                    id="contrat"
                    enAvant={cible === "contrat"}
                    surtitre="Logement"
                    titre="Contrat de logement"
                >
                    {contrat ? (
                        <Liste>
                            <Ligne
                                href={contrat.pdfUrl}
                                apercuPdf="Mon contrat de logement"
                                icone={FileText}
                                ton="vert"
                                titre="Consulter mon contrat"
                                detail="PDF · à consulter, enregistrer ou imprimer"
                                fin={Eye}
                            />
                            <Ligne
                                href={contrat.approbationUrl}
                                icone={Signature}
                                titre="Approbation de mon contrat"
                                detail="Lire et approuver les conditions"
                                fin={ChevronRight}
                            />
                        </Liste>
                    ) : (
                        <Vide icone={FileText}>Aucun contrat disponible.</Vide>
                    )}
                </Section>

                <Section
                    id="etats-des-lieux"
                    enAvant={cible === "etats-des-lieux"}
                    surtitre="Entrée et sortie"
                    titre="États des lieux"
                    total={etatsDesLieux.length}
                >
                    {etatsDesLieux.length ? (
                        <Liste>
                            {etatsDesLieux.map((item) => (
                                <Ligne
                                    key={item.id}
                                    href={item.url}
                                    apercuPdf={`État des lieux ${item.type === "entree" ? "d’entrée" : "de sortie"}`}
                                    icone={ClipboardCheck}
                                    titre={`État des lieux ${item.type === "entree" ? "d’entrée" : "de sortie"}`}
                                    detail={`${item.date ?? "Date non renseignée"} · PDF`}
                                    fin={Eye}
                                />
                            ))}
                        </Liste>
                    ) : (
                        <Vide icone={ClipboardCheck}>
                            Aucun état des lieux enregistré.
                        </Vide>
                    )}
                </Section>

                <Section
                    id="recus"
                    enAvant={cible === "recus"}
                    surtitre="Paiements"
                    titre="Reçus de paiement et de restitution"
                    total={recus.length}
                >
                    {recus.length ? (
                        <Liste>
                            {recus.map((item) => (
                                <Ligne
                                    key={item.id}
                                    href={item.url}
                                    icone={Receipt}
                                    ton={item.restitution ? undefined : "vert"}
                                    titre={`${item.restitution ? "Restitution" : "Paiement"} · ${item.date ?? "date non renseignée"}`}
                                    detail={`N° ${item.numero}`}
                                    complement={
                                        <span className="text-sm font-medium whitespace-nowrap text-gray-900 tabular-nums">
                                            {item.montant}
                                        </span>
                                    }
                                    fin={Download}
                                />
                            ))}
                        </Liste>
                    ) : (
                        <Vide icone={Receipt}>
                            Aucun paiement validé ni restitution enregistré.
                        </Vide>
                    )}
                </Section>

                <Section
                    id="justificatifs"
                    enAvant={cible === "justificatifs"}
                    surtitre="Dossier"
                    titre="Pièces justificatives et documents déposés"
                    total={justificatifs.length}
                >
                    {justificatifs.length ? (
                        <Liste>
                            {justificatifs.map((item) => (
                                <Ligne
                                    key={item.id}
                                    href={item.url}
                                    apercuPdf={item.type}
                                    icone={Paperclip}
                                    titre={item.type}
                                    detail={`Déposé le ${item.date ?? "—"}`}
                                    complement={
                                        <Badge
                                            variant={
                                                STATUT_BADGE[item.statut] ??
                                                "neutral"
                                            }
                                        >
                                            {item.statutLibelle}
                                        </Badge>
                                    }
                                />
                            ))}
                        </Liste>
                    ) : (
                        <Vide icone={Paperclip}>Aucun document déposé.</Vide>
                    )}
                </Section>

                <Section
                    id="decomptes"
                    enAvant={cible === "decomptes"}
                    surtitre="Départ"
                    titre="Décomptes de sortie"
                    total={decomptes.length}
                >
                    {decomptes.length ? (
                        <Liste>
                            {decomptes.map((item) => (
                                <Ligne
                                    key={item.id}
                                    href={item.url}
                                    icone={Calculator}
                                    titre={`Décompte du ${item.date ?? "—"}`}
                                    detail="Retenues et restitution de caution · PDF"
                                    fin={Download}
                                />
                            ))}
                        </Liste>
                    ) : (
                        <Vide icone={Calculator}>Aucun décompte établi.</Vide>
                    )}
                </Section>
            </div>
        </EtudiantLayout>
    );
}

function Section({
    id,
    surtitre,
    titre,
    total,
    enAvant,
    children,
}: {
    id: string;
    enAvant?: boolean;
    surtitre: string;
    titre: string;
    total?: number;
    children: ReactNode;
}) {
    return (
        // scroll-mt : la rubrique ne passe ni sous la barre du haut, ni sous le titre, ni sous la barre des rubriques (collés).
        <section
            id={id}
            aria-labelledby={`${id}-titre`}
            className={cn(
                "scroll-mt-52 rounded-brand border bg-white p-4 transition-[border-color,box-shadow] duration-500 md:p-5",
                enAvant && "border-secondary shadow-[0_0_0_3px_#EBF8DE]",
            )}
        >
            <div className="mb-3 flex items-start justify-between gap-3">
                <div className="min-w-0">
                    <p className="text-xs text-muted">{surtitre}</p>
                    <h2
                        id={`${id}-titre`}
                        className="text-base font-medium text-gray-900"
                    >
                        {titre}
                    </h2>
                </div>
                {total !== undefined && (
                    <span className="rounded-full bg-surface px-2.5 py-0.5 text-xs font-medium text-muted tabular-nums">
                        {total}
                    </span>
                )}
            </div>
            {children}
        </section>
    );
}

function Liste({ children }: { children: ReactNode }) {
    return <ul className="-mx-2 divide-y">{children}</ul>;
}

type LigneProps = {
    href: string;
    icone: LucideIcon;
    titre: string;
    detail: string;
    ton?: "vert";
    /** Le lien est un PDF : ouvert dans le volet d'aperçu, sous ce titre. */
    apercuPdf?: string;
    complement?: ReactNode;
    fin?: LucideIcon;
};

function Ligne({
    href,
    icone: Icone,
    titre,
    detail,
    ton,
    apercuPdf,
    complement,
    fin: Fin,
}: LigneProps) {
    return (
        <li>
            <LienOuPdf
                href={href}
                apercuPdf={apercuPdf}
                className="group flex min-h-14 items-center gap-3 rounded-brand px-2 py-2.5 transition-colors duration-200 hover:bg-surface focus-visible:ring-2 focus-visible:ring-secondary focus-visible:outline-none"
            >
                <span
                    className={cn(
                        "grid size-10 shrink-0 place-items-center rounded-brand",
                        ton === "vert"
                            ? "bg-soft text-primary"
                            : "bg-surface text-muted",
                    )}
                >
                    <Icone {...ICON} />
                </span>
                <span className="min-w-0 flex-1">
                    <strong className="block truncate text-sm font-medium text-gray-900 transition-colors duration-200 group-hover:text-primary">
                        {titre}
                    </strong>
                    <small className="block truncate text-xs text-muted">
                        {detail}
                    </small>
                </span>
                {complement}
                {Fin && (
                    <Fin
                        {...ICON}
                        className="shrink-0 text-muted transition-colors duration-200 group-hover:text-primary"
                    />
                )}
            </LienOuPdf>
        </li>
    );
}

function Vide({
    icone: Icone,
    children,
}: {
    icone: LucideIcon;
    children: ReactNode;
}) {
    return (
        <p className="flex items-center gap-2.5 rounded-brand bg-surface p-3 text-sm text-muted">
            <Icone {...ICON} className="shrink-0" />
            <span>{children}</span>
        </p>
    );
}
