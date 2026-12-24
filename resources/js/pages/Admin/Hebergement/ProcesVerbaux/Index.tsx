import { router } from '@inertiajs/react';
import { BookOpen, CalendarRange, ChevronDown, Download, FileSpreadsheet, FileText, GraduationCap, History, ListFilter, Search, Trash2, X } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { DataTable, type DataTableColumn } from '@/components/data-table/data-table';
import { RowAction, RowActions } from '@/components/data-table/row-action';
import { ChoixFiltre, FiltresListe } from '@/components/data-table/tiroir-filtres';
import { ConfirmDialog } from '@/components/feedback/confirm-dialog';
import { AdminLayout } from '@/components/layout/admin-layout';
import { ICON } from '@/components/layout/app-sidebar';
import { RapportImportDialog, type RapportImport } from '@/components/parametrage-hebergement/import-referentiel';
import { ImportProcesVerbalDialog, type CampagneOption } from '@/components/proces-verbaux/import-dialog';
import { LienPdf } from '@/components/pdf/lien-pdf';
import { Button } from '@/components/ui/button';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { Input } from '@/components/ui/input';
import { KpiFilters } from '@/components/ui/kpi-filters';
import { PageHeader } from '@/components/ui/page-header';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { dateFr, nombre } from '@/lib/text';
import type { Paginated } from '@/types/global';

type Ligne = {
    id: string;
    matricule: string;
    /** « Homme » ou « Femme » ; null pour les listes importées avant l'ajout de la colonne. */
    civilite: string | null;
    nom: string;
    prenoms: string;
    filiere: string;
    niveau: string;
    rang: number | null;
    moyenne: number;
    pourcentage_ue: number;
    /** Sur 60 ; null pour les listes importées avant l'ajout de la colonne. */
    credits_valides: number | null;
    annee: string;
    /** Titre de la liste importée d'origine. */
    liste: string | null;
    /** Null sans le droit de suppression. */
    url_supprimer: string | null;
};

type ListeImportee = {
    id: string;
    titre: string;
    /** Libellés des campagnes de la liste (une ou plusieurs). */
    campagnes: string[];
    fichier: string | null;
    lignes: number;
    importe_par: string | null;
    importe_le: string | null;
    /** Lignes de cette liste dans la liste globale. */
    url_lignes: string;
    /** Null sans le droit de suppression. */
    url_retirer: string | null;
};

type Vue = 'liste' | 'historique';

/** `campagne` : identifiant ou `toutes` ; `liste` vide = toutes les listes importées. */
type Filtres = { vue: Vue; campagne: string; liste: string; filiere: string; niveau: string; q: string };

type Props = {
    /** Liste globale des étudiants (vue « Étudiants » seulement). */
    lignes: Paginated<Ligne> | null;
    /** Listes importées (vue « Listes importées » seulement). */
    historique: Paginated<ListeImportee> | null;
    /** Téléchargement de la liste globale filtrée (vue « Étudiants ») ; null sans le droit. */
    exports: { excel: string; pdf: string } | null;
    compteurs: { lignes: number; listes: number };
    filters: Filtres;
    options: { campagnes: CampagneOption[]; listes: { id: string; titre: string }[]; filieres: string[]; niveaux: string[] };
    import: RapportImport;
    /** Actions nulles sans le droit correspondant. */
    urls: { index: string; import: string | null; modele: string | null };
};

const TOUTES = 'toutes';

const decimal = (valeur: number | null) => (valeur === null ? '—' : nombre(valeur, 2));

/**
 * Procès-verbaux de délibération (docs/notes/proces-verbaux.md) : chaque import est une liste (titre, campagne) ; toutes les
 * listes forment la liste globale ; l'historique permet de retirer une liste importée avec ses lignes.
 */
