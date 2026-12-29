import { zodResolver } from "@hookform/resolvers/zod";
import { router } from "@inertiajs/react";
import {
    ArrowRight,
    BadgeCheck,
    Ban,
    Banknote,
    ChevronDown,
    CircleCheck,
    Download,
    Eye,
    FileSpreadsheet,
    FileText,
    Inbox,
    Loader2,
    Pencil,
    Printer,
    Search,
    Undo2,
    Wallet,
    X,
} from "lucide-react";
import { useEffect, useState, type FormEvent } from "react";
import { Controller, useForm } from "react-hook-form";
import {
    DataTable,
    type DataTableColumn,
} from "@/components/data-table/data-table";
import { RowAction, RowActions } from "@/components/data-table/row-action";
import {
    colonnesNomPrenoms,
    nomComplet,
} from "@/components/etudiant/colonnes-nom";
import { ConfirmDialog } from "@/components/feedback/confirm-dialog";
import { ApercuPdfDialog } from "@/components/pdf/apercu-pdf-dialog";
import { LienPdf } from "@/components/pdf/lien-pdf";
import { AdminLayout } from "@/components/layout/admin-layout";
import { ICON } from "@/components/layout/app-sidebar";
import { fcfa } from "@/components/paiements/shared";
import { Badge } from "@/components/ui/badge";
import { Button, buttonVariants } from "@/components/ui/button";
import { DatePicker } from "@/components/ui/date-picker";
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from "@/components/ui/dropdown-menu";
import { Field } from "@/components/ui/field";
import { Input } from "@/components/ui/input";
import { PageHeader } from "@/components/ui/page-header";
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from "@/components/ui/select";
import {
    Sheet,
    SheetClose,
    SheetContent,
    SheetDescription,
    SheetTitle,
} from "@/components/ui/sheet";
import { StatCard } from "@/components/ui/stat-card";
import { Tabs, TabsContent, TabsList, TabsTrigger } from "@/components/ui/tabs";
import { Textarea } from "@/components/ui/textarea";
import {
    aujourdhui,
    Encadre,
    Lignes,
} from "@/components/vie-residentielle/shared";
import { envoyer } from "@/lib/inertia-form";
import { formatTelephone } from "@/lib/telephone";
import { dateFr, nombre } from "@/lib/text";
import { cn } from "@/lib/utils";
import {
    rejetSchema,
    correctionSchema,
    validationSchema,
    type CorrectionRetenues,
    versementSchema,
    type RejetRemboursement,
    type ValidationRemboursement,
    type VersementRemboursement,
} from "@/schemas/remboursement-caution";
import type { Paginated } from "@/types/global";

type Variante = "success" | "warning" | "danger" | "neutral" | "info";
type Option = { value: string; label: string };

type Calcul = {
    caution: number;
    /** Avant l'état des lieux de sortie : seule la caution versée est connue. */
    estimation: boolean;
    degradations: { libelle: string; montant: number }[];
    /** Loyers impayés à la sortie (vide avant le décompte). */
    loyers: { libelle: string; montant: number }[];
    total_retenues: number;
    a_rembourser: number | null;
    solde_debiteur: number;
};

type Remboursement = {
    id: string;
    reference: string;
    etudiant: string | null;
    nom: string | null;
    prenoms: string | null;
    matricule: string | null;
    telephone: string | null;
    residence: string | null;
    batiment: string | null;
    chambre: string | null;
    origine: "etudiant" | "administration";
    statut: string;
    /** Statut affiché (étapes du circuit regroupées) et étape exacte quand le groupe en réunit plusieurs. */
    groupe: { code: string; label: string; precision: string | null };
    date_sortie: string | null;
    date_demande: string | null;
    montant: number | null;
    montant_verse: number | null;
    calcul: Calcul;
    /** Lignes de retenue modifiables (vide si le montant n'est plus corrigeable). */
    retenues: {
        type: "degradations" | "loyers";
        rang: number;
        libelle: string;
        montant: number;
        initial: number;
    }[];
    /** Remarques de l'étudiant (versement en espèces : aucune coordonnée demandée). */
    observations: string | null;
    versement: {
        mode: string;
        reference: string | null;
        date: string | null;
    } | null;
    motif_rejet: string | null;
    /** Montant refusé par l'étudiant, et réponse du service après une nouvelle validation. */
    refus: { date: string | null; motif: string | null; reponse: string | null } | null;
    etapes: {
        cle: string;
        titre: string;
        date: string | null;
        etat: "fait" | "en_cours" | "a_venir" | "rejete";
    }[];
    historique: {
        id: string;
        etape: string;
        date: string | null;
        auteur: string | null;
        commentaire: string | null;
        /** Étape « correction » : retenues modifiées et justification (null : seul le commentaire est lisible). */
        correction: {
            lignes: { libelle: string; avant: string; apres: string }[];
            justification: string;
        } | null;
    }[];
    urls: {
        valider: string | null;
        corriger: string | null;
        rejeter: string | null;
        verser: string | null;
        recu: string | null;
        decompte: string | null;
    };
};

type Onglet = "cautions" | "rembourses" | "demandes";
type Filtres = {
    onglet: Onglet;
    statut: string;
    cite: string;
    recherche: string;
};

/** Onglet « Cautions encaissées » : un étudiant par ligne, avec la situation de son dernier dossier de remboursement. */
type EtudiantCaution = {
    id: string;
    etudiant: string | null;
    nom: string | null;
    prenoms: string | null;
    matricule: string | null;
    telephone: string | null;
    residence: string | null;
    batiment: string | null;
    chambre: string | null;
    caution: number;
    nombre_paiements: number;
    date_paiement: string | null;
    situation: { code: "rembourse" | "non_rembourse"; label: string };
    dossier: Remboursement | null;
};

/** KPI de l'onglet « Cautions encaissées » (en nombre d'étudiants, comme la liste). */
type KpisCautions = {
    encaisse: number;
    etudiants: number;
    sans_dossier: number;
    en_cours: number;
    montant_du: number;
    rembourses: number;
    verse: number;
};

/** KPI de l'onglet « Cautions remboursées ». */
type KpisRembourses = {
    verse: number;
    nombre: number;
    verse_mois: number;
    nombre_mois: number;
    retenues: number;
    cautions: number;
    delai_moyen: number | null;
};

/** KPI de l'onglet « Demandes des étudiants ». */
type KpisDemandes = {
    en_attente_edl: number;
    a_traiter: number;
    /** Validées par le service, en attente de la validation de l'étudiant. */
    a_confirmer: number;
    a_verser: number;
    montant_du: number;
};

