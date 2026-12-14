import { zodResolver } from "@hookform/resolvers/zod";
import { Link, router } from "@inertiajs/react";
import {
    ArrowLeft,
    BadgeCheck,
    Ban,
    Banknote,
    CircleCheck,
    Eye,
    FileText,
    Inbox,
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
import { AdminLayout } from "@/components/layout/admin-layout";
import { ICON } from "@/components/layout/app-sidebar";
import { fcfa } from "@/components/paiements/shared";
import { Badge } from "@/components/ui/badge";
import { Button, buttonVariants } from "@/components/ui/button";
import { DatePicker } from "@/components/ui/date-picker";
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
    Chronologie,
    Encadre,
    Lignes,
} from "@/components/vie-residentielle/shared";
import { envoyer } from "@/lib/inertia-form";
import { formatTelephone } from "@/lib/telephone";
import { dateFr, nombre } from "@/lib/text";
import { cn } from "@/lib/utils";
import {
    rejetSchema,
    validationSchema,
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
    preavis: { requis: number; effectif: number; penalite: number } | null;
    degradations: { libelle: string; montant: number }[];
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
    statut_label: string;
    date_sortie: string | null;
    date_demande: string | null;
    /** Versement attendu au plus tard (décompte + délai de restitution du contrat). */
    echeance: string | null;
    en_retard: boolean;
    montant: number | null;
    montant_verse: number | null;
    calcul: Calcul;
    coordonnees: {
        mode: string | null;
        mode_label: string | null;
        telephone: string | null;
        titulaire: string | null;
        banque: string | null;
        rib: string | null;
        observations: string | null;
    };
    versement: {
        mode: string;
        reference: string | null;
        date: string | null;
    } | null;
    motif_rejet: string | null;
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
    }[];
    urls: {
        valider: string | null;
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

/** Onglet « Cautions versées » : un étudiant par ligne, avec la situation de son dernier dossier de remboursement. */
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
    situation: { code: string; label: string };
    dossier: Remboursement | null;
};

/** KPI de l'onglet « Cautions versées » (en nombre d'étudiants, comme la liste). */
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
    hors_delai: number;
};

/** KPI de l'onglet « Demandes des étudiants ». */
type KpisDemandes = {
    en_attente_edl: number;
    a_traiter: number;
    a_verser: number;
    en_retard: number;
    montant_du: number;
};

type Props = {
    /** Liste de l'onglet « Cautions versées » (null dans les autres onglets). */
    etudiants: Paginated<EtudiantCaution> | null;
    /** Liste des onglets « Cautions remboursées » et « Demandes des étudiants » (null dans l'onglet « Cautions versées »). */
    remboursements: Paginated<Remboursement> | null;
    compteurs: Record<Onglet, number>;
    /** Indicateurs de l'onglet ouvert (forme selon `filters.onglet`). */
    kpis: KpisCautions | KpisRembourses | KpisDemandes;
    filters: Filtres;
    /** Statuts filtrables de l'onglet ouvert. */
    statuts: Option[];
    modes: Option[];
    cites: { id: string; name: string }[];
    delaiJours: number;
    urls: { index: string; paiements: string | null };
};

const TOUS = "tous";

export const VARIANTES_STATUT: Record<string, Variante> = {
    demande: "info",
    a_verifier: "warning",
    valide: "info",
    verse: "success",
    rejete: "danger",
    sans_objet: "neutral",
    sans_dossier: "neutral",
};

const ETAPES_JOURNAL: Record<string, string> = {
    demande: "Demande déposée",
    calcul: "Montant calculé (décompte de sortie)",
    valide: "Remboursement validé",
    verse: "Caution versée",
    rejete: "Demande rejetée",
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
        label: "Cautions versées",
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

/** Onglet « Cautions versées » : encaissé, sans dossier, en cours et remboursées (en étudiants). */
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
                label="Sans dossier de remboursement"
                value={nombre(kpis.sans_dossier)}
                extra="Caution non réclamée"
                onClick={() => basculer("sans_dossier")}
                selected={statut === "sans_dossier"}
            />
            <StatCard
                tone="blue"
                label="Remboursements en cours"
                value={nombre(kpis.en_cours)}
                extra={`${fcfa(kpis.montant_du)} à rembourser`}
            />
            <StatCard
                tone="green"
                label="Cautions remboursées"
                value={nombre(kpis.rembourses)}
                extra={`${fcfa(kpis.verse)} versés`}
                onClick={() => basculer("verse")}
                selected={statut === "verse"}
            />
        </>
    );
}

