import { Link, router } from '@inertiajs/react';
import { BedDouble, BookOpen, Building, Building2, Eye, FileText, GraduationCap, Search, UserPlus, Users, Wallet, X } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { DataTable, type DataTableColumn } from '@/components/data-table/data-table';
import { MenuExport, type ExportsListe } from '@/components/data-table/menu-export';
import { RowAction, RowActions } from '@/components/data-table/row-action';
import { ChoixFiltre, FiltresListe, type OptionFiltre } from '@/components/data-table/tiroir-filtres';
import { AdminLayout } from '@/components/layout/admin-layout';
import { ICON } from '@/components/layout/app-sidebar';
import { fcfa } from '@/components/paiements/shared';
import { Badge } from '@/components/ui/badge';
import { Button, buttonVariants } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { PageHeader } from '@/components/ui/page-header';
import { StatCard } from '@/components/ui/stat-card';
import { colonnesNomPrenoms } from '@/components/etudiant/colonnes-nom';
import { dateFr, nombre } from '@/lib/text';
import { cn } from '@/lib/utils';
import type { Paginated } from '@/types/global';

type Filtre = 'admis_a_loger' | 'residents';

type Resident = {
    id: string;
    name: string;
    nom: string;
    prenoms: string;
    numero_demande: string | null;
    date: string | null;
    personnel: { telephone: string | null; date_naissance: string | null } | null;
    /** Résidents logés seulement, comme le contrat. */
    demandes: number | null;
    chambre: { numero: string | null; lit: number | null; lieu: string | null } | null;
    /** Admis à loger seulement : paiements exigés avant l'attribution de la chambre. */
    paiement: { readmission: boolean; types: PaiementExige[] } | null;
    urls: { dossier: string | null; attribuer: string | null; contrat: string | null };
};

/** Caution (nouvelle admission) ou avance ; montants `null` sans le droit de consulter les paiements. */
type PaiementExige = { type: 'caution' | 'avance'; statut: 'paye' | 'partiel' | 'non_paye'; verse: number | null; exige: number | null };

const LIBELLES_EXIGES: Record<PaiementExige['type'], string> = { caution: 'Caution', avance: 'Avance' };

const STATUTS_EXIGES: Record<PaiementExige['statut'], { label: string; variant: 'success' | 'warning' | 'danger' }> = {
    paye: { label: 'Payée', variant: 'success' },
    partiel: { label: 'Partielle', variant: 'warning' },
    non_paye: { label: 'Non payée', variant: 'danger' },
};

const CLES_FILTRES = ['cite', 'batiment', 'genre', 'filiere', 'niveau', 'paiement'] as const;
type CleFiltre = (typeof CLES_FILTRES)[number];
type Filtres = { q: string; campagne: string } & Record<CleFiltre, string>;

const SANS_FILTRE: Record<CleFiltre, string> = { cite: '', batiment: '', genre: '', filiere: '', niveau: '', paiement: '' };

type Props = {
    residents: Paginated<Resident>;
    stats: { residents: number; admis_a_loger: number };
    etat: Filtre;
    /** `campagne` : campagne affichée (`toutes` : aucun filtre). */
    filters: Filtres;
    /** Valeurs présentes dans la liste ; bâtiments de la cité choisie (ou de l'unique cité). */
    choixFiltres: { cites: OptionFiltre[]; batiments: OptionFiltre[]; genres: OptionFiltre[]; filieres: OptionFiltre[]; niveaux: OptionFiltre[]; /** Admis à loger seulement. */ paiements: OptionFiltre[] };
    /** Liste filtrée à télécharger ; `null` sans le droit. */
    exports: ExportsListe | null;
    colonnes: { personnel: boolean; historique: boolean };
    /** Campagne affichée (par défaut la campagne active ; `null` : toutes les campagnes). */
    campagneActive: { id: string; annee: string } | null;
    urls: { admissionDirecte: string | null; filtres: Record<Filtre, string> | null };
};

const TITRES: Record<Filtre, string> = {
    admis_a_loger: 'Admis à loger (liste définitive publiée)',
    residents: 'Résidents logés',
};