export default function ProcesVerbauxIndex({ lignes, historique, exports, compteurs, filters, options, import: rapport, urls }: Props) {
    const [recherche, setRecherche] = useState(filters.q);
    const [aSupprimer, setASupprimer] = useState<Ligne | null>(null);
    const [aRetirer, setARetirer] = useState<ListeImportee | null>(null);
    const [envoi, setEnvoi] = useState(false);
    const premierRendu = useRef(true);

    const filtrer = (valeurs: Partial<Filtres>) => {
        const suivants = { ...filters, q: recherche.trim(), ...valeurs };
        router.get(urls.index, Object.fromEntries(Object.entries(suivants).filter(([, valeur]) => valeur)), { preserveState: true, preserveScroll: true, replace: true });
    };
    /** Lien d'une vue : conserve la campagne, la vue « liste » étant celle par défaut. */
    const lienVue = (vue: Vue) => {
        const parametres = new URLSearchParams({ campagne: filters.campagne, ...(vue === 'historique' ? { vue } : {}) });
        return `${urls.index}?${parametres.toString()}`;
    };
    const filtreActif = Boolean(filters.liste || filters.filiere || filters.niveau || filters.q);
    /** Filtres du tiroir en cours ; la campagne compte dès qu'elle restreint la liste. */
    const nombreFiltres = [filters.campagne !== TOUTES, filters.liste, filters.filiere, filters.niveau].filter(Boolean).length;
    const choisirCampagne = (campagne: string) => filtrer({ campagne, liste: '', filiere: '', niveau: '' });
    const enOptions = (valeurs: string[]) => valeurs.map((valeur) => ({ id: valeur, name: valeur }));

    // Recherche lancée 350 ms après la dernière frappe.
    useEffect(() => {
        if (premierRendu.current) {
            premierRendu.current = false;
            return;
        }
        if (recherche.trim() === filters.q) return;
        const minuteur = window.setTimeout(() => filtrer({}), 350);
        return () => window.clearTimeout(minuteur);
    }, [recherche]);

    const supprimer = (url: string | null, fermer: () => void) => {
        if (!url) return;
        router.delete(url, {
            preserveScroll: true,
            onStart: () => setEnvoi(true),
            onFinish: () => {
                setEnvoi(false);
                fermer();
            },
        });
    };

    const colonnes: DataTableColumn<Ligne>[] = [
        { key: 'matricule', header: 'Matricule', cell: (l) => <span className="whitespace-nowrap text-gray-900">{l.matricule}</span> },
        { key: 'civilite', header: 'Civilité', cell: (l) => l.civilite ?? <span className="text-gray-400">—</span> },
        { key: 'nom', header: 'Nom', cell: (l) => <span className="font-medium whitespace-nowrap text-gray-900">{l.nom}</span> },
        { key: 'prenoms', header: 'Prénoms', cell: (l) => <span className="text-gray-900">{l.prenoms}</span> },
        { key: 'filiere', header: 'Filière', cell: (l) => <span className="min-w-32">{l.filiere}</span> },
        { key: 'niveau', header: 'Niveau', cell: (l) => <span className="whitespace-nowrap">{l.niveau}</span> },
        { key: 'rang', header: 'Rang', className: 'text-right tabular-nums', cell: (l) => (l.rang === null ? <span className="text-gray-400">—</span> : nombre(l.rang)) },
        { key: 'moyenne', header: 'Moyenne', className: 'text-right tabular-nums', cell: (l) => decimal(l.moyenne) },
        { key: 'ue', header: '% d’UE validées', className: 'text-right tabular-nums whitespace-nowrap', cell: (l) => `${decimal(l.pourcentage_ue)} %` },
        {
            key: 'credits',
            header: 'Crédits validés',
            className: 'text-right tabular-nums whitespace-nowrap',
            cell: (l) => (l.credits_valides === null ? <span className="text-gray-400">—</span> : `${nombre(l.credits_valides)}/60`),
        },
        {
            key: 'actions',
            header: <span className="sr-only">Actions</span>,
            className: 'text-right',
            cell: (l) =>
                l.url_supprimer && (
                    <RowActions>
                        <RowAction label="Supprimer la ligne" icon={Trash2} tone="danger" onClick={() => setASupprimer(l)} />
                    </RowActions>
                ),
        },
    ];

    const colonnesHistorique: DataTableColumn<ListeImportee>[] = [
        {
            key: 'titre',
            header: 'Liste',
            cell: (i) => (
                <div className="min-w-48">
                    <p className="font-medium text-gray-900">{i.titre}</p>
                    {i.fichier && <p className="text-xs text-muted">{i.fichier}</p>}
                </div>
            ),
        },
        {
            key: 'campagnes',
            header: 'Campagnes',
            cell: (i) => (
                <ul className="space-y-0.5">
                    {i.campagnes.map((campagne) => (
                        <li key={campagne} className="whitespace-nowrap">
                            {campagne}
                        </li>
                    ))}
                </ul>
            ),
        },
        { key: 'lignes', header: 'Étudiants', className: 'text-right tabular-nums', cell: (i) => nombre(i.lignes) },
        {
            key: 'import',
            header: 'Importée le',
            cell: (i) => (
                <div className="whitespace-nowrap">
                    <p>{[dateFr(i.importe_le), i.importe_le?.slice(11, 16)].filter(Boolean).join(' à ')}</p>
                    {i.importe_par && <p className="text-xs text-muted">par {i.importe_par}</p>}
                </div>
            ),
        },
        {
            key: 'actions',
            header: <span className="sr-only">Actions</span>,
            className: 'text-right',
            cell: (i) => (
                <RowActions>
                    <RowAction label="Voir les lignes dans la liste globale" icon={ListFilter} tone="view" onClick={() => router.visit(i.url_lignes)} />
                    {i.url_retirer && <RowAction label="Retirer la liste" icon={Trash2} tone="danger" onClick={() => setARetirer(i)} />}
                </RowActions>
            ),
        },
    ];

    const filtreCampagne = (
        <Select value={filters.campagne} onValueChange={choisirCampagne}>
            <SelectTrigger className="h-10" aria-label="Campagne">
                <SelectValue />
            </SelectTrigger>
            <SelectContent>
                <SelectItem value={TOUTES}>Toutes les campagnes</SelectItem>
                {options.campagnes.map((campagne) => (
                    <SelectItem key={campagne.id} value={campagne.id}>
                        {campagne.libelle}
                    </SelectItem>
                ))}
            </SelectContent>
        </Select>
    );

    return (
        <AdminLayout title="Procès-verbaux">
            <PageHeader
                title="Procès-verbaux"
                aside={
                    urls.import && (
                        <>
                            <ImportProcesVerbalDialog url={urls.import} modele={urls.modele} campagnes={options.campagnes} campagneParDefaut={filters.campagne} />
                            {/* `key` : un nouvel import rouvre le rapport même si le précédent a été fermé. */}
                            <RapportImportDialog key={JSON.stringify(rapport)} rapport={rapport} />
                        </>
                    )
                }
            />

            {/* Les deux indicateurs servent de sélecteur de vue (étudiants / listes importées). */}
            <KpiFilters
                label="Procès-verbaux"
                className="mb-4"
                active={filters.vue}
                items={[
                    { key: 'liste', label: 'Étudiants', value: nombre(compteurs.lignes), tone: 'green', href: lienVue('liste') },
                    { key: 'historique', label: 'Listes importées', value: nombre(compteurs.listes), tone: 'blue', href: lienVue('historique') },
                ]}
            />

            <div id="pv-contenu">
                {lignes && (
                    <DataTable
                        columns={colonnes}
                        data={lignes}
                        rowKey={(l) => l.id}
                        visibleRows={10}
                        toolbar={
                            <>
                                <div className="w-full sm:max-w-72">
                                    <Input
                                        type="search"
                                        aria-label="Rechercher un étudiant"
                                        placeholder="Matricule, nom ou prénoms"
                                        icon={<Search />}
                                        value={recherche}
                                        onChange={(event) => setRecherche(event.target.value)}
                                        className="h-10"
                                    />
                                </div>
                                <FiltresListe
                                    sujet="Liste des étudiants"
                                    actifs={nombreFiltres}
                                    onEffacer={() => choisirCampagne(TOUTES)}
                                    voir={`Voir ${nombre(lignes.total)} étudiant${lignes.total > 1 ? 's' : ''}`}
                                >
                                    <ChoixFiltre
                                        id="filtre-campagne"
                                        valeur={filters.campagne === TOUTES ? '' : filters.campagne}
                                        onChange={(valeur) => choisirCampagne(valeur || TOUTES)}
                                        label="Campagne"
                                        tous="Toutes les campagnes"
                                        options={options.campagnes.map((campagne) => ({ id: campagne.id, name: campagne.libelle }))}
                                        icone={CalendarRange}
                                    />
                                    <ChoixFiltre
                                        id="filtre-liste"
                                        valeur={filters.liste}
                                        onChange={(liste) => filtrer({ liste, filiere: '', niveau: '' })}
                                        label="Liste importée"
                                        tous="Toutes les listes"
                                        options={options.listes.map((liste) => ({ id: liste.id, name: liste.titre }))}
                                        icone={FileSpreadsheet}
                                    />
                                    <ChoixFiltre
                                        id="filtre-filiere"
                                        valeur={filters.filiere}
                                        onChange={(filiere) => filtrer({ filiere })}
                                        label="Filière"
                                        tous="Toutes les filières"
                                        options={enOptions(options.filieres)}
                                        icone={BookOpen}
                                    />
                                    <ChoixFiltre
                                        id="filtre-niveau"
                                        valeur={filters.niveau}
                                        onChange={(niveau) => filtrer({ niveau })}
                                        label="Niveau"
                                        tous="Tous les niveaux"
                                        options={enOptions(options.niveaux)}
                                        icone={GraduationCap}
                                    />
                                </FiltresListe>
                                {filtreActif && (
                                    <Button
                                        variant="ghost"
                                        size="sm"
                                        className="h-10"
                                        onClick={() => {
                                            setRecherche('');
                                            filtrer({ liste: '', filiere: '', niveau: '', q: '' });
                                        }}
                                    >
                                        <X className="size-4" aria-hidden /> Réinitialiser
                                    </Button>
                                )}
                                {exports && (
                                    <DropdownMenu modal={false}>
                                        <DropdownMenuTrigger asChild>
                                            <Button variant="secondary" size="sm" className="h-10 shrink-0 px-4 sm:ml-auto" disabled={lignes.total === 0}>
                                                <Download {...ICON} aria-hidden /> Exporter <ChevronDown {...ICON} aria-hidden />
                                            </Button>
                                        </DropdownMenuTrigger>
                                        <DropdownMenuContent align="end" className="w-48">
                                            <DropdownMenuItem asChild className="cursor-pointer">
                                                <a href={exports.excel}>
                                                    <FileSpreadsheet {...ICON} aria-hidden /> Excel
                                                </a>
                                            </DropdownMenuItem>
                                            <DropdownMenuItem asChild className="cursor-pointer">
                                                <LienPdf href={exports.pdf} titre="Procès-verbaux de délibération">
                                                    <FileText {...ICON} aria-hidden /> PDF
                                                </LienPdf>
                                            </DropdownMenuItem>
                                        </DropdownMenuContent>
                                    </DropdownMenu>
                                )}
                            </>
                        }
                        emptyMessage={
                            <span className="flex flex-col items-center gap-2">
                                <FileSpreadsheet {...ICON} aria-hidden />
                                {filtreActif ? 'Aucun étudiant ne correspond à ces filtres.' : 'Aucune liste importée : téléchargez le modèle puis importez une liste.'}
                            </span>
                        }
                    />
                )}
                {historique && (
                    <DataTable
                        columns={colonnesHistorique}
                        data={historique}
                        rowKey={(i) => i.id}
                        toolbar={
                            <>
                                <div className="w-full sm:max-w-72">
                                    <Input
                                        type="search"
                                        aria-label="Rechercher une liste importée"
                                        placeholder="Titre, fichier ou auteur"
                                        icon={<Search />}
                                        value={recherche}
                                        onChange={(event) => setRecherche(event.target.value)}
                                        className="h-10"
                                    />
                                </div>
                                <div className="w-full sm:max-w-xs">{filtreCampagne}</div>
                                {filters.q && (
                                    <Button
                                        variant="ghost"
                                        size="sm"
                                        className="h-10"
                                        onClick={() => {
                                            setRecherche('');
                                            filtrer({ q: '' });
                                        }}
                                    >
                                        <X className="size-4" aria-hidden /> Réinitialiser
                                    </Button>
                                )}
                            </>
                        }
                        emptyMessage={
                            <span className="flex flex-col items-center gap-2">
                                <History {...ICON} aria-hidden />
                                {filters.q ? 'Aucune liste importée ne correspond à cette recherche.' : 'Aucune liste importée pour cette campagne.'}
                            </span>
                        }
                    />
                )}
            </div>

            <ConfirmDialog
                open={aSupprimer !== null}
                onOpenChange={(ouvert) => !ouvert && setASupprimer(null)}
                title="Supprimer cette ligne ?"
                description={aSupprimer && `${aSupprimer.nom} ${aSupprimer.prenoms} (${aSupprimer.matricule}) sera retiré de la liste « ${aSupprimer.liste ?? ''} ».`}
                confirmLabel="Supprimer"
                confirmIcon={<Trash2 {...ICON} aria-hidden />}
                danger
                onConfirm={() => supprimer(aSupprimer?.url_supprimer ?? null, () => setASupprimer(null))}
                processing={envoi}
            />
            <ConfirmDialog
                open={aRetirer !== null}
                onOpenChange={(ouvert) => !ouvert && setARetirer(null)}
                title="Retirer cette liste importée ?"
                description={aRetirer && `La liste « ${aRetirer.titre} » (${aRetirer.campagnes.join(', ')}) et ses ${nombre(aRetirer.lignes)} étudiant(s) seront retirés de la liste globale. Vous pourrez la réimporter.`}
                confirmLabel="Retirer la liste"
                confirmIcon={<Trash2 {...ICON} aria-hidden />}
                danger
                onConfirm={() => supprimer(aRetirer?.url_retirer ?? null, () => setARetirer(null))}
                processing={envoi}
            />
        </AdminLayout>
    );
}