/** Onglet « Cautions remboursées » : montants versés, retenues et délai de versement. */
function KpiRembourses({
    kpis,
    delaiJours,
}: {
    kpis: KpisRembourses;
    delaiJours: number;
}) {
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
                extra={
                    kpis.hors_delai > 0
                        ? `${nombre(kpis.hors_delai)} au-delà de ${delaiJours} j`
                        : `Objectif : ${delaiJours} j`
                }
                highlight={kpis.hors_delai > 0}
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
                label="En attente de l’état des lieux"
                value={nombre(kpis.en_attente_edl)}
                extra="Montant non encore calculé"
                onClick={() => basculer("demande")}
                selected={statut === "demande"}
            />
            <StatCard
                tone="amber"
                label="À vérifier"
                value={nombre(kpis.a_traiter)}
                extra="Montant calculé"
                highlight={kpis.a_traiter > 0}
                onClick={() => basculer("a_verifier")}
                selected={statut === "a_verifier"}
            />
            <StatCard
                tone="blue"
                label="Validées, à verser"
                value={nombre(kpis.a_verser)}
                extra="Prêtes pour le versement"
                onClick={() => basculer("valide")}
                selected={statut === "valide"}
            />
            <StatCard
                tone="plum"
                label="Montant restant dû"
                value={fcfa(kpis.montant_du)}
                extra={
                    kpis.en_retard > 0
                        ? `${nombre(kpis.en_retard)} demande(s) hors délai`
                        : "Dans les délais"
                }
                highlight={kpis.en_retard > 0}
            />
        </>
    );
}