/** Résidents et contrats (remplace `resident_contrat/index.blade.php`). */
export default function ResidentsIndex({ residents, stats, etat, filters, choixFiltres, exports, colonnes, campagneActive, urls }: Props) {
    const [recherche, setRecherche] = useState(filters.q);
    const premierRendu = useRef(true);
    // Rechargement de la liste en cours (indicateur, recherche) : le tableau s'estompe le temps de la réponse.
    const [chargement, setChargement] = useState(false);
    const suiviChargement = { onStart: () => setChargement(true), onFinish: () => setChargement(false) };

    // Rechargement de la liste (retour en page 1) avec la recherche et les filtres ; la campagne affichée est gardée.
    const appliquer = (valeurs: Partial<Filtres>) => {
        const suivants = { ...filters, q: recherche.trim(), ...valeurs };
        const parametres = Object.fromEntries(Object.entries(suivants).filter(([, valeur]) => valeur !== ''));
        router.get(window.location.pathname, parametres, { preserveState: true, preserveScroll: true, replace: true, ...suiviChargement });
    };
    // Changer de cité remet le bâtiment à « Tous » (la liste des bâtiments suit la cité).
    const choisir = (cle: CleFiltre) => (valeur: string) => appliquer({ [cle]: valeur, ...(cle === 'cite' ? { batiment: '' } : {}) });
    const nombreFiltres = CLES_FILTRES.filter((cle) => filters[cle] !== '').length;
    const filtreActif = nombreFiltres > 0 || filters.q !== '';

    // Clic sur un indicateur : la liste n'affiche plus que ses étudiants.
    const indicateurs: { key: Filtre; label: string; value: number; tone: 'green' | 'blue'; extra: string }[] = [
        { key: 'residents', label: 'Résidents', value: stats.residents, tone: 'green', extra: 'Déjà logés' },
        { key: 'admis_a_loger', label: 'Admis à loger', value: stats.admis_a_loger, tone: 'blue', extra: campagneActive ? `Campagne ${campagneActive.annee}` : 'Toutes campagnes' },
    ];

    // Recherche côté serveur, 350 ms après la dernière frappe.
    useEffect(() => {
        if (premierRendu.current) {
            premierRendu.current = false;
            return;
        }
        if (recherche.trim() === filters.q) return;
        const minuteur = window.setTimeout(() => appliquer({}), 350);
        return () => window.clearTimeout(minuteur);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [recherche]);

    const vide = (valeur: string | null | undefined) => valeur || <span className="text-muted">—</span>;
    // Chambre, demandes et contrat : résidents logés ; date de naissance : admis à loger.
    const vueResidents = etat === 'residents';

    const colonnesTableau: DataTableColumn<Resident>[] = [
        { key: 'num', header: '#', headClassName: 'w-12', className: 'text-muted tabular-nums', cell: (r) => (residents.from ?? 1) + residents.data.indexOf(r) },
        ...colonnesNomPrenoms<Resident>((r) => r, { avatar: true, sous: (r) => r.numero_demande && `Demande #${r.numero_demande}` }),
        {
            key: 'date',
            header: 'Date de demande',
            className: 'whitespace-nowrap',
            cell: (r) => (
                <>
                    {dateFr(r.date)}
                    <p className="text-xs text-muted">{r.date?.slice(11, 16)}</p>
                </>
            ),
        },
        ...(colonnes.personnel
            ? ([
                  { key: 'telephone', header: 'Téléphone', className: 'whitespace-nowrap', cell: (r) => vide(r.personnel?.telephone) },
              ] satisfies DataTableColumn<Resident>[])
            : []),
        ...(colonnes.personnel && !vueResidents
            ? ([
                  { key: 'naissance', header: 'Date de naissance', className: 'whitespace-nowrap', cell: (r) => dateFr(r.personnel?.date_naissance) },
              ] satisfies DataTableColumn<Resident>[])
            : []),
        ...(colonnes.historique && vueResidents
            ? ([{ key: 'demandes', header: 'Demandes', className: 'text-center tabular-nums', headClassName: 'text-center', cell: (r) => nombre(r.demandes) }] satisfies DataTableColumn<Resident>[])
            : []),
        ...(vueResidents
            ? ([
                  {
                      key: 'chambre',
                      header: 'Chambre',
                      cell: (r) =>
                          r.chambre ? (
                              <div className="min-w-28">
                                  <span className="inline-flex items-center gap-1.5 rounded-brand bg-soft px-2.5 py-0.5 text-xs font-medium text-primary">
                                      <BedDouble className="size-3.5" aria-hidden /> {r.chambre.numero ?? 'N/A'}
                                      {r.chambre.lit != null && <span className="whitespace-nowrap">· Lit {r.chambre.lit}</span>}
                                  </span>
                                  {r.chambre.lieu && <p className="mt-1 text-xs text-muted">{r.chambre.lieu}</p>}
                              </div>
                          ) : (
                              <span className="inline-flex rounded-brand bg-surface px-2.5 py-0.5 text-xs font-medium text-muted ring-1 ring-gray-200">Sans chambre</span>
                          ),
                  },
              ] satisfies DataTableColumn<Resident>[])
            : []),
        ...(!vueResidents
            ? ([
                  {
                      key: 'paiement',
                      header: 'Caution / Avance',
                      cell: (r) => (r.paiement ? <StatutPaiement paiement={r.paiement} /> : vide(null)),
                  },
              ] satisfies DataTableColumn<Resident>[])
            : []),
        {
            key: 'actions',
            header: <span className="sr-only">Actions</span>,
            className: 'text-right',
            cell: (r) => (
                <RowActions>
                    {r.urls.attribuer && <RowAction label="Attribuer une chambre" icon={BedDouble} href={r.urls.attribuer} tone="success" />}
                    {r.urls.contrat && <RowAction label="Consulter le contrat (PDF)" icon={FileText} href={r.urls.contrat} apercuPdf="Contrat de logement" />}
                    {r.urls.dossier && <RowAction label="Voir le dossier" icon={Eye} href={r.urls.dossier} tone="view" />}
                </RowActions>
            ),
        },
    ];

    return (
        <AdminLayout title="Résidents & contrats">
            <PageHeader
                title="Résidents & contrats"
                aside={
                    urls.admissionDirecte && (
                        <Link href={urls.admissionDirecte} className={cn(buttonVariants({ size: 'sm' }), 'h-9 px-4')}>
                            <UserPlus {...ICON} aria-hidden /> Enregistrer un étudiant déjà logé
                        </Link>
                    )
                }
            />

            <nav aria-label="Filtrer les étudiants" className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                {indicateurs.map((indicateur) => {
                    const href = urls.filtres?.[indicateur.key];
                    return (
                        <StatCard
                            key={indicateur.key}
                            label={indicateur.label}
                            value={nombre(indicateur.value)}
                            tone={indicateur.tone}
                            extra={indicateur.extra}
                            {...(href ? { selected: etat === indicateur.key, onClick: () => router.visit(href, { preserveScroll: true, ...suiviChargement }) } : {})}
                        />
                    );
                })}
            </nav>

            <section
                aria-busy={chargement}
                className={cn('lignes-en-fondu mt-6 [&_table]:transition-opacity [&_table]:duration-200', chargement && '[&_table]:opacity-50')}
            >
                <div className="mb-3 flex items-baseline justify-between gap-3">
                    <h2 className="text-base font-medium text-gray-900">{TITRES[etat]}</h2>
                    <span className="text-sm text-muted">{nombre(residents.total)} étudiant(s)</span>
                </div>
                <DataTable
                    columns={colonnesTableau}
                    data={residents}
                    rowKey={(r) => r.id}
                    toolbar={
                        <>
                            <div className="w-full sm:max-w-72">
                                <Input
                                    type="search"
                                    value={recherche}
                                    onChange={(event) => setRecherche(event.target.value)}
                                    placeholder={vueResidents ? 'Rechercher par nom, n° de demande ou chambre…' : 'Rechercher par nom ou n° de demande…'}
                                    aria-label="Rechercher un étudiant"
                                    icon={<Search />}
                                    className="h-10"
                                />
                            </div>
                            <FiltresListe
                                sujet={TITRES[etat]}
                                actifs={nombreFiltres}
                                onEffacer={() => appliquer(SANS_FILTRE)}
                                voir={`Voir ${nombre(residents.total)} étudiant${residents.total > 1 ? 's' : ''}`}
                            >
                                {vueResidents && (
                                    <ChoixFiltre id="filtre-cite" valeur={filters.cite} onChange={choisir('cite')} label="Cité" tous="Toutes les cités" options={choixFiltres.cites} icone={Building2} />
                                )}
                                {vueResidents && (
                                    <ChoixFiltre
                                        id="filtre-batiment"
                                        valeur={filters.batiment}
                                        onChange={choisir('batiment')}
                                        label="Bâtiment"
                                        tous={choixFiltres.batiments.length > 0 || choixFiltres.cites.length === 0 ? 'Tous les bâtiments' : 'Choisissez d’abord une cité'}
                                        options={choixFiltres.batiments}
                                        icone={Building}
                                        disabled={choixFiltres.batiments.length === 0}
                                    />
                                )}
                                {!vueResidents && (
                                    <ChoixFiltre
                                        id="filtre-paiement"
                                        valeur={filters.paiement}
                                        onChange={choisir('paiement')}
                                        label="Paiement (caution et avance)"
                                        tous="Tous les paiements"
                                        options={choixFiltres.paiements}
                                        icone={Wallet}
                                    />
                                )}
                                <ChoixFiltre id="filtre-genre" valeur={filters.genre} onChange={choisir('genre')} label="Sexe" tous="Hommes et femmes" options={choixFiltres.genres} icone={Users} />
                                <ChoixFiltre id="filtre-filiere" valeur={filters.filiere} onChange={choisir('filiere')} label="Filière" tous="Toutes les filières" options={choixFiltres.filieres} icone={BookOpen} />
                                <ChoixFiltre id="filtre-niveau" valeur={filters.niveau} onChange={choisir('niveau')} label="Niveau d’étude" tous="Tous les niveaux" options={choixFiltres.niveaux} icone={GraduationCap} />
                            </FiltresListe>
                            {filtreActif && (
                                <Button
                                    variant="ghost"
                                    size="sm"
                                    className="h-10"
                                    onClick={() => {
                                        setRecherche('');
                                        appliquer({ q: '', ...SANS_FILTRE });
                                    }}
                                >
                                    <X className="size-4" aria-hidden />
                                    Réinitialiser
                                </Button>
                            )}
                            {exports && (
                                <div className="sm:ml-auto">
                                    <MenuExport exports={exports} vide={residents.total === 0} />
                                </div>
                            )}
                        </>
                    }
                    emptyMessage={
                        <span className="flex flex-col items-center gap-2">
                            <Users {...ICON} aria-hidden />
                            {filtreActif ? 'Aucun étudiant ne correspond à ces critères.' : 'Aucun étudiant trouvé pour ce filtre.'}
                        </span>
                    }
                />
            </section>
        </AdminLayout>
    );
}

/** Statut des paiements exigés avant l'attribution : caution et avance (nouvelle admission), avance seule (réadmission). */
function StatutPaiement({ paiement }: { paiement: NonNullable<Resident['paiement']> }) {
    return (
        <div className="min-w-44 space-y-1">
            <p className="text-xs text-muted">{paiement.readmission ? 'Réadmission' : 'Nouvelle admission'}</p>
            {paiement.types.length === 0 && <p className="text-xs text-muted">Aucun paiement exigé</p>}
            {paiement.types.map((exige) => {
                const statut = STATUTS_EXIGES[exige.statut];
                return (
                    <div key={exige.type} className="flex flex-wrap items-center gap-x-2 gap-y-0.5">
                        <span className="w-14 text-sm">{LIBELLES_EXIGES[exige.type]}</span>
                        <Badge variant={statut.variant}>{statut.label}</Badge>
                        {exige.statut === 'partiel' && exige.verse !== null && exige.exige !== null && (
                            <span className="text-xs whitespace-nowrap text-muted tabular-nums">
                                {fcfa(exige.verse)} / {fcfa(exige.exige)}
                            </span>
                        )}
                    </div>
                );
            })}
        </div>
    );
}
