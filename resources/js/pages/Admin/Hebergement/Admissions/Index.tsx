import { Link, router } from '@inertiajs/react';
import { CalendarClock, CircleCheck, CirclePlay, ListChecks, Download, Eye, FilePlus2, FileSpreadsheet, FolderOpen, GraduationCap, Info, Link2, MapPin, Printer, Search, Send, X } from 'lucide-react';
import { useEffect, useRef, useState, type ReactNode } from 'react';
import { DemandeDerogationDialog, LiensDerogationDialog, type ContexteDerogation } from '@/components/campagnes/demande-derogation-dialog';
import { PvCommissionDialog } from '@/components/campagnes/pv-commission-dialog';
import { OngletsCampagnesAdmissions } from '@/components/campagnes/onglets-campagnes-admissions';
import { OngletsRecevables, SuiteRecevableBadge, TableauClassement, type Classement, type SuiteRecevable } from '@/components/campagnes/liste-provisoire';
import { Badge } from '@/components/ui/badge';
import { DataTable, type DataTableColumn } from '@/components/data-table/data-table';
import { ConfirmDialog } from '@/components/feedback/confirm-dialog';
import { AdminLayout } from '@/components/layout/admin-layout';
import { ICON } from '@/components/layout/app-sidebar';
import { Button, buttonVariants } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { Field } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { KpiFilters, type KpiFilter } from '@/components/ui/kpi-filters';
import { PageHeader } from '@/components/ui/page-header';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Textarea } from '@/components/ui/textarea';
import { envoyer } from '@/lib/inertia-form';
import { colonnesNomPrenoms } from '@/components/etudiant/colonnes-nom';
import { dateFr, nombre } from '@/lib/text';
import { cn } from '@/lib/utils';
import type { Paginated } from '@/types/global';

/**
 * Toutes les demandes (historique de la campagne, conservé après la publication), demandes recevables (tous les critères conformes), demandes irrecevables (au moins un critère
 * non conforme, ou demande classée au-delà de la liste élargie), demandes refusées (refusées ou annulées par l'administration pendant la validation), la décision de la
 * commission (onglet à part, `validees` : onglets « Demandes validées » et « File d’attente ») et la liste
 * définitive (onglet à part : demandes validées approuvées en commission).
 */
type Filtre = 'toutes' | 'recevables' | 'rejetees' | 'refusees' | 'validees' | 'definitives';

type Dossier = {
    id: string;
    name: string;
    nom: string;
    prenoms: string;
    /** Civilité de l'étudiant (nom du genre : Homme, Femme). */
    civilite: string | null;
    numero_demande: string | null;
    demande_id: string | null;
    /** Volet de la demande dans sa campagne : admission (nouvel étudiant) ou réadmission (ancien résident). */
    type_demande: 'admission' | 'readmission' | null;
    /** Demande par dérogation : étudiant intégré par l'administration sans demande déposée (dépôts clos). */
    par_derogation: boolean;
    etat_dossier: string | null;
    date: string | null;
    demandes: number | null;
    url: string | null;
    /** Demandes irrecevables : rang dans le volet (admission ou réadmission). */
    rang: number | null;
    /** Demandes irrecevables : demande conforme, écartée car la liste élargie est complète. */
    hors_liste: boolean;
    /** Refusé par le barème de scoring : peut être rendu éligible en un clic. */
    refus_automatique: boolean;
    /** Demandes recevables : décision prise (les demandes décidées par la commission restent dans la liste) ; null ailleurs. */
    suite: SuiteRecevable | null;
};

type Props = {
    dossiers: Paginated<Dossier>;
    /** `derogation` : demandes par dérogation de la campagne choisie. */
    stats: Record<Filtre | 'derogation', number>;
    etat: Filtre;
    /** Demandes recevables seulement : onglets liste des demandes / listes provisoires d'admission et de réadmission. */
    classement: Classement | null;
    /** `type` : type de demande (admission ou réadmission), vide pour tous ; `campagne` : campagne choisie dans le bandeau (vide : campagne par défaut). */
    filters: { q: string; etat_dossier: string; type: string; campagne: string; derogation: boolean; sexe: string; filiere: string; niveau: string };
    /**
     * « Toutes les demandes » d'une campagne : options des filtres « Sexe » (nombre de demandes selon les autres filtres),
     * « Filière » et « Niveau » (valeurs saisies dans les demandes de la campagne) ; null ailleurs.
     */
    criteres: { sexes: (OptionCritere & { nombre: number })[]; filieres: OptionCritere[]; niveaux: OptionCritere[] } | null;
    /** États possibles de `Demande.etat_dossier` (`DossierWorkflow::LABELS`). */
    etatsDossier: { value: string; label: string }[];
    colonnes: { historique: boolean };
    /** Liste des demandes et décision de la commission : campagnes proposées dans le bandeau, la plus récente d'abord (vide sur les listes définitives). */
    campagnes: CampagneOption[];
    /** Liste des demandes : campagne choisie (par défaut la campagne active) ; autres onglets : campagne active. */
    campagneActive: (CampagneOption & { echeance: string | null; moyenne_min: number | string | null; distance_min: number | string | null }) | null;
    urls: { campagnes: string | null; admissions: string | null; leverRefus: string | null; filtres: Record<Filtre | 'derogation', string | null> };
    /** « Toutes les demandes », dépôts clos : bouton « Demande par dérogation » (étudiant sans demande) ; null sinon. */
    derogation: ContexteDerogation | null;
};