type Props = {
    /** Liste de l'onglet « Cautions encaissées » (null dans les autres onglets). */
    etudiants: Paginated<EtudiantCaution> | null;
    /** Liste des onglets « Cautions remboursées » et « Demandes des étudiants » (null dans l'onglet « Cautions encaissées »). */
    remboursements: Paginated<Remboursement> | null;
    compteurs: Record<Onglet, number>;
    /** Indicateurs de l'onglet ouvert (forme selon `filters.onglet`). */
    kpis: KpisCautions | KpisRembourses | KpisDemandes;
    filters: Filtres;
    /** Statuts filtrables de l'onglet ouvert. */
    statuts: Option[];
    cites: { id: string; name: string }[];
    urls: { index: string };
    /** Export de la liste des cautions encaissées, filtres en cours appliqués (null : rien à exporter). */
    exports: { excel: string; pdf: string } | null;
};

const TOUS = "tous";

/** Orange : une action du service est attendue. */
const VARIANTES_GROUPE: Record<string, Variante> = {
    en_attente: "info",
    a_valider: "warning",
    a_verser: "warning",
    rembourse: "success",
    clos: "neutral",
};

const ONGLETS: {
    value: Onglet;
    label: string;
    icon: typeof Wallet;
    titre: string;
    unite: string;
    vide: string;
}[] = [
    {
        value: "cautions",
        label: "Cautions encaissées",
        icon: Wallet,
        titre: "Étudiants ayant versé une caution",
        unite: "étudiant(s)",
        vide: "Aucun paiement de caution enregistré.",
    },
    {
        value: "rembourses",
        label: "Cautions remboursées",
        icon: CircleCheck,
        titre: "Cautions remboursées",
        unite: "remboursement(s)",
        vide: "Aucune caution remboursée pour le moment.",
    },
    {
        value: "demandes",
        label: "Demandes des étudiants",
        icon: Inbox,
        titre: "Demandes de remboursement des étudiants",
        unite: "demande(s)",
        vide: "Aucune demande de remboursement déposée par les étudiants.",
    },
];

type KpiFiltreProps<K> = {
    kpis: K;
    /** Statut filtré dans l'onglet (carte sélectionnée). */
    statut: string;
    /** Filtre la liste de l'onglet sur ce statut (ou retire le filtre s'il est déjà actif). */
    basculer: (statut: string) => void;
};

/** Onglet « Cautions encaissées » : encaissé, non remboursées, remboursées et en cours (en étudiants). */
function KpiCautions({ kpis, statut, basculer }: KpiFiltreProps<KpisCautions>) {
    return (
        <>
            <StatCard
                tone="neutral"
                label="Cautions encaissées"
                value={fcfa(kpis.encaisse)}
                extra={`${nombre(kpis.etudiants)} étudiant(s)`}
            />
            <StatCard
                tone="amber"
                label="Cautions non remboursées"
                value={nombre(kpis.etudiants - kpis.rembourses)}
                extra={`dont ${nombre(kpis.sans_dossier)} sans dossier`}
                onClick={() => basculer("non_rembourse")}
                selected={statut === "non_rembourse"}
            />
            <StatCard
                tone="green"
                label="Cautions remboursées"
                value={nombre(kpis.rembourses)}
                extra={`${fcfa(kpis.verse)} versés`}
                onClick={() => basculer("rembourse")}
                selected={statut === "rembourse"}
            />
            <StatCard
                tone="blue"
                label="Remboursements en cours"
                value={nombre(kpis.en_cours)}
                extra={`${fcfa(kpis.montant_du)} à rembourser`}
            />
        </>
    );
}

/** Onglet « Cautions remboursées » : montants versés, retenues et délai moyen constaté. */
function KpiRembourses({ kpis }: { kpis: KpisRembourses }) {
    return (
        <>
            <StatCard
                tone="green"
                label="Montant remboursé"
                value={fcfa(kpis.verse)}
                extra={`${nombre(kpis.nombre)} versement(s)`}
            />
            <StatCard
                tone="blue"
                label="Remboursé ce mois-ci"
                value={fcfa(kpis.verse_mois)}
                extra={`${nombre(kpis.nombre_mois)} versement(s)`}
            />
            <StatCard
                tone="plum"
                label="Retenues déduites"
                value={fcfa(kpis.retenues)}
                extra={`sur ${fcfa(kpis.cautions)} de cautions`}
            />
            <StatCard
                tone="amber"
                label="Délai moyen de versement"
                value={
                    kpis.delai_moyen === null
                        ? "—"
                        : `${nombre(kpis.delai_moyen, 1)} j`
                }
                extra="Entre le décompte et le versement"
            />
        </>
    );
}

/** Onglet « Demandes des étudiants » : dossiers à chaque étape du circuit et montant restant dû. */
function KpiDemandes({ kpis, statut, basculer }: KpiFiltreProps<KpisDemandes>) {
    return (
        <>
            <StatCard
                tone="neutral"
                label="En attente"
                value={nombre(kpis.en_attente_edl + kpis.a_confirmer)}
                extra={`dont ${nombre(kpis.en_attente_edl)} état(s) des lieux à faire`}
                onClick={() => basculer("en_attente")}
                selected={statut === "en_attente"}
            />
            <StatCard
                tone="amber"
                label="À valider"
                value={nombre(kpis.a_traiter)}
                extra="Montant calculé"
                highlight={kpis.a_traiter > 0}
                onClick={() => basculer("a_valider")}
                selected={statut === "a_valider"}
            />
            <StatCard
                tone="blue"
                label="À verser"
                value={nombre(kpis.a_verser)}
                extra="Validées par l’étudiant"
                onClick={() => basculer("a_verser")}
                selected={statut === "a_verser"}
            />
            <StatCard
                tone="plum"
                label="Montant restant dû"
                value={fcfa(kpis.montant_du)}
            />
        </>
    );
}

type Action = {
    type: "valider" | "corriger" | "rejeter" | "verser";
    dossier: Remboursement;
} | null;