type Action = {
    type: "valider" | "rejeter" | "verser";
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
    modes,
    cites,
    delaiJours,
    urls,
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
        <>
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
                    label="Enregistrer le versement"
                    icon={Banknote}
                    tone="edit"
                    onClick={() => setAction({ type: "verser", dossier: r })}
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
            {r.urls.recu && (
                <RowAction
                    label="Reçu de remboursement"
                    icon={Printer}
                    href={r.urls.recu}
                    newTab
                />
            )}
        </>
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
        cell: (r) => <RowActions>{actionsDossier(r)}</RowActions>,
    };

    const colonnesDemandes: DataTableColumn<Remboursement>[] = [
        colonneDossier,
        ...colonnesNomPrenoms<Remboursement>((r) => (r.etudiant ? r : null), {
            sous: (r) => r.matricule ?? "—",
        }),
        colonneLogement,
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
            key: "echeance",
            header: "Échéance",
            className: "whitespace-nowrap",
            cell: (r) =>
                r.versement ? (
                    <span className="text-xs text-muted">
                        Versé le {dateFr(r.versement.date)}
                    </span>
                ) : r.echeance ? (
                    <span
                        className={cn(
                            r.en_retard && "font-medium text-red-700",
                        )}
                    >
                        {dateFr(r.echeance)}
                        {r.en_retard && (
                            <span className="block text-xs">Délai dépassé</span>
                        )}
                    </span>
                ) : (
                    <span className="text-muted">—</span>
                ),
        },
        {
            key: "statut",
            header: "Statut",
            cell: (r) => (
                <Badge variant={VARIANTES_STATUT[r.statut] ?? "neutral"}>
                    {r.statut_label}
                </Badge>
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
            header: "Caution versée",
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
            header: "Remboursement",
            cell: (e) => (
                <div className="whitespace-nowrap">
                    <Badge
                        variant={
                            VARIANTES_STATUT[e.situation.code] ?? "neutral"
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
            cell: (e) =>
                e.dossier ? (
                    <RowActions>{actionsDossier(e.dossier)}</RowActions>
                ) : null,
        },
    ];

    const total =
        filters.onglet === "cautions"
            ? (etudiants?.total ?? 0)
            : (remboursements?.total ?? 0);

    const toolbar = (
        <>
            <div
                className={cn(
                    "grid flex-1 grid-cols-1 gap-3",
                    statuts.length > 0 ? "sm:grid-cols-3" : "sm:grid-cols-2",
                )}
            >
                <form onSubmit={chercher} role="search">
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
                            className="h-10"
                            aria-label={
                                filters.onglet === "cautions"
                                    ? "Filtrer par situation du remboursement"
                                    : "Filtrer par statut"
                            }
                        >
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem value={TOUS}>
                                {filters.onglet === "cautions"
                                    ? "Toutes les situations"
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
                        className="h-10"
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
            </div>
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
            <PageHeader
                title="Remboursement de caution"
                description={`Suivez la caution de chaque étudiant, du paiement au remboursement après l’état des lieux de sortie. Le montant vient du décompte de sortie ; le versement est attendu sous ${delaiJours} jours.`}
                actions={
                    urls.paiements && (
                        <Link
                            href={urls.paiements}
                            className={cn(
                                buttonVariants({
                                    variant: "outline",
                                    size: "sm",
                                }),
                                "h-10 px-4",
                            )}
                        >
                            <ArrowLeft {...ICON} aria-hidden /> Paiements des
                            loyers
                        </Link>
                    )
                }
            />

            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-4">
                {filters.onglet === "cautions" && (
                    <KpiCautions
                        kpis={kpis as KpisCautions}
                        statut={filters.statut}
                        basculer={(statut) => basculer("cautions", statut)}
                    />
                )}
                {filters.onglet === "rembourses" && (
                    <KpiRembourses
                        kpis={kpis as KpisRembourses}
                        delaiJours={delaiJours}
                    />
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
            <RejetDialog
                action={action?.type === "rejeter" ? action.dossier : null}
                onClose={() => setAction(null)}
            />
            <VersementDialog
                action={action?.type === "verser" ? action.dossier : null}
                modes={modes}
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
        type: "valider" | "rejeter" | "verser",
        dossier: Remboursement,
    ) => void;
}) {
    const c = dossier?.calcul;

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
                                <div className="mt-2 flex flex-wrap gap-1.5">
                                    <Badge
                                        variant={
                                            VARIANTES_STATUT[dossier.statut] ??
                                            "neutral"
                                        }
                                    >
                                        {dossier.statut_label}
                                    </Badge>
                                    {dossier.en_retard && (
                                        <Badge variant="danger">
                                            Délai dépassé
                                        </Badge>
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
                                    [
                                        "Échéance de versement",
                                        dossier.echeance
                                            ? dateFr(dossier.echeance)
                                            : null,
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
                                        {c.preavis &&
                                            c.preavis.penalite > 0 && (
                                                <LigneMontant
                                                    libelle={`Pénalité de préavis (${c.preavis.effectif} j / ${c.preavis.requis} j)`}
                                                    valeur={`− ${fcfa(c.preavis.penalite)}`}
                                                    retenue
                                                />
                                            )}
                                        {c.degradations.map((d, i) => (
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
                                {c.solde_debiteur > 0 && (
                                    <p className="mt-2 rounded-brand bg-amber-50 p-3 text-sm text-amber-800">
                                        Solde débiteur à la charge de l’étudiant
                                        : {fcfa(c.solde_debiteur)}.
                                    </p>
                                )}
                            </div>

                            <div>
                                <h3 className="mb-2 text-sm font-medium text-gray-900">
                                    Coordonnées de versement
                                </h3>
                                {dossier.coordonnees.mode ? (
                                    <Lignes
                                        lignes={[
                                            [
                                                "Mode demandé",
                                                dossier.coordonnees.mode_label,
                                            ],
                                            ...(dossier.coordonnees.telephone
                                                ? ([
                                                      [
                                                          "Numéro",
                                                          formatTelephone(
                                                              dossier
                                                                  .coordonnees
                                                                  .telephone,
                                                          ),
                                                      ],
                                                  ] as [string, string][])
                                                : []),
                                            ...(dossier.coordonnees.titulaire
                                                ? ([
                                                      [
                                                          "Titulaire",
                                                          dossier.coordonnees
                                                              .titulaire,
                                                      ],
                                                  ] as [string, string][])
                                                : []),
                                            ...(dossier.coordonnees.banque
                                                ? ([
                                                      [
                                                          "Banque",
                                                          dossier.coordonnees
                                                              .banque,
                                                      ],
                                                  ] as [string, string][])
                                                : []),
                                            ...(dossier.coordonnees.rib
                                                ? ([
                                                      [
                                                          "RIB",
                                                          dossier.coordonnees
                                                              .rib,
                                                      ],
                                                  ] as [string, string][])
                                                : []),
                                            ...(dossier.coordonnees.observations
                                                ? ([
                                                      [
                                                          "Observations",
                                                          dossier.coordonnees
                                                              .observations,
                                                      ],
                                                  ] as [string, string][])
                                                : []),
                                        ]}
                                    />
                                ) : (
                                    <p className="text-sm text-muted">
                                        L’étudiant n’a pas transmis de
                                        coordonnées : le mode est choisi au
                                        versement.
                                    </p>
                                )}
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

                            <div>
                                <h3 className="mb-3 text-sm font-medium text-gray-900">
                                    Avancement
                                </h3>
                                <Chronologie
                                    evenements={dossier.etapes.map((e) => ({
                                        id: e.cle,
                                        titre: e.titre,
                                        texte:
                                            e.date ??
                                            (e.etat === "en_cours"
                                                ? "En cours"
                                                : e.etat === "a_venir"
                                                  ? "À venir"
                                                  : null),
                                        ton:
                                            e.etat === "fait"
                                                ? "primary"
                                                : e.etat === "en_cours"
                                                  ? "accent"
                                                  : e.etat === "rejete"
                                                    ? "danger"
                                                    : "muted",
                                    }))}
                                />
                            </div>

                            <div>
                                <h3 className="mb-3 text-sm font-medium text-gray-900">
                                    Journal du dossier
                                </h3>
                                <Chronologie
                                    evenements={dossier.historique.map((h) => ({
                                        id: h.id,
                                        titre:
                                            ETAPES_JOURNAL[h.etape] ?? h.etape,
                                        date: h.date,
                                        texte:
                                            [h.auteur, h.commentaire]
                                                .filter(Boolean)
                                                .join(" · ") || null,
                                        ton:
                                            h.etape === "rejete"
                                                ? "danger"
                                                : h.etape === "verse"
                                                  ? "primary"
                                                  : "muted",
                                    }))}
                                />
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
                            {dossier.urls.verser && (
                                <Button
                                    size="sm"
                                    className="h-10"
                                    onClick={() => onAction("verser", dossier)}
                                >
                                    <Banknote {...ICON} aria-hidden />{" "}
                                    Enregistrer le versement
                                </Button>
                            )}
                            {dossier.urls.recu && (
                                <a
                                    href={dossier.urls.recu}
                                    target="_blank"
                                    rel="noopener noreferrer"
                                    className={cn(
                                        buttonVariants({ size: "sm" }),
                                        "h-10",
                                    )}
                                >
                                    <Printer {...ICON} aria-hidden /> Reçu de
                                    remboursement
                                </a>
                            )}
                            {dossier.urls.decompte && (
                                <a
                                    href={dossier.urls.decompte}
                                    className={cn(
                                        buttonVariants({
                                            variant: "outline",
                                            size: "sm",
                                        }),
                                        "h-10",
                                    )}
                                >
                                    <FileText {...ICON} aria-hidden /> Décompte
                                    de sortie
                                </a>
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
        </Sheet>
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
            description={
                action && (
                    <>
                        Vous confirmez le montant de{" "}
                        <strong className="font-medium text-gray-900">
                            {fcfa(action.montant)}
                        </strong>{" "}
                        calculé par le décompte de sortie de{" "}
                        {nomComplet(action)}. Le versement pourra ensuite être
                        enregistré.
                    </>
                )
            }
            confirmLabel="Valider"
            confirmIcon={<BadgeCheck className="size-4" aria-hidden />}
            processing={isSubmitting}
            onConfirm={() => void valider()}
        >
            <Field
                id="validation-commentaire"
                label="Commentaire"
                hint="Facultatif"
                error={errors.commentaire?.message}
            >
                <Textarea
                    id="validation-commentaire"
                    rows={3}
                    maxLength={1000}
                    placeholder="Ex. : retenues vérifiées avec le constat de sortie."
                    invalid={!!errors.commentaire}
                    {...register("commentaire")}
                />
            </Field>
        </ConfirmDialog>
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
                    placeholder="Ex. : numéro Mobile Money incorrect."
                    invalid={!!errors.motif_rejet}
                    {...register("motif_rejet")}
                />
            </Field>
        </ConfirmDialog>
    );
}

function VersementDialog({
    action,
    modes,
    onClose,
}: {
    action: Remboursement | null;
    modes: Option[];
    onClose: () => void;
}) {
    const jour = aujourdhui();
    const {
        register,
        control,
        reset,
        setError,
        handleSubmit,
        watch,
        formState: { errors, isSubmitting },
    } = useForm<VersementRemboursement>({
        resolver: zodResolver(versementSchema(jour)),
        defaultValues: {
            mode_reglement: "",
            reference_versement: "",
            date_versement: jour,
        },
    });
    const mode = watch("mode_reglement");

    useEffect(() => {
        // Le mode demandé par l'étudiant est proposé par défaut.
        if (action)
            reset({
                mode_reglement: action.coordonnees.mode ?? "",
                reference_versement: "",
                date_versement: aujourdhui(),
            });
    }, [action, reset]);

    const verser = handleSubmit(async (valeurs) => {
        if (!action?.urls.verser) return;
        const ok = await envoyer<VersementRemboursement>(
            action.urls.verser,
            valeurs,
            {
                setError,
                champs: [
                    "mode_reglement",
                    "reference_versement",
                    "date_versement",
                ],
                onError: (autres) =>
                    Object.values(autres)[0] &&
                    setError("mode_reglement", {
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
            title="Enregistrer le versement"
            description={
                action && (
                    <>
                        <strong className="font-medium text-gray-900">
                            {fcfa(action.montant)}
                        </strong>{" "}
                        remboursés à {nomComplet(action)}
                        {action.coordonnees.telephone
                            ? ` (${formatTelephone(action.coordonnees.telephone)})`
                            : ""}
                        . Un paiement « remboursé » est enregistré et le reçu
                        devient disponible pour l’étudiant.
                    </>
                )
            }
            confirmLabel="Enregistrer le versement"
            confirmIcon={<Banknote className="size-4" aria-hidden />}
            processing={isSubmitting}
            onConfirm={() => void verser()}
        >
            <div className="flex flex-col gap-4">
                <Field
                    id="versement-mode"
                    label="Mode de versement"
                    required
                    error={errors.mode_reglement?.message}
                >
                    <Controller
                        control={control}
                        name="mode_reglement"
                        render={({ field }) => (
                            <Select
                                value={field.value || undefined}
                                onValueChange={field.onChange}
                            >
                                <SelectTrigger
                                    id="versement-mode"
                                    invalid={!!errors.mode_reglement}
                                >
                                    <SelectValue placeholder="Choisir le mode" />
                                </SelectTrigger>
                                <SelectContent>
                                    {modes.map((m) => (
                                        <SelectItem
                                            key={m.value}
                                            value={m.value}
                                        >
                                            {m.label}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        )}
                    />
                </Field>
                <Field
                    id="versement-reference"
                    label="Référence de la transaction"
                    required={mode !== "especes"}
                    hint={
                        mode === "especes"
                            ? "Facultatif pour un versement en espèces (n° de bordereau de caisse…)."
                            : "Référence Mobile Money ou du virement."
                    }
                    error={errors.reference_versement?.message}
                >
                    <Input
                        id="versement-reference"
                        maxLength={100}
                        placeholder="Ex. : MP241214.1532.A12345"
                        invalid={!!errors.reference_versement}
                        {...register("reference_versement")}
                    />
                </Field>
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