type CampagneOption = { id: string; libelle: string | null; annee: string | null; active: boolean };

type OptionCritere = { value: string; label: string };

/** Filtres de la liste des demandes envoyés au serveur (vides : non filtré). */
type ValeursFiltres = { q: string; etat_dossier: string; type?: string; campagne?: string; sexe?: string; filiere?: string; niveau?: string };

/** Libellé et année d'une campagne (liste du bandeau). */
const nomCampagne = (campagne: CampagneOption) => [campagne.libelle || 'Campagne', campagne.annee].filter(Boolean).join(' ');

/** Filtre « Type de demande » de la liste des demandes. */
const TYPES_DEMANDE = [
    { value: 'admission', label: 'Admission' },
    { value: 'readmission', label: 'Réadmission' },
];

/**
 * Rapport de la commission et listes définitives : répartition des demandes de l'onglet ouvert entre celles retenues sur
 * critères (tous les critères de la campagne conformes) et celles retenues par dérogation.
 */
function IndicateursOrigine({ origines, definitive, attente }: { origines: { criteres: number; derogation: number }; definitive: boolean; attente: boolean }) {
    const sujet = attente ? 'En file d’attente' : definitive ? 'Admis' : 'Validées';
    const items: KpiFilter[] = [
        { key: 'total', label: `${sujet} au total`, value: nombre(origines.criteres + origines.derogation), tone: 'blue', extra: attente ? 'File d’attente' : definitive ? 'Liste définitive' : 'Demandes validées' },
        { key: 'criteres', label: `${sujet} sur critères`, value: nombre(origines.criteres), tone: 'green', extra: 'Tous les critères de la campagne conformes' },
        { key: 'derogation', label: `${sujet} par dérogation`, value: nombre(origines.derogation), tone: 'amber', extra: 'Critères dérogés ou demande par dérogation' },
    ];
    return <KpiFilters label={definitive ? 'Répartition des admis' : 'Répartition des demandes retenues'} items={items} className="xl:grid-cols-3" />;
}

const TITRES: Record<Filtre, string> = {
    toutes: 'Toutes les demandes',
    recevables: 'Demandes recevables',
    rejetees: 'Demandes irrecevables',
    refusees: 'Demandes refusées',
    validees: 'Rapport de la commission',
    definitives: 'Listes définitives',
};

/**
 * Liste des demandes de logement (remplace `admission/admission.blade.php`).
 * Les étudiants déjà logés sont suivis sur la page « Résidents & contrats ».
 */