/** Paiements › Remboursement de caution : cautions versées, cautions remboursées et demandes des étudiants. */
export default function RemboursementsCaution({
    etudiants,
    remboursements,
    compteurs,
    kpis,
    filters,
    statuts,
    cites,
    urls,
    exports,
}: Props) {
    const [detail, setDetail] = useState<Remboursement | null>(null);
    const [action, setAction] = useState<Action>(null);
    const [recherche, setRecherche] = useState(filters.recherche);
    const onglet =
        ONGLETS.find((o) => o.value === filters.onglet) ?? ONGLETS[0];

    // Après une action, le détail ouvert reflète l'état renvoyé par le serveur.
    useEffect(() => {
        const dossiers = [
            ...(remboursements?.data ?? []),
            ...(etudiants?.data ?? []).flatMap((e) =>
                e.dossier ? [e.dossier] : [],
            ),
        ];
        setDetail((courant) =>
            courant
                ? (dossiers.find((r) => r.id === courant.id) ?? null)
                : null,
        );
    }, [remboursements, etudiants]);

    const filtrer = (suivants: Partial<Filtres>) => {
        const valeurs = { ...filters, ...suivants };
        router.get(
            urls.index,
            Object.fromEntries(
                Object.entries(valeurs).filter(([, v]) => v && v !== TOUS),
            ),
            { preserveState: true, preserveScroll: true, replace: true },
        );
    };
    // Changer d'onglet garde la recherche et la cité ; le statut, propre à chaque onglet, est retiré.
    const changerOnglet = (valeur: string) =>
        filtrer({ onglet: valeur as Onglet, statut: "" });
    const chercher = (event: FormEvent) => {
        event.preventDefault();
        filtrer({ recherche: recherche.trim() });
    };
    const filtreActif = Boolean(
        filters.statut || filters.cite || filters.recherche,
    );
    const basculer = (cible: Onglet, statut: string) =>
        filtrer({
            onglet: cible,
            statut:
                filters.onglet === cible && filters.statut === statut
                    ? ""
                    : statut,
        });

    const actionsDossier = (r: Remboursement) => (
        <RowActions nom={`le dossier ${r.reference}`}>
            <RowAction
                label="Voir le dossier"
                icon={Eye}
                tone="view"
                onClick={() => setDetail(r)}
            />
            {r.urls.valider && (
                <RowAction
                    label="Valider le montant"
                    icon={BadgeCheck}
                    tone="success"
                    onClick={() => setAction({ type: "valider", dossier: r })}
                />
            )}
            {r.urls.verser && (
                <RowAction
                    label="Effectuer le remboursement"
                    icon={Banknote}
                    tone="edit"
                    onClick={() => setAction({ type: "verser", dossier: r })}
                />
            )}
            {r.urls.corriger && (
                <RowAction
                    label="Corriger les retenues"
                    icon={Pencil}
                    tone="edit"
                    onClick={() => setAction({ type: "corriger", dossier: r })}
                />
            )}
            {r.urls.recu && (
                <RowAction
                    label="Reçu de remboursement"
                    icon={Printer}
                    href={r.urls.recu}
                    apercuPdf="Reçu de remboursement"
                />
            )}
            {r.urls.rejeter && (
                <RowAction
                    label="Rejeter la demande"
                    icon={Ban}
                    tone="danger"
                    onClick={() => setAction({ type: "rejeter", dossier: r })}
                />
            )}
        </RowActions>
    );

    const colonneDossier: DataTableColumn<Remboursement> = {
        key: "dossier",
        header: "Dossier",
        cell: (r) => (
            <div className="whitespace-nowrap">
                <p className="font-medium text-gray-900">{r.reference}</p>
                <p className="text-xs text-muted">
                    {r.origine === "etudiant"
                        ? "Demande de l’étudiant"
                        : "Ouvert par le service"}
                </p>
            </div>
        ),
    };
    const colonneLogement: DataTableColumn<Remboursement> = {
        key: "logement",
        header: "Logement quitté",
        cell: (r) => (
            <div className="min-w-28">
                <p>{r.residence ?? "—"}</p>
                <p className="text-xs text-muted">
                    {[
                        r.chambre && `Chambre ${r.chambre}`,
                        r.date_sortie && `sortie le ${dateFr(r.date_sortie)}`,
                    ]
                        .filter(Boolean)
                        .join(" · ") || "—"}
                </p>
            </div>
        ),
    };
    const colonneActions: DataTableColumn<Remboursement> = {
        key: "actions",
        header: <span className="sr-only">Actions</span>,
        className: "text-right",
        cell: (r) => actionsDossier(r),
    };

    const colonnesDemandes: DataTableColumn<Remboursement>[] = [
        colonneDossier,
        ...colonnesNomPrenoms<Remboursement>((r) => (r.etudiant ? r : null), {
            sous: (r) => r.matricule ?? "—",
        }),
        {
            key: "date_demande",
            header: "Demande du",
            className: "whitespace-nowrap",
            cell: (r) => (r.date_demande ? dateFr(r.date_demande) : "—"),
        },
        {
            key: "montant",
            header: "Montant",
            className: "whitespace-nowrap tabular-nums",
            cell: (r) =>
                r.montant_verse !== null ? (
                    <span className="font-medium text-primary">
                        {fcfa(r.montant_verse)}
                    </span>
                ) : r.montant !== null ? (
                    <span className="font-medium">{fcfa(r.montant)}</span>
                ) : (
                    <span className="text-xs text-muted">
                        Après l’état des lieux
                    </span>
                ),
        },
        {
            key: "versement",
            header: "Versement",
            className: "whitespace-nowrap",
            cell: (r) =>
                r.versement ? (
                    <span className="text-xs text-muted">
                        Versé le {dateFr(r.versement.date)}
                    </span>
                ) : (
                    <span className="text-muted">—</span>
                ),
        },
        {
            key: "statut",
            header: "Statut",
            cell: (r) => (
                <div className="whitespace-nowrap">
                    <Badge variant={VARIANTES_GROUPE[r.groupe.code] ?? "neutral"}>
                        {r.groupe.label}
                    </Badge>
                    {r.groupe.precision && (
                        <p className="mt-1 text-xs text-muted">
                            {r.groupe.precision}
                        </p>
                    )}
                </div>
            ),
        },
        colonneActions,
    ];

    const colonnesRembourses: DataTableColumn<Remboursement>[] = [
        colonneDossier,
        ...colonnesNomPrenoms<Remboursement>((r) => (r.etudiant ? r : null), {
            sous: (r) => r.matricule ?? "—",
        }),
        colonneLogement,
        {
            key: "montant",
            header: "Montant remboursé",
            className: "whitespace-nowrap tabular-nums",
            cell: (r) => (
                <span className="font-medium text-primary">
                    {fcfa(r.montant_verse)}
                </span>
            ),
        },
        {
            key: "versement",
            header: "Versement",
            cell: (r) => (
                <div className="min-w-28">
                    <p>{r.versement?.mode ?? "—"}</p>
                    <p className="text-xs text-muted">
                        {r.versement?.reference ?? "Sans référence"}
                    </p>
                </div>
            ),
        },
        {
            key: "date_versement",
            header: "Versé le",
            className: "whitespace-nowrap",
            cell: (r) => (r.versement?.date ? dateFr(r.versement.date) : "—"),
        },
        colonneActions,
    ];

    const colonnesCautions: DataTableColumn<EtudiantCaution>[] = [
        ...colonnesNomPrenoms<EtudiantCaution>((e) => (e.etudiant ? e : null), {
            sous: (e) => e.matricule ?? "—",
        }),
        {
            key: "logement",
            header: "Logement",
            cell: (e) => (
                <div className="min-w-28">
                    <p>{e.residence ?? "—"}</p>
                    <p className="text-xs text-muted">
                        {[e.batiment, e.chambre && `Chambre ${e.chambre}`]
                            .filter(Boolean)
                            .join(" · ") || "—"}
                    </p>
                </div>
            ),
        },
        {
            key: "caution",
            header: "Caution encaissée",
            className: "whitespace-nowrap tabular-nums",
            cell: (e) => (
                <div>
                    <p className="font-medium">{fcfa(e.caution)}</p>
                    {e.nombre_paiements > 1 && (
                        <p className="text-xs text-muted">
                            {nombre(e.nombre_paiements)} paiements
                        </p>
                    )}
                </div>
            ),
        },
        {
            key: "date_paiement",
            header: "Payée le",
            className: "whitespace-nowrap",
            cell: (e) => (e.date_paiement ? dateFr(e.date_paiement) : "—"),
        },
        {
            key: "remboursement",
            header: "Statut du remboursement",
            cell: (e) => (
                <div className="whitespace-nowrap">
                    <Badge
                        variant={
                            e.situation.code === "rembourse"
                                ? "success"
                                : "neutral"
                        }
                    >
                        {e.situation.label}
                    </Badge>
                    {e.dossier && (
                        <p className="mt-1 text-xs text-muted">
                            {e.dossier.reference}
                        </p>
                    )}
                </div>
            ),
        },
        {
            key: "actions",
            header: <span className="sr-only">Actions</span>,
            className: "text-right",
            cell: (e) => (e.dossier ? actionsDossier(e.dossier) : null),
        },
    ];

    const total =
        filters.onglet === "cautions"
            ? (etudiants?.total ?? 0)
            : (remboursements?.total ?? 0);

    const toolbar = (
        <>
            <div className="flex flex-1 flex-col gap-3 sm:flex-row sm:flex-wrap sm:items-center">
                <form
                    onSubmit={chercher}
                    role="search"
                    className="w-full sm:w-64"
                >
                    <Input
                        value={recherche}
                        onChange={(e) => setRecherche(e.target.value)}
                        onBlur={() =>
                            recherche.trim() !== filters.recherche &&
                            filtrer({ recherche: recherche.trim() })
                        }
                        placeholder="Nom, matricule ou référence"
                        aria-label="Rechercher"
                        icon={<Search className="size-4" />}
                        className="h-10"
                    />
                </form>
                {statuts.length > 0 && (
                    <Select
                        value={filters.statut || TOUS}
                        onValueChange={(valeur) => filtrer({ statut: valeur })}
                    >
                        <SelectTrigger
                            className="h-10 w-full sm:w-72"
                            aria-label={
                                filters.onglet === "cautions"
                                    ? "Filtrer par statut du remboursement"
                                    : "Filtrer par statut"
                            }
                        >
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem value={TOUS}>
                                {filters.onglet === "cautions"
                                    ? "Tous les statuts de remboursement"
                                    : "Tous les statuts"}
                            </SelectItem>
                            {statuts.map((s) => (
                                <SelectItem key={s.value} value={s.value}>
                                    {s.label}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>
                )}
                <Select
                    value={filters.cite || TOUS}
                    onValueChange={(valeur) => filtrer({ cite: valeur })}
                >
                    <SelectTrigger
                        className="h-10 w-full sm:w-52"
                        aria-label="Filtrer par cité"
                    >
                        <SelectValue />
                    </SelectTrigger>
                    <SelectContent>
                        <SelectItem value={TOUS}>Toutes les cités</SelectItem>
                        {cites.map((c) => (
                            <SelectItem key={c.id} value={c.id}>
                                {c.name}
                            </SelectItem>
                        ))}
                    </SelectContent>
                </Select>
                {filtreActif && (
                    <Button
                        variant="ghost"
                        size="sm"
                        className="h-10"
                        onClick={() => {
                            setRecherche("");
                            router.get(
                                urls.index,
                                { onglet: filters.onglet },
                                { preserveScroll: true },
                            );
                        }}
                    >
                        <X className="size-4" aria-hidden /> Réinitialiser
                    </Button>
                )}
            </div>
            {exports && (
                <DropdownMenu modal={false}>
                    <DropdownMenuTrigger asChild>
                        <Button
                            variant="secondary"
                            size="sm"
                            className="h-10 shrink-0 px-4"
                        >
                            <Download {...ICON} aria-hidden /> Exporter{" "}
                            <ChevronDown {...ICON} aria-hidden />
                        </Button>
                    </DropdownMenuTrigger>
                    <DropdownMenuContent align="end" className="w-48">
                        <DropdownMenuItem asChild className="cursor-pointer">
                            <a href={exports.excel}>
                                <FileSpreadsheet {...ICON} aria-hidden /> Excel
                                (.xlsx)
                            </a>
                        </DropdownMenuItem>
                        <DropdownMenuItem asChild className="cursor-pointer">
                            <LienPdf
                                href={exports.pdf}
                                titre="Remboursements de caution"
                            >
                                <Printer {...ICON} aria-hidden /> Imprimer (PDF)
                            </LienPdf>
                        </DropdownMenuItem>
                    </DropdownMenuContent>
                </DropdownMenu>
            )}
        </>
    );

    const vide = (
        <span className="flex flex-col items-center gap-2">
            <Undo2 {...ICON} aria-hidden />
            {filtreActif
                ? "Aucun résultat ne correspond à ces filtres."
                : onglet.vide}
        </span>
    );

    return (
        <AdminLayout title="Remboursement de caution">
            <PageHeader title="Remboursement de caution" />

            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-4">
                {filters.onglet === "cautions" && (
                    <KpiCautions
                        kpis={kpis as KpisCautions}
                        statut={filters.statut}
                        basculer={(statut) => basculer("cautions", statut)}
                    />
                )}
                {filters.onglet === "rembourses" && (
                    <KpiRembourses kpis={kpis as KpisRembourses} />
                )}
                {filters.onglet === "demandes" && (
                    <KpiDemandes
                        kpis={kpis as KpisDemandes}
                        statut={filters.statut}
                        basculer={(statut) => basculer("demandes", statut)}
                    />
                )}
            </div>

            <Tabs
                value={filters.onglet}
                onValueChange={changerOnglet}
                className="mt-6"
            >
                <TabsList aria-label="Listes des cautions">
                    {ONGLETS.map((o) => (
                        <TabsTrigger key={o.value} value={o.value}>
                            <o.icon {...ICON} aria-hidden /> {o.label}{" "}
                            <Badge variant="neutral">
                                {nombre(compteurs[o.value])}
                            </Badge>
                        </TabsTrigger>
                    ))}
                </TabsList>

                {ONGLETS.map((o) => (
                    <TabsContent key={o.value} value={o.value}>
                        <section>
                            <div className="mb-3 flex items-baseline justify-between gap-3">
                                <h2 className="text-base font-medium text-gray-900">
                                    {o.titre}
                                </h2>
                                <span className="text-sm text-muted">
                                    {nombre(total)} {o.unite}
                                </span>
                            </div>
                            {o.value === "cautions" && etudiants && (
                                <DataTable
                                    columns={colonnesCautions}
                                    data={etudiants}
                                    rowKey={(e) => e.id}
                                    toolbar={toolbar}
                                    emptyMessage={vide}
                                />
                            )}
                            {o.value === "rembourses" && remboursements && (
                                <DataTable
                                    columns={colonnesRembourses}
                                    data={remboursements}
                                    rowKey={(r) => r.id}
                                    toolbar={toolbar}
                                    emptyMessage={vide}
                                />
                            )}
                            {o.value === "demandes" && remboursements && (
                                <DataTable
                                    columns={colonnesDemandes}
                                    data={remboursements}
                                    rowKey={(r) => r.id}
                                    toolbar={toolbar}
                                    emptyMessage={vide}
                                />
                            )}
                        </section>
                    </TabsContent>
                ))}
            </Tabs>

            <DetailRemboursement
                dossier={detail}
                onClose={() => setDetail(null)}
                onAction={(type, dossier) => setAction({ type, dossier })}
            />
            <ValidationDialog
                action={action?.type === "valider" ? action.dossier : null}
                onClose={() => setAction(null)}
            />
            <CorrectionTiroir
                action={action?.type === "corriger" ? action.dossier : null}
                onClose={() => setAction(null)}
            />
            <RejetDialog
                action={action?.type === "rejeter" ? action.dossier : null}
                onClose={() => setAction(null)}
            />
            <VersementDialog
                action={action?.type === "verser" ? action.dossier : null}
                onClose={() => setAction(null)}
            />
        </AdminLayout>
    );
}

function DetailRemboursement({
    dossier,
    onClose,
    onAction,
}: {
    dossier: Remboursement | null;
    onClose: () => void;
    onAction: (
        type: "valider" | "corriger" | "rejeter" | "verser",
        dossier: Remboursement,
    ) => void;
}) {
    const c = dossier?.calcul;
    const [apercu, setApercu] = useState<string | null>(null);
    useEffect(() => setApercu(null), [dossier]);

    return (
        <Sheet
            open={dossier !== null}
            onOpenChange={(ouvert) => !ouvert && onClose()}
        >
            <SheetContent
                side="right"
                showCloseButton={false}
                className="w-full gap-0 p-0 sm:max-w-lg"
            >
                {dossier && c && (
                    <>
                        <header className="flex items-start gap-3 border-b px-5 py-4">
                            <span
                                className="flex size-11 shrink-0 items-center justify-center rounded-brand bg-soft text-primary"
                                aria-hidden
                            >
                                <Undo2 {...ICON} />
                            </span>
                            <div className="min-w-0 flex-1">
                                <SheetDescription className="text-xs text-muted">
                                    Dossier {dossier.reference}
                                </SheetDescription>
                                <SheetTitle className="truncate text-lg font-medium text-gray-900">
                                    {nomComplet(
                                        dossier,
                                        dossier.etudiant ?? "Étudiant supprimé",
                                    )}
                                </SheetTitle>
                                <div className="mt-2 flex flex-wrap items-center gap-1.5">
                                    <Badge
                                        variant={
                                            VARIANTES_GROUPE[
                                                dossier.groupe.code
                                            ] ?? "neutral"
                                        }
                                    >
                                        {dossier.groupe.label}
                                    </Badge>
                                    {dossier.groupe.precision && (
                                        <span className="text-xs text-muted">
                                            {dossier.groupe.precision}
                                        </span>
                                    )}
                                </div>
                            </div>
                            <SheetClose className="inline-flex size-8 cursor-pointer items-center justify-center rounded-brand text-muted transition-colors hover:bg-soft hover:text-primary focus-visible:ring-2 focus-visible:ring-secondary focus-visible:outline-none">
                                <X {...ICON} />
                                <span className="sr-only">Fermer</span>
                            </SheetClose>
                        </header>

                        <div className="min-h-0 flex-1 space-y-6 overflow-y-auto px-5 py-5">
                            {dossier.motif_rejet && (
                                <Encadre ton="danger">
                                    Motif du rejet : {dossier.motif_rejet}
                                </Encadre>
                            )}
                            <Lignes
                                lignes={[
                                    ["Matricule", dossier.matricule],
                                    [
                                        "Téléphone",
                                        dossier.telephone
                                            ? formatTelephone(dossier.telephone)
                                            : null,
                                    ],
                                    [
                                        "Logement quitté",
                                        [
                                            dossier.residence,
                                            dossier.batiment,
                                            dossier.chambre &&
                                                `Chambre ${dossier.chambre}`,
                                        ]
                                            .filter(Boolean)
                                            .join(" · ") || null,
                                    ],
                                    [
                                        "Date de sortie",
                                        dossier.date_sortie
                                            ? dateFr(dossier.date_sortie)
                                            : null,
                                    ],
                                    [
                                        "Origine",
                                        dossier.origine === "etudiant"
                                            ? "Demande de l’étudiant"
                                            : "Ouvert par le service",
                                    ],
                                ]}
                            />

                            <div>
                                <h3 className="mb-2 text-sm font-medium text-gray-900">
                                    Calcul du remboursement
                                </h3>
                                {c.estimation ? (
                                    <Encadre ton="info">
                                        État des lieux de sortie non réalisé :
                                        caution versée de {fcfa(c.caution)}. Le
                                        montant sera calculé à la clôture du
                                        séjour.
                                    </Encadre>
                                ) : (
                                    <dl className="divide-y rounded-brand border text-sm">
                                        <LigneMontant
                                            libelle="Caution prise en compte"
                                            valeur={fcfa(c.caution)}
                                        />
                                        {[...c.degradations, ...c.loyers].map((d, i) => (
                                            <LigneMontant
                                                key={`${d.libelle}-${i}`}
                                                libelle={d.libelle}
                                                valeur={`− ${fcfa(d.montant)}`}
                                                retenue
                                            />
                                        ))}
                                        {c.total_retenues <= 0 && (
                                            <LigneMontant
                                                libelle="Retenues"
                                                valeur="Aucune"
                                            />
                                        )}
                                        <LigneMontant
                                            libelle="Montant à rembourser"
                                            valeur={fcfa(c.a_rembourser)}
                                            total
                                        />
                                    </dl>
                                )}
                                {dossier.historique
                                    .filter((h) => h.etape === "correction")
                                    .map((h) => (
                                        <CorrectionEffectuee
                                            key={h.id}
                                            etape={h}
                                        />
                                    ))}
                                {c.solde_debiteur > 0 && (
                                    <p className="mt-2 rounded-brand bg-amber-50 p-3 text-sm text-amber-800">
                                        Solde débiteur à la charge de l’étudiant
                                        : {fcfa(c.solde_debiteur)}.
                                    </p>
                                )}
                            </div>

                            <div>
                                <h3 className="mb-2 text-sm font-medium text-gray-900">
                                    Versement
                                </h3>
                                <Lignes
                                    lignes={[
                                        ["Mode", "Espèces"],
                                        ...(dossier.observations
                                            ? ([
                                                  [
                                                      "Observations de l’étudiant",
                                                      dossier.observations,
                                                  ],
                                              ] as [string, string][])
                                            : []),
                                    ]}
                                />
                                {dossier.versement && (
                                    <Lignes
                                        className="mt-2"
                                        lignes={[
                                            [
                                                "Versé par",
                                                dossier.versement.mode,
                                            ],
                                            [
                                                "Référence",
                                                dossier.versement.reference,
                                            ],
                                            [
                                                "Date du versement",
                                                dossier.versement.date
                                                    ? dateFr(
                                                          dossier.versement
                                                              .date,
                                                      )
                                                    : null,
                                            ],
                                        ]}
                                    />
                                )}
                            </div>
                        </div>

                        <footer className="flex flex-wrap gap-2 border-t px-5 py-3">
                            {dossier.urls.valider && (
                                <Button
                                    size="sm"
                                    className="h-10"
                                    onClick={() => onAction("valider", dossier)}
                                >
                                    <BadgeCheck {...ICON} aria-hidden /> Valider
                                    le montant
                                </Button>
                            )}
                            {dossier.urls.corriger && (
                                <Button
                                    variant="outline"
                                    size="sm"
                                    className="h-10"
                                    onClick={() =>
                                        onAction("corriger", dossier)
                                    }
                                >
                                    <Pencil {...ICON} aria-hidden /> Corriger
                                    les retenues
                                </Button>
                            )}
                            {dossier.urls.verser && (
                                <Button
                                    size="sm"
                                    className="h-10"
                                    onClick={() => onAction("verser", dossier)}
                                >
                                    <Banknote {...ICON} aria-hidden />{" "}
                                    Effectuer le remboursement
                                </Button>
                            )}
                            {dossier.urls.recu && (
                                <LienPdf
                                    href={dossier.urls.recu}
                                    titre="Reçu de remboursement"
                                    className={cn(
                                        buttonVariants({ size: "sm" }),
                                        "h-10",
                                    )}
                                >
                                    <Printer {...ICON} aria-hidden /> Reçu de
                                    remboursement
                                </LienPdf>
                            )}
                            {dossier.urls.decompte && (
                                <Button
                                    variant="outline"
                                    size="sm"
                                    className="h-10"
                                    onClick={() =>
                                        setApercu(dossier.urls.decompte)
                                    }
                                >
                                    <FileText {...ICON} aria-hidden /> Voir le
                                    décompte de sortie
                                </Button>
                            )}
                            {dossier.urls.rejeter && (
                                <Button
                                    variant="ghost"
                                    size="sm"
                                    className="h-10 text-red-700 hover:bg-red-50 hover:text-red-700"
                                    onClick={() => onAction("rejeter", dossier)}
                                >
                                    <Ban {...ICON} aria-hidden /> Rejeter
                                </Button>
                            )}
                        </footer>
                    </>
                )}
            </SheetContent>
            <ApercuPdfDialog
                url={apercu}
                titre="Décompte de sortie"
                description={
                    dossier
                        ? `Dossier ${dossier.reference} · ${nomComplet(dossier, dossier.etudiant ?? "Étudiant supprimé")}`
                        : undefined
                }
                chargement="Préparation du décompte…"
                onClose={() => setApercu(null)}
            />
        </Sheet>
    );
}

/** Correction des retenues passée : date et auteur, ancien et nouveau montant de chaque retenue, justification. */
function CorrectionEffectuee({
    etape,
}: {
    etape: Remboursement["historique"][number];
}) {
    const { correction } = etape;

    return (
        <section className="mt-3 overflow-hidden rounded-brand border text-sm">
            <header className="flex items-center gap-3 px-4 py-3">
                <span
                    className="flex size-9 shrink-0 items-center justify-center rounded-brand bg-amber-50 text-amber-600"
                    aria-hidden
                >
                    <Pencil {...ICON} />
                </span>
                <div className="min-w-0">
                    <h4 className="font-medium text-gray-900">
                        Retenues corrigées
                    </h4>
                    <p className="text-xs text-muted">
                        Le {dateFr(etape.date)}
                        {etape.auteur ? ` par ${etape.auteur}` : ""}
                    </p>
                </div>
            </header>
            {correction ? (
                <>
                    <ul className="divide-y border-t">
                        {correction.lignes.map((l, i) => (
                            <li
                                key={`${l.libelle}-${i}`}
                                className="flex flex-wrap items-center justify-between gap-x-4 gap-y-1 px-4 py-2.5"
                            >
                                <span className="text-gray-900">
                                    {l.libelle}
                                </span>
                                <span className="flex items-center gap-2 whitespace-nowrap tabular-nums">
                                    <span className="sr-only">Avant :</span>
                                    <del className="text-muted">{l.avant}</del>
                                    <ArrowRight
                                        className="size-3.5 text-muted"
                                        strokeWidth={1.25}
                                        aria-hidden
                                    />
                                    <span className="sr-only">Après :</span>
                                    <span className="font-medium text-primary">
                                        {l.apres}
                                    </span>
                                </span>
                            </li>
                        ))}
                    </ul>
                    <div className="border-t bg-surface px-4 py-3">
                        <p className="text-xs text-muted">Justification</p>
                        <p className="mt-0.5 break-words whitespace-pre-line text-gray-900">
                            {correction.justification}
                        </p>
                    </div>
                </>
            ) : (
                <p className="border-t px-4 py-3 text-gray-900">
                    {etape.commentaire}
                </p>
            )}
        </section>
    );
}

function LigneMontant({
    libelle,
    valeur,
    retenue,
    total,
}: {
    libelle: string;
    valeur: string;
    retenue?: boolean;
    total?: boolean;
}) {
    return (
        <div
            className={cn(
                "flex items-baseline justify-between gap-4 px-4 py-2",
                total && "bg-soft",
            )}
        >
            <dt
                className={cn(
                    "min-w-0",
                    total ? "font-medium text-primary" : "text-muted",
                )}
            >
                {libelle}
            </dt>
            <dd
                className={cn(
                    "shrink-0 tabular-nums",
                    retenue ? "text-red-700" : "text-gray-900",
                    total && "font-medium text-primary",
                )}
            >
                {valeur}
            </dd>
        </div>
    );
}

function ValidationDialog({
    action,
    onClose,
}: {
    action: Remboursement | null;
    onClose: () => void;
}) {
    const {
        register,
        reset,
        setError,
        handleSubmit,
        formState: { errors, isSubmitting },
    } = useForm<ValidationRemboursement>({
        resolver: zodResolver(validationSchema),
        defaultValues: { commentaire: "" },
    });

    useEffect(() => {
        if (action) reset({ commentaire: "" });
    }, [action, reset]);

    const valider = handleSubmit(async (valeurs) => {
        if (!action?.urls.valider) return;
        if (action.refus && !valeurs.commentaire) {
            setError(
                "commentaire",
                {
                    message:
                        "Répondez au motif de l’étudiant : votre réponse lui est communiquée.",
                },
                { shouldFocus: true },
            );
            return;
        }
        const ok = await envoyer<ValidationRemboursement>(
            action.urls.valider,
            valeurs,
            {
                setError,
                champs: ["commentaire"],
                onError: (autres) =>
                    Object.values(autres)[0] &&
                    setError("commentaire", {
                        type: "server",
                        message: Object.values(autres)[0],
                    }),
            },
        );
        if (ok) onClose();
    });

    return (
        <ConfirmDialog
            open={!!action}
            onOpenChange={(ouvert) => !ouvert && onClose()}
            title="Valider le remboursement"
            confirmLabel="Valider"
            confirmIcon={<BadgeCheck className="size-4" aria-hidden />}
            processing={isSubmitting}
            onConfirm={() => void valider()}
        >
            {action?.refus ? (
                <div className="space-y-4">
                    <Encadre ton="warning">
                        L’étudiant a refusé ce montant : {action.refus.motif}
                    </Encadre>
                    <Field
                        id="validation-reponse"
                        label="Réponse à l’étudiant"
                        required
                        error={errors.commentaire?.message}
                    >
                        <Textarea
                            id="validation-reponse"
                            rows={3}
                            maxLength={1000}
                            invalid={!!errors.commentaire}
                            {...register("commentaire")}
                        />
                    </Field>
                </div>
            ) : (
                errors.commentaire?.message && (
                    <p role="alert" className="text-sm text-red-600">
                        {errors.commentaire.message}
                    </p>
                )
            )}
        </ConfirmDialog>
    );
}

/** Correction des retenues du décompte, dans un tiroir : un montant par ligne (0 pour l'annuler), justification obligatoire. */
function CorrectionTiroir({
    action,
    onClose,
}: {
    action: Remboursement | null;
    onClose: () => void;
}) {
    const {
        register,
        reset,
        setError,
        handleSubmit,
        formState: { errors, isSubmitting },
    } = useForm<CorrectionRetenues>({
        resolver: zodResolver(correctionSchema),
        defaultValues: { lignes: [], justification: "" },
    });
    const [erreur, setErreur] = useState<string | null>(null);

    useEffect(() => {
        if (!action) return;
        setErreur(null);
        reset({
            lignes: action.retenues.map((r) => ({
                montant: String(r.montant),
                initial: r.initial,
            })),
            justification: "",
        });
    }, [action, reset]);

    const corriger = handleSubmit(async (valeurs) => {
        if (!action?.urls.corriger) return;
        setErreur(null);
        const montants = (type: "degradations" | "loyers") =>
            action.retenues.flatMap((r, i) =>
                r.type === type ? [Number(valeurs.lignes[i].montant)] : [],
            );
        const ok = await envoyer<CorrectionRetenues>(
            action.urls.corriger,
            {
                degradations: montants("degradations"),
                loyers: montants("loyers"),
                justification: valeurs.justification,
            },
            {
                setError,
                champs: ["justification"],
                onError: (autres) =>
                    setErreur(Object.values(autres)[0] ?? null),
            },
        );
        if (ok) onClose();
    });

    return (
        <Sheet
            open={!!action}
            onOpenChange={(ouvert) => !ouvert && !isSubmitting && onClose()}
        >
            {/* Un clic à côté du tiroir ne fait pas perdre la saisie. */}
            <SheetContent
                side="right"
                showCloseButton={false}
                className="w-full gap-0 p-0 sm:max-w-lg"
                onInteractOutside={(event) => event.preventDefault()}
            >
                {action && (
                    <form
                        onSubmit={corriger}
                        noValidate
                        className="flex min-h-0 flex-1 flex-col"
                    >
                        <header className="flex items-start gap-3 border-b px-5 py-4">
                            <span
                                className="flex size-11 shrink-0 items-center justify-center rounded-brand bg-soft text-primary"
                                aria-hidden
                            >
                                <Pencil {...ICON} />
                            </span>
                            <div className="min-w-0 flex-1">
                                <SheetDescription className="truncate text-xs text-muted">
                                    Dossier {action.reference} ·{" "}
                                    {nomComplet(
                                        action,
                                        action.etudiant ?? "Étudiant supprimé",
                                    )}
                                </SheetDescription>
                                <SheetTitle className="truncate text-lg font-medium text-gray-900">
                                    Corriger les retenues
                                </SheetTitle>
                            </div>
                            <SheetClose
                                disabled={isSubmitting}
                                className="inline-flex size-8 cursor-pointer items-center justify-center rounded-brand text-muted transition-colors hover:bg-soft hover:text-primary focus-visible:ring-2 focus-visible:ring-secondary focus-visible:outline-none"
                            >
                                <X {...ICON} />
                                <span className="sr-only">Fermer</span>
                            </SheetClose>
                        </header>

                        <div className="min-h-0 flex-1 space-y-4 overflow-y-auto px-5 py-5">
                            <p className="text-sm text-muted">
                                Indiquez 0 pour annuler une retenue. L’étudiant
                                devra valider ou refuser le montant recalculé.
                            </p>
                            {action.refus && (
                                <Encadre ton="warning">
                                    Motif du refus de l’étudiant :{" "}
                                    {action.refus.motif}
                                </Encadre>
                            )}
                            {action.retenues.map((r, i) => (
                                <Field
                                    key={`${r.type}-${r.rang}`}
                                    id={`retenue-${i}`}
                                    label={r.libelle}
                                    required
                                    hint={`Montant d’origine : ${fcfa(r.initial)}`}
                                    error={errors.lignes?.[i]?.montant?.message}
                                >
                                    <Input
                                        id={`retenue-${i}`}
                                        type="number"
                                        min={0}
                                        max={r.initial}
                                        invalid={!!errors.lignes?.[i]?.montant}
                                        {...register(`lignes.${i}.montant`)}
                                    />
                                </Field>
                            ))}
                            <Field
                                id="correction-justification"
                                label="Justification"
                                required
                                hint={
                                    action.refus
                                        ? "Communiquée à l’étudiant, en réponse à son refus."
                                        : undefined
                                }
                                error={errors.justification?.message}
                            >
                                <Textarea
                                    id="correction-justification"
                                    rows={4}
                                    maxLength={1000}
                                    placeholder="Ex. : reçu du loyer de novembre présenté par l’étudiant."
                                    invalid={!!errors.justification}
                                    {...register("justification")}
                                />
                            </Field>
                            {erreur && (
                                <p role="alert" className="text-sm text-red-600">
                                    {erreur}
                                </p>
                            )}
                        </div>

                        <footer className="flex flex-wrap justify-end gap-2 border-t px-5 py-3">
                            <Button
                                variant="outline"
                                size="sm"
                                className="h-10"
                                disabled={isSubmitting}
                                onClick={onClose}
                            >
                                Annuler
                            </Button>
                            <Button
                                type="submit"
                                size="sm"
                                className="h-10"
                                disabled={isSubmitting}
                            >
                                {isSubmitting ? (
                                    <Loader2
                                        {...ICON}
                                        className="animate-spin"
                                        aria-hidden
                                    />
                                ) : (
                                    <Pencil {...ICON} aria-hidden />
                                )}
                                Enregistrer la correction
                            </Button>
                        </footer>
                    </form>
                )}
            </SheetContent>
        </Sheet>
    );
}

function RejetDialog({
    action,
    onClose,
}: {
    action: Remboursement | null;
    onClose: () => void;
}) {
    const {
        register,
        reset,
        setError,
        handleSubmit,
        formState: { errors, isSubmitting },
    } = useForm<RejetRemboursement>({
        resolver: zodResolver(rejetSchema),
        defaultValues: { motif_rejet: "" },
    });

    useEffect(() => {
        if (action) reset({ motif_rejet: "" });
    }, [action, reset]);

    const rejeter = handleSubmit(async (valeurs) => {
        if (!action?.urls.rejeter) return;
        const ok = await envoyer<RejetRemboursement>(
            action.urls.rejeter,
            valeurs,
            {
                setError,
                champs: ["motif_rejet"],
                onError: (autres) =>
                    Object.values(autres)[0] &&
                    setError("motif_rejet", {
                        type: "server",
                        message: Object.values(autres)[0],
                    }),
            },
        );
        if (ok) onClose();
    });

    return (
        <ConfirmDialog
            open={!!action}
            onOpenChange={(ouvert) => !ouvert && onClose()}
            title="Rejeter la demande"
            description={
                action && (
                    <>
                        La demande {action.reference} de {nomComplet(action)}{" "}
                        sera rejetée. L’étudiant verra le motif et pourra
                        déposer une nouvelle demande.
                    </>
                )
            }
            confirmLabel="Rejeter"
            confirmIcon={<Ban className="size-4" aria-hidden />}
            danger
            processing={isSubmitting}
            onConfirm={() => void rejeter()}
        >
            <Field
                id="rejet-motif"
                label="Motif du rejet"
                required
                error={errors.motif_rejet?.message}
            >
                <Textarea
                    id="rejet-motif"
                    rows={3}
                    maxLength={1000}
                    placeholder="Ex. : sortie de chambre non encore effectuée."
                    invalid={!!errors.motif_rejet}
                    {...register("motif_rejet")}
                />
            </Field>
        </ConfirmDialog>
    );
}

function VersementDialog({
    action,
    onClose,
}: {
    action: Remboursement | null;
    onClose: () => void;
}) {
    const jour = aujourdhui();
    const {
        control,
        reset,
        setError,
        handleSubmit,
        formState: { errors, isSubmitting },
    } = useForm<VersementRemboursement>({
        resolver: zodResolver(versementSchema(jour)),
        defaultValues: { reference_versement: "", date_versement: jour },
    });

    useEffect(() => {
        if (action)
            reset({ reference_versement: "", date_versement: aujourdhui() });
    }, [action, reset]);

    const verser = handleSubmit(async (valeurs) => {
        if (!action?.urls.verser) return;
        const ok = await envoyer<VersementRemboursement>(
            action.urls.verser,
            valeurs,
            {
                setError,
                champs: ["reference_versement", "date_versement"],
                onError: (autres) =>
                    Object.values(autres)[0] &&
                    setError("date_versement", {
                        type: "server",
                        message: Object.values(autres)[0],
                    }),
            },
        );
        if (ok) onClose();
    });

    return (
        <ConfirmDialog
            open={!!action}
            onOpenChange={(ouvert) => !ouvert && onClose()}
            title="Effectuer le remboursement"
            description={
                action && (
                    <>
                        <strong className="font-medium text-gray-900">
                            {fcfa(action.montant)}
                        </strong>{" "}
                        remis en espèces à {nomComplet(action)}.
                    </>
                )
            }
            confirmLabel="Effectuer le remboursement"
            confirmIcon={<Banknote className="size-4" aria-hidden />}
            processing={isSubmitting}
            onConfirm={() => void verser()}
        >
            <div className="flex flex-col gap-4">
                <Field
                    id="versement-date"
                    label="Date du versement"
                    required
                    error={errors.date_versement?.message}
                >
                    <Controller
                        control={control}
                        name="date_versement"
                        render={({ field }) => (
                            <DatePicker
                                id="versement-date"
                                value={field.value}
                                onChange={field.onChange}
                                max={jour}
                                invalid={!!errors.date_versement}
                            />
                        )}
                    />
                </Field>
            </div>
        </ConfirmDialog>
    );
}