export default function AdmissionsIndex({ dossiers, stats, etat, classement, filters, etatsDossier, colonnes, campagnes, campagneActive, urls, derogation, criteres }: Props) {
    /** Fenêtres « Demande par dérogation » et « Liens envoyés ». */
    const [derogationOuverte, setDerogationOuverte] = useState(false);
    const [liensOuverts, setLiensOuverts] = useState(false);
    /**
     * Onglets « Décision de la commission » et « Listes définitives » : pages à part du menu, sans les indicateurs de la
     * liste des demandes.
     */
    const ongletMenu = etat === 'validees' ? 'validees' : etat === 'definitives' ? 'definitives' : 'admissions';
    /** Hors listes provisoires (décision de la commission, listes définitives) : admissions et réadmissions mêlées, filtrables par type. */
    const parType = classement !== null && classement.type !== 'provisoire';
    /** Approbation en commission de la décision de la commission (demandes validées et file d'attente) : fenêtre de confirmation. */
    const [aApprouver, setAApprouver] = useState(false);
    const [approbation, setApprobation] = useState(false);
    const [erreurApprobation, setErreurApprobation] = useState<string | null>(null);
    /** Publication de l'onglet ouvert des listes définitives (avant tout téléchargement) : fenêtre de confirmation. */
    const [aPublier, setAPublier] = useState(false);
    const [publication, setPublication] = useState(false);
    const [erreurPublication, setErreurPublication] = useState<string | null>(null);
    /** Campagne encore en cours : motif de sa terminaison, exigé pour publier. */
    const [motifTerminaison, setMotifTerminaison] = useState('');
    const [erreurTerminaison, setErreurTerminaison] = useState<string | null>(null);
    /** « Tout valider » la liste provisoire des admissions : fenêtre de confirmation. */
    const [aValider, setAValider] = useState(false);
    /** Onglet « Liste provisoire » ouvert (admission ou réadmission), décision de la commission ou listes définitives : le classement remplace la liste des demandes. */
    const listeProvisoire = classement !== null && classement.liste !== 'demandes';
    const [recherche, setRecherche] = useState(filters.q);
    /** Onglet choisi (mis à jour dès le clic) ; il diffère de `classement.liste` le temps du chargement. */
    const [ongletVise, setOngletVise] = useState(classement?.liste ?? 'demandes');
    const changement = classement !== null && ongletVise !== classement.liste;
    /** Refus automatiques cochés (identifiants de demande), à rendre éligibles ensemble. */
    const [selection, setSelection] = useState<string[]>([]);
    /** Levée de refus automatiques à confirmer : un dossier, ou la `selection`. */
    const [aLever, setALever] = useState<Dossier | 'selection' | null>(null);
    const [levee, setLevee] = useState(false);
    const [motifLevee, setMotifLevee] = useState('');
    const [erreurLevee, setErreurLevee] = useState<string | null>(null);

    // Lignes cochables : refus prononcés par le barème (un refus d'agent passe par le réexamen).
    const selectionnables = urls.leverRefus ? dossiers.data.filter((d) => d.refus_automatique && d.demande_id).map((d) => d.demande_id as string) : [];
    const toutCoche = selectionnables.length > 0 && selectionnables.every((id) => selection.includes(id));
    const basculer = (id: string, coche: boolean) => setSelection((courante) => (coche ? [...new Set([...courante, id])] : courante.filter((x) => x !== id)));

    // La sélection ne vaut que pour la page affichée (changement de page, de filtre ou levée effectuée).
    useEffect(() => setSelection([]), [dossiers]);

    // Nouvel onglet affiché : l'onglet choisi et la recherche suivent la réponse du serveur (la page est conservée).
    useEffect(() => {
        setOngletVise(classement?.liste ?? 'demandes');
        setRecherche(filters.q);
    }, [classement?.liste]);

    const leverRefus = async () => {
        if (!urls.leverRefus || !aLever) return;
        const demandes = aLever === 'selection' ? selection : aLever.demande_id ? [aLever.demande_id] : [];
        if (demandes.length === 0) return;
        // Dérogation au barème : motif obligatoire (le serveur le revérifie).
        if (motifLevee.trim() === '') {
            setErreurLevee('Le motif de la dérogation est obligatoire.');
            return;
        }
        setLevee(true);
        const ok = await envoyer(
            urls.leverRefus,
            { demandes, motif: motifLevee.trim() },
            { onError: (retour) => setErreurLevee(retour.motif ?? Object.values(retour)[0] ?? null) },
        );
        setLevee(false);
        if (ok) {
            setALever(null);
            setMotifLevee('');
        }
    };
    const publier = async () => {
        if (!classement?.publication?.url) return;
        // Campagne encore en cours : motif de la terminaison obligatoire (le serveur le revérifie).
        const enCours = classement.publication.cloture !== null;
        if (enCours && motifTerminaison.trim().length < 5) {
            setErreurTerminaison(motifTerminaison.trim() === '' ? 'Indiquez le motif de la terminaison de la campagne.' : 'Le motif doit contenir au moins 5 caractères.');
            return;
        }
        setPublication(true);
        const ok = await envoyer(classement.publication.url, enCours ? { motif_terminaison: motifTerminaison.trim() } : {}, {
            onError: (retour) => {
                setErreurTerminaison(retour.motif_terminaison ?? null);
                setErreurPublication(retour.motif_terminaison ? null : (retour.publication ?? Object.values(retour)[0] ?? null));
            },
        });
        setPublication(false);
        if (ok) {
            setAPublier(false);
            setMotifTerminaison('');
        }
    };
    const approuver = async () => {
        if (!classement?.approbation) return;
        setApprobation(true);
        const ok = await envoyer(classement.approbation.url, {}, { onError: (retour) => setErreurApprobation(retour.approbation ?? Object.values(retour)[0] ?? null) });
        setApprobation(false);
        if (ok) setAApprouver(false);
    };
    const premierRendu = useRef(true);

    // Recherche et filtre côté serveur (retour en page 1, onglet KPI conservé par l'URL).
    const appliquer = (valeurs: ValeursFiltres) => {
        // La campagne choisie dans le bandeau est conservée (recherche, filtres, réinitialisation).
        const parametres = Object.fromEntries(
            // Indicateur « Demandes par dérogation » conservé lui aussi.
            Object.entries({ campagne: filters.campagne, derogation: filters.derogation ? '1' : '', ...valeurs })
                .filter(([, valeur]) => (valeur ?? '').trim() !== '')
                .map(([cle, valeur]) => [cle, (valeur ?? '').trim()]),
        );
        // L'onglet ouvert (liste provisoire, demandes validées ou file d'attente) est conservé.
        if (classement && classement.liste !== 'demandes' && classement.liste !== 'toutes') parametres.liste = classement.liste;
        router.get(window.location.pathname, parametres, { preserveState: true, preserveScroll: true, replace: true });
    };

    /** Filtres affichés de la liste des demandes, conservés quand l'un d'eux change. */
    const filtresCourants: ValeursFiltres = { q: recherche, etat_dossier: filters.etat_dossier, type: filters.type, sexe: filters.sexe, filiere: filters.filiere, niveau: filters.niveau };

    // Recherche lancée 350 ms après la dernière frappe.
    useEffect(() => {
        if (premierRendu.current) {
            premierRendu.current = false;
            return;
        }
        if (recherche.trim() === filters.q) return;
        const minuteur = window.setTimeout(() => appliquer({ ...filtresCourants, q: recherche }), 350);
        return () => window.clearTimeout(minuteur);
    }, [recherche]);

    const filtre = filters.q !== '' || filters.etat_dossier !== '' || filters.type !== '' || filters.derogation || filters.sexe !== '' || filters.filiere !== '' || filters.niveau !== '';
    const vide = (valeur: string | null | undefined) => valeur || <span className="text-muted">—</span>;

    const colonnesTableau: DataTableColumn<Dossier>[] = [
        ...(selectionnables.length > 0
            ? [
                  {
                      key: 'selection',
                      header: (
                          <Checkbox
                              aria-label="Sélectionner tous les refus automatiques de la page"
                              checked={toutCoche ? true : selection.length > 0 ? 'indeterminate' : false}
                              onCheckedChange={(coche) => setSelection(coche === true ? selectionnables : [])}
                          />
                      ),
                      headClassName: 'w-10',
                      cell: (d: Dossier) =>
                          d.refus_automatique && d.demande_id ? (
                              <Checkbox
                                  aria-label={`Sélectionner ${d.name}`}
                                  checked={selection.includes(d.demande_id)}
                                  onCheckedChange={(coche) => basculer(d.demande_id as string, coche === true)}
                              />
                          ) : null,
                  },
              ]
            : []),
        etat === 'rejetees'
            ? { key: 'rang', header: 'Rang', headClassName: 'w-16', className: 'font-medium tabular-nums', cell: (d) => vide(d.rang === null ? null : String(d.rang)) }
            : { key: 'num', header: '#', headClassName: 'w-12', className: 'text-muted tabular-nums', cell: (d) => (dossiers.from ?? 1) + dossiers.data.indexOf(d) },
        { key: 'civilite', header: 'Civilité', className: 'whitespace-nowrap', cell: (d) => vide(d.civilite) },
        ...colonnesNomPrenoms<Dossier>((d) => d, { avatar: true, sous: (d) => d.numero_demande && `#${d.numero_demande}` }),
        {
            key: 'date',
            header: 'Date de demande',
            className: 'whitespace-nowrap',
            cell: (d) => (
                <>
                    {dateFr(d.date)}
                    <p className="text-xs text-muted">{d.date?.slice(11, 16)}</p>
                </>
            ),
        },
        ...(colonnes.historique
            ? ([{ key: 'demandes', header: 'Demandes (toutes campagnes)', className: 'text-center tabular-nums', headClassName: 'text-center', cell: (d) => nombre(d.demandes) }] satisfies DataTableColumn<Dossier>[])
            : []),
        {
            key: 'type',
            header: 'Type de demande',
            cell: (d) =>
                d.type_demande || d.par_derogation ? (
                    <div className="flex flex-wrap items-center gap-1.5">
                        {d.type_demande && (
                            <Badge variant={d.type_demande === 'readmission' ? 'info' : 'success'}>{d.type_demande === 'readmission' ? 'Réadmission' : 'Admission'}</Badge>
                        )}
                        {d.par_derogation && (
                            <Badge variant="warning" title="Demande saisie par dérogation, après la clôture des dépôts">
                                Par dérogation
                            </Badge>
                        )}
                    </div>
                ) : (
                    vide(null)
                ),
        },
        ...(etat === 'recevables'
            ? ([{ key: 'suite', header: 'Décision', cell: (d) => (d.suite ? <SuiteRecevableBadge suite={d.suite} /> : vide(null)) }] satisfies DataTableColumn<Dossier>[])
            : []),
        ...(etat === 'rejetees'
            ? ([
                  {
                      key: 'motif',
                      header: 'Motif',
                      cell: (d) => <Badge variant={d.hors_liste ? 'warning' : 'danger'}>{d.hors_liste ? 'Liste élargie complète' : 'Critère non conforme'}</Badge>,
                  },
              ] satisfies DataTableColumn<Dossier>[])
            : []),
        {
            key: 'actions',
            header: <span className="sr-only">Actions</span>,
            className: 'text-right',
            cell: (d) => (
                <div className="flex justify-end gap-2">
                    {d.refus_automatique && d.demande_id && urls.leverRefus && (
                        <Button variant="secondary" size="sm" className="whitespace-nowrap" onClick={() => setALever(d)}>
                            <CircleCheck className="size-4" aria-hidden /> Rendre éligible
                        </Button>
                    )}
                    {/* « Toutes les demandes » : pas de bouton « Suivre le dossier » (le clic sur la ligne ouvre le dossier). */}
                    {d.url && etat !== 'toutes' && (
                        <Link href={d.url} aria-label={`Suivre le dossier de ${d.name}`} title="Suivre le dossier" className={buttonVariants({ variant: 'ghost', size: 'icon' })}>
                            <Eye {...ICON} aria-hidden />
                        </Link>
                    )}
                </div>
            ),
        },
    ];

    return (
        <AdminLayout title="Admissions">
            <PageHeader
                title="Admissions"
                aside={
                    // Campagne affichée : en haut, à l’opposé du titre.
                    campagneActive &&
                    (ongletMenu !== 'definitives' && campagnes.length > 0 ? (
                                // Liste des demandes et décision de la commission : les indicateurs et les listes suivent la
                                // campagne choisie (libellé + année ; par défaut la campagne active, sinon la plus récente).
                                <Select value={campagneActive.id} onValueChange={(id) => appliquer({ q: recherche, etat_dossier: filters.etat_dossier, type: filters.type, campagne: id })}>
                                    <SelectTrigger aria-label="Campagne affichée" className="h-9 w-full border-[#C6E3A6] bg-soft text-[#004D00] sm:w-72">
                                        <span className="flex min-w-0 items-center gap-1.5">
                                            <CirclePlay className="size-4 shrink-0" aria-hidden />
                                            <SelectValue />
                                        </span>
                                    </SelectTrigger>
                                    <SelectContent align="end">
                                        {campagnes.map((option) => (
                                            <SelectItem key={option.id} value={option.id}>
                                                {nomCampagne(option)}
                                                {option.active && <span className="text-muted"> · active</span>}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                            ) : (
                                <span className="inline-flex items-center gap-1.5 rounded-brand border border-[#C6E3A6] bg-soft px-3 py-1 text-[#004D00]">
                                    <CirclePlay className="size-4" aria-hidden />
                                    <strong className="font-medium">Campagne active {campagneActive.annee}</strong>
                                </span>
                            ))
                }
            />

            {/* Critères de la campagne : à droite, sur la ligne des onglets Campagnes / Admissions. */}
            <OngletsCampagnesAdmissions
                actif={ongletMenu}
                urls={{
                    campagnes: urls.campagnes,
                    admissions: urls.admissions,
                    validees: urls.filtres?.validees ?? null,
                    definitives: urls.filtres?.definitives ?? null,
                }}
                aside={
                    campagneActive ? (
                        <>
                            {campagneActive.echeance && <Element icone={<CalendarClock className="size-4" aria-hidden />}>Échéance : {dateFr(campagneActive.echeance)}</Element>}
                            {campagneActive.moyenne_min && <Element icone={<GraduationCap className="size-4" aria-hidden />}>Moyenne min. {campagneActive.moyenne_min}/20</Element>}
                            {campagneActive.distance_min && <Element icone={<MapPin className="size-4" aria-hidden />}>Distance min. {campagneActive.distance_min} km</Element>}
                        </>
                    ) : (
                        <Element icone={<Info className="size-4" aria-hidden />}>Aucune campagne active pour le moment.</Element>
                    )
                }
            />

            {urls.filtres && ongletMenu === 'admissions' && (
                <KpiFilters
                    label="Filtrer les dossiers"
                    className={urls.filtres.derogation ? 'xl:grid-cols-5' : undefined}
                    active={etat === 'toutes' && filters.derogation ? 'derogation' : etat}
                    items={([
                        { key: 'toutes', label: 'Toutes les demandes', value: nombre(stats.toutes), tone: 'blue', href: urls.filtres.toutes ?? undefined, extra: 'Demandes reçues' },
                        { key: 'recevables', label: 'Demandes recevables', value: nombre(stats.recevables), tone: 'green', href: urls.filtres.recevables ?? undefined, extra: 'Tous les critères conformes' },
                        { key: 'rejetees', label: 'Demandes irrecevables', value: nombre(stats.rejetees), tone: 'plum', href: urls.filtres.rejetees ?? undefined, extra: 'Critère non conforme ou liste élargie complète' },
                        { key: 'refusees', label: 'Demandes refusées', value: nombre(stats.refusees), tone: 'red', href: urls.filtres.refusees ?? undefined, extra: 'Par l’administration' },
                        { key: 'derogation', label: 'Demandes par dérogation', value: nombre(stats.derogation), tone: 'amber', href: urls.filtres.derogation ?? undefined, extra: 'Étudiants intégrés après la clôture' },
                    ] satisfies KpiFilter[]).filter((item) => item.href)}
                />
            )}

            {classement?.origines && (
                <IndicateursOrigine origines={classement.origines} definitive={classement.type === 'definitive'} attente={classement.decision === 'attente'} />
            )}

            <section className="mt-6">
                {classement ? (
                    // Demandes recevables, décision de la commission, listes définitives : onglets à droite du titre, sur la même ligne.
                    <div className="mb-4 flex flex-wrap items-end gap-x-4 gap-y-1 border-b">
                        <h2 className="py-2.5 text-base font-medium text-gray-900">{TITRES[etat]}</h2>
                        {classement.onglets.length > 0 ? (
                            <OngletsRecevables classement={classement} actif={ongletVise} onSelect={setOngletVise} />
                        ) : (
                            // Liste unique (sans onglets) : nombre de demandes.
                            <span className="ml-auto py-2.5 text-sm text-muted">{nombre(classement.lignes?.total ?? 0)} demande(s)</span>
                        )}
                    </div>
                ) : (
                    <div className="mb-3 flex items-baseline justify-between gap-3">
                        <h2 className="text-base font-medium text-gray-900">{etat === 'toutes' && filters.derogation ? 'Demandes par dérogation' : (TITRES[etat] ?? 'Dossiers')}</h2>
                        <span className="text-sm text-muted">{dossiers.total} dossier(s)</span>
                    </div>
                )}
                {classement?.procesVerbaux?.length ? (
                    <section aria-labelledby="commission-pvs" className="mb-4 rounded-brand border bg-white p-4">
                        <h3 id="commission-pvs" className="text-sm font-semibold">Procès-verbaux de la commission</h3>
                        <ul className="mt-2 divide-y">
                            {classement.procesVerbaux.map((pv) => (
                                <li key={pv.url} className="flex flex-wrap items-center justify-between gap-2 py-2 text-sm">
                                    <span>{pv.reference} · Enregistré le {pv.date}</span>
                                    <a href={pv.url} target="_blank" rel="noopener noreferrer" className={buttonVariants({ variant: 'outline', size: 'sm' })}>
                                        <Printer {...ICON} aria-hidden />
                                        Ouvrir le PV (PDF)
                                    </a>
                                </li>
                            ))}
                        </ul>
                    </section>
                ) : null}
                {/* Changement d'onglet : contenu atténué pendant le chargement, puis fondu à l'arrivée du nouvel onglet. */}
                <div
                    key={classement?.liste ?? etat}
                    aria-busy={changement}
                    className={cn(
                        'transition-opacity duration-300 animate-in fade-in-0 slide-in-from-bottom-1 motion-reduce:animate-none motion-reduce:transition-none',
                        changement && 'pointer-events-none opacity-50',
                    )}
                >
                {classement && listeProvisoire ? (
                    <TableauClassement
                        classement={classement}
                        filtre={filters.q !== ''}
                        toolbar={
                            <div className="flex w-full flex-col gap-3 sm:flex-row sm:flex-wrap sm:items-center">
                                <div className="w-full sm:w-72">
                                    <Input
                                        type="search"
                                        value={recherche}
                                        onChange={(event) => setRecherche(event.target.value)}
                                        placeholder="Nom, matricule ou n° de demande…"
                                        aria-label="Rechercher dans la liste provisoire"
                                        icon={<Search />}
                                        className="h-10"
                                    />
                                </div>
                                {parType && (
                                    // Décision de la commission / listes définitives : admissions et réadmissions, filtrées par type de demande.
                                    <Select value={filters.type || 'tous'} onValueChange={(valeur) => appliquer({ q: recherche, etat_dossier: '', type: valeur === 'tous' ? '' : valeur })}>
                                        <SelectTrigger aria-label="Filtrer par type de demande" className="h-10 w-full sm:w-48">
                                            <SelectValue />
                                        </SelectTrigger>
                                        <SelectContent>
                                            <SelectItem value="tous">Tous les types</SelectItem>
                                            {TYPES_DEMANDE.map((option) => (
                                                <SelectItem key={option.value} value={option.value}>
                                                    {option.label}
                                                </SelectItem>
                                            ))}
                                        </SelectContent>
                                    </Select>
                                )}
                                {(filters.q !== '' || (parType && filters.type !== '')) && (
                                    <Button
                                        variant="ghost"
                                        size="sm"
                                        className="h-10"
                                        onClick={() => {
                                            setRecherche('');
                                            appliquer({ q: '', etat_dossier: '' });
                                        }}
                                    >
                                        <X className="size-4" aria-hidden />
                                        Réinitialiser
                                    </Button>
                                )}
                                {classement.validationGroupee && (
                                    <Button
                                        className="h-10 sm:ml-auto"
                                        disabled={classement.validationGroupee.nombre === 0}
                                        onClick={() => {
                                            setAValider(true);
                                        }}
                                    >
                                        <ListChecks {...ICON} aria-hidden />
                                        Tout valider
                                    </Button>
                                )}
                                {classement.approbation && (
                                    <Button
                                        className="h-10 sm:ml-auto"
                                        disabled={classement.approbation.validees + classement.approbation.attente === 0}
                                        onClick={() => {
                                            setErreurApprobation(null);
                                            setAApprouver(true);
                                        }}
                                    >
                                        <ListChecks className="size-4" aria-hidden />
                                        Approuver la liste
                                    </Button>
                                )}
                                {classement.publication?.url && (
                                    // Listes définitives : « Publier » avant de pouvoir télécharger.
                                    <Button
                                        className="h-10 sm:ml-auto"
                                        disabled={classement.publication.validees + classement.publication.attente === 0}
                                        onClick={() => {
                                            setErreurPublication(null);
                                            setErreurTerminaison(null);
                                            setAPublier(true);
                                        }}
                                    >
                                        <Send className="size-4" aria-hidden />
                                        Publier les listes
                                    </Button>
                                )}
                                {classement.publication?.publiee && classement.publication.date && (
                                    <span className={cn('inline-flex h-10 items-center gap-1.5 text-sm text-muted', !classement.publication.url && 'sm:ml-auto')}>
                                        <CircleCheck className="size-4 text-[#006400]" aria-hidden />
                                        Publiée le {dateFr(classement.publication.date)} à {classement.publication.date.slice(11, 16)}
                                    </span>
                                )}
                                {classement.exports && (
                                    <DropdownMenu>
                                        <DropdownMenuTrigger asChild>
                                            <Button variant="secondary" className={cn('h-10', !classement.publication?.date && !classement.validationGroupee && 'sm:ml-auto')} disabled={classement.compteurs[classement.liste] === 0}>
                                                <Download className="size-4" aria-hidden />
                                                Télécharger
                                            </Button>
                                        </DropdownMenuTrigger>
                                        <DropdownMenuContent align="end" className="w-52">
                                            <DropdownMenuItem asChild className="cursor-pointer">
                                                <a href={classement.exports.excel} download>
                                                    <FileSpreadsheet aria-hidden />
                                                    Excel (.xlsx)
                                                </a>
                                            </DropdownMenuItem>
                                            <DropdownMenuItem asChild className="cursor-pointer">
                                                <a href={classement.exports.pdf} target="_blank" rel="noopener">
                                                    <Printer aria-hidden />
                                                    Imprimer (PDF)
                                                </a>
                                            </DropdownMenuItem>
                                        </DropdownMenuContent>
                                    </DropdownMenu>
                                )}
                            </div>
                        }
                    />
                ) : (
                <DataTable
                    columns={colonnesTableau}
                    data={dossiers}
                    // Historique d’une campagne : un étudiant peut y avoir plusieurs demandes.
                    rowKey={(d) => d.demande_id ?? d.id}
                    // Clic sur la ligne = « Suivre le dossier ».
                    rowHref={(d) => d.url}
                    toolbar={
                        <div className="flex w-full flex-col gap-3 sm:flex-row sm:flex-wrap sm:items-center">
                            <div className="w-full sm:w-72">
                                <Input
                                    type="search"
                                    value={recherche}
                                    onChange={(event) => setRecherche(event.target.value)}
                                    placeholder="Nom, matricule, téléphone, n° demande…"
                                    aria-label="Rechercher une demande"
                                    icon={<Search />}
                                    className="h-10"
                                />
                            </div>
                            <Select
                                value={filters.etat_dossier || 'tous'}
                                onValueChange={(valeur) => appliquer({ ...filtresCourants, etat_dossier: valeur === 'tous' ? '' : valeur })}
                            >
                                <SelectTrigger aria-label="Filtrer par statut de la demande" className="h-10 w-full sm:w-56">
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="tous">Tous les statuts</SelectItem>
                                    {etatsDossier.map((option) => (
                                        <SelectItem key={option.value} value={option.value}>
                                            {option.label}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                            <Select
                                value={filters.type || 'tous'}
                                onValueChange={(valeur) => appliquer({ ...filtresCourants, type: valeur === 'tous' ? '' : valeur })}
                            >
                                <SelectTrigger aria-label="Filtrer par type de demande" className="h-10 w-full sm:w-48">
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="tous">Tous les types</SelectItem>
                                    {TYPES_DEMANDE.map((option) => (
                                        <SelectItem key={option.value} value={option.value}>
                                            {option.label}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                            {criteres && (
                                <>
                                    {/* Sexe : nombre de demandes de chaque sexe selon les autres filtres. */}
                                    <Select value={filters.sexe || 'tous'} onValueChange={(valeur) => appliquer({ ...filtresCourants, sexe: valeur === 'tous' ? '' : valeur })}>
                                        <SelectTrigger aria-label="Filtrer par sexe" className="h-10 w-full sm:w-48">
                                            <SelectValue />
                                        </SelectTrigger>
                                        <SelectContent>
                                            <SelectItem value="tous">Tous les sexes ({nombre(criteres.sexes.reduce((total, option) => total + option.nombre, 0))})</SelectItem>
                                            {criteres.sexes.map((option) => (
                                                <SelectItem key={option.value} value={option.value}>
                                                    {option.label} ({nombre(option.nombre)})
                                                </SelectItem>
                                            ))}
                                        </SelectContent>
                                    </Select>
                                    <Select disabled={criteres.filieres.length === 0} value={filters.filiere || 'toutes'} onValueChange={(valeur) => appliquer({ ...filtresCourants, filiere: valeur === 'toutes' ? '' : valeur })}>
                                        <SelectTrigger aria-label="Filtrer par filière" className="h-10 w-full sm:w-52">
                                            <SelectValue />
                                        </SelectTrigger>
                                        <SelectContent>
                                            <SelectItem value="toutes">Toutes les filières</SelectItem>
                                            {criteres.filieres.map((option) => (
                                                <SelectItem key={option.value} value={option.value}>
                                                    {option.label}
                                                </SelectItem>
                                            ))}
                                        </SelectContent>
                                    </Select>
                                    <Select disabled={criteres.niveaux.length === 0} value={filters.niveau || 'tous'} onValueChange={(valeur) => appliquer({ ...filtresCourants, niveau: valeur === 'tous' ? '' : valeur })}>
                                        <SelectTrigger aria-label="Filtrer par niveau" className="h-10 w-full sm:w-44">
                                            <SelectValue />
                                        </SelectTrigger>
                                        <SelectContent>
                                            <SelectItem value="tous">Tous les niveaux</SelectItem>
                                            {criteres.niveaux.map((option) => (
                                                <SelectItem key={option.value} value={option.value}>
                                                    {option.label}
                                                </SelectItem>
                                            ))}
                                        </SelectContent>
                                    </Select>
                                </>
                            )}
                            {filtre && (
                                <Button
                                    variant="ghost"
                                    size="sm"
                                    className="h-10"
                                    onClick={() => {
                                        setRecherche('');
                                        appliquer({ q: '', etat_dossier: '' });
                                    }}
                                >
                                    <X className="size-4" aria-hidden />
                                    Réinitialiser
                                </Button>
                            )}
                            {derogation && (
                                <div className="flex flex-col gap-2 sm:ml-auto sm:flex-row">
                                    {derogation.urls.lien && (
                                        <Button variant="outline" size="sm" className="h-10" onClick={() => setLiensOuverts(true)}>
                                            <Link2 className="size-4" aria-hidden /> Liens générés ({nombre(derogation.liens.filter((lien) => lien.statut === 'en_attente').length)})
                                        </Button>
                                    )}
                                    <Button size="sm" className="h-10" onClick={() => setDerogationOuverte(true)}>
                                        <FilePlus2 className="size-4" aria-hidden /> Demande par dérogation
                                    </Button>
                                </div>
                            )}
                            {urls.leverRefus && selection.length > 0 && (
                                <Button size="sm" className={cn('h-10', !derogation && 'sm:ml-auto')} onClick={() => setALever('selection')}>
                                    <CircleCheck className="size-4" aria-hidden /> Rendre éligible la sélection ({nombre(selection.length)})
                                </Button>
                            )}
                        </div>
                    }
                    emptyMessage={
                        <span className="flex flex-col items-center gap-2">
                            <FolderOpen {...ICON} aria-hidden />
                            {filtre ? 'Aucune demande ne correspond à ces critères.' : 'Aucun dossier trouvé pour ce filtre.'}
                        </span>
                    }
                />
                )}
                </div>
            </section>

            {derogation && (
                <>
                    <DemandeDerogationDialog contexte={derogation} ouvert={derogationOuverte} onClose={() => setDerogationOuverte(false)} />
                    <LiensDerogationDialog liens={derogation.liens} ouvert={liensOuverts} onClose={() => setLiensOuverts(false)} />
                </>
            )}

            {aValider && classement?.validationGroupee && (
                <PvCommissionDialog validation={classement.validationGroupee} onClose={() => setAValider(false)} />
            )}

            {classement?.approbation && (
                <ConfirmDialog
                    open={aApprouver}
                    onOpenChange={(ouvert) => !ouvert && setAApprouver(false)}
                    title={classement.approbation.attente > 0 ? 'Approuver les demandes validées et la file d’attente ?' : 'Approuver les demandes validées ?'}
                    description={
                        <>
                            {`${[
                                classement.approbation.validees > 0 &&
                                    (classement.approbation.validees > 1 ? `${nombre(classement.approbation.validees)} demandes validées` : '1 demande validée'),
                                classement.approbation.attente > 0 &&
                                    (classement.approbation.attente > 1
                                        ? `${nombre(classement.approbation.attente)} demandes de la file d’attente`
                                        : '1 demande de la file d’attente'),
                            ]
                                .filter(Boolean)
                                .join(' et ')} ${classement.volet === 'readmission' ? 'de réadmission' : classement.volet === 'admission' ? 'd’admission' : '(admissions et réadmissions)'}${classement.campagne ? ` de la campagne ${classement.campagne}` : ''} ${
                                classement.approbation.validees + classement.approbation.attente > 1 ? 'seront approuvées et passeront' : 'sera approuvée et passera'
                            } dans les listes définitives (classées dans leur onglet).${
                                classement.approbation.attente > 0
                                    ? ' Les dossiers de la file d’attente passent en « Recevable ».'
                                    : ''
                            }`}
                            {erreurApprobation && (
                                <p role="alert" className="mt-2 text-xs font-medium text-red-600">
                                    {erreurApprobation}
                                </p>
                            )}
                        </>
                    }
                    confirmLabel="Approuver la liste"
                    confirmIcon={<ListChecks className="size-4" aria-hidden />}
                    processing={approbation}
                    onConfirm={approuver}
                />
            )}

            {classement?.publication?.url && (
                <ConfirmDialog
                    open={aPublier}
                    onOpenChange={(ouvert) => !ouvert && setAPublier(false)}
                    title={
                        classement.publication.attente === 0
                            ? 'Publier la liste des demandes validées ?'
                            : classement.publication.validees === 0
                              ? 'Publier la file d’attente ?'
                              : 'Publier les listes définitives ?'
                    }
                    description={
                        erreurPublication && (
                            <p role="alert" className="text-xs font-medium text-red-600">
                                {erreurPublication}
                            </p>
                        )
                    }
                    confirmLabel={classement.publication.cloture ? 'Terminer et publier' : 'Publier'}
                    confirmIcon={<Send className="size-4" aria-hidden />}
                    processing={publication}
                    onConfirm={publier}
                >
                    {classement.publication.cloture && (
                        // Campagne encore en cours : la publication la termine (close à l'instant, juste avant la publication), avec un motif.
                        <div className="space-y-3">
                            <p role="status" className="flex items-start gap-2 rounded-brand border border-amber-200 bg-amber-50 px-3.5 py-3 text-sm text-amber-900">
                                <CalendarClock className="mt-0.5 size-4 shrink-0" aria-hidden />
                                <span>
                                    La campagne est encore en cours : sa clôture est prévue le {dateFr(classement.publication.cloture)}. Pour publier maintenant, elle sera close à
                                    l’instant, juste avant la publication : plus aucune demande ne sera acceptée.
                                </span>
                            </p>
                            <Field id="terminaison-motif" label="Motif de la terminaison" required error={erreurTerminaison ?? undefined} hint="5 à 1 000 caractères.">
                                <Textarea
                                    id="terminaison-motif"
                                    rows={3}
                                    maxLength={1000}
                                    invalid={!!erreurTerminaison}
                                    value={motifTerminaison}
                                    onChange={(event) => {
                                        setMotifTerminaison(event.target.value);
                                        setErreurTerminaison(null);
                                    }}
                                />
                            </Field>
                        </div>
                    )}
                </ConfirmDialog>
            )}

            <ConfirmDialog
                open={aLever !== null}
                onOpenChange={(open) => {
                    if (open) return;
                    setALever(null);
                    setErreurLevee(null);
                }}
                title={aLever === 'selection' ? 'Rendre éligibles les dossiers sélectionnés ?' : 'Rendre ce dossier éligible ?'}
                description={
                    aLever === 'selection'
                        ? `${nombre(selection.length)} dossier(s) refusé(s) automatiquement (score insuffisant) passeront en « Recevable » ; chaque étudiant devra confirmer son intérêt.`
                        : `Le refus automatique de ${aLever?.name ?? ''} sera levé : le dossier passe en « Recevable » et l’étudiant devra confirmer son intérêt.`
                }
                confirmLabel="Rendre éligible"
                confirmIcon={<CircleCheck className="size-4" aria-hidden />}
                processing={levee}
                onConfirm={leverRefus}
            >
                <Field id="levee-motif" label="Motif de la dérogation" required error={erreurLevee ?? undefined} hint="2 000 caractères maximum.">
                    <Textarea
                        id="levee-motif"
                        rows={3}
                        maxLength={2000}
                        invalid={!!erreurLevee}
                        value={motifLevee}
                        onChange={(event) => {
                            setMotifLevee(event.target.value);
                            setErreurLevee(null);
                        }}
                    />
                </Field>
            </ConfirmDialog>
        </AdminLayout>
    );
}

function Element({ icone, children }: { icone: ReactNode; children: ReactNode }) {
    return (
        <span className="inline-flex items-center gap-1.5 text-muted">
            {icone}
            {children}
        </span>
    );
}
