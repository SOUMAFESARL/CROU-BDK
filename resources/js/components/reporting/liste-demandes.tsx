import { Link, router } from '@inertiajs/react';
import { BookOpen, HandCoins, CalendarDays, ChevronLeft, ChevronRight, CircleDot, Droplet, GraduationCap, RotateCcw, Search, ShieldCheck, Users, X } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { DataTable, type DataTableColumn } from '@/components/data-table/data-table';
import { MenuExport, type ExportsListe } from '@/components/data-table/menu-export';
import { ChoixFiltre, FiltresListe, type OptionFiltre } from '@/components/data-table/tiroir-filtres';
import { EtatDossierBadge } from '@/components/dossier/etat-dossier-badge';
import { ICON } from '@/components/layout/app-sidebar';
import { DatesPeriode, datesParDefaut, type Dates } from '@/components/reporting/dates-periode';
import { nombre } from '@/components/reporting/report-charts';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { cn } from '@/lib/utils';
import type { Paginated } from '@/types/global';

/** Une demande de la liste (`AdmissionReportingService::lignes`). */
export type LigneDemande = {
    id: string;
    numero: string;
    etudiant: string;
    matricule: string;
    genre: string;
    volet: string;
    niveau: string;
    campagne: string;
    date: string;
    etat: string;
    etat_label: string;
    /** Dossier soumis classé (`AdmissionReportingService::SOUS_ETATS`) : recevable, irrecevable, en_attente, en_examen. */
    sous_etat: 'recevable' | 'irrecevable' | 'en_attente' | 'en_examen' | null;
    derogation: boolean;
    /** Dossier de l’étudiant, si l’agent peut l’ouvrir. */
    lien: string | null;
};

/** Valeurs des filtres (`AdmissionReportingService::filtresEtOptions`). */
type Filtres = {
    recherche: string;
    etat: string;
    volet: string;
    genre: string;
    niveau: string;
    filiere: string;
    groupe_sanguin: string;
    boursier: string;
    derogation: string;
    /** Période de dépôt : type (`today`, `week`, `month`, `quarter`, `year`, `campaign`, `custom`) et canevas précis (`custom` : `début_fin`). */
    depot: string;
    depot_repere: string;
    /** Bornes calculées par le serveur (jamais renvoyées). */
    depot_debut?: string;
    depot_fin?: string;
};

export type DemandesProps = {
    liste: Paginated<LigneDemande>;
    filtres: Filtres;
    options: {
        etats: OptionFiltre[];
        volets: OptionFiltre[];
        genres: OptionFiltre[];
        niveaux: OptionFiltre[];
        filieres: OptionFiltre[];
        groupes_sanguins: OptionFiltre[];
        bourses: OptionFiltre[];
        derogations: OptionFiltre[];
        /** Canevas du type de période choisi, du plus récent au plus ancien (PeriodeAffichee::periodReferences). */
        reperes: { value: string; label: string }[];
    };
    /** « Toutes les campagnes » : la colonne Campagne s’affiche. */
    toutes: boolean;
    exports: ExportsListe | null;
};

/** Teinte de l’état réel d’un dossier soumis. */
const VARIANTES_SOUS_ETAT = { recevable: 'success', irrecevable: 'danger', en_attente: 'warning', en_examen: 'info' } as const;

const colonnes = (toutes: boolean): DataTableColumn<LigneDemande>[] => [
    ...(toutes ? [{ key: 'campagne', header: 'Campagne', cell: (ligne: LigneDemande) => ligne.campagne }] : []),
    { key: 'numero', header: 'N° demande', cell: (ligne) => <span className="font-medium text-gray-900 tabular-nums">{ligne.numero}</span> },
    {
        key: 'etudiant',
        header: 'Étudiant',
        cell: (ligne) => (
            <div className="flex flex-col">
                {ligne.lien ? (
                    <Link href={ligne.lien} className="font-medium text-primary hover:underline">
                        {ligne.etudiant}
                    </Link>
                ) : (
                    <span className="font-medium text-gray-900">{ligne.etudiant}</span>
                )}
                <span className="text-xs text-muted">{ligne.matricule}</span>
            </div>
        ),
    },
    { key: 'genre', header: 'Genre', cell: (ligne) => ligne.genre },
    { key: 'volet', header: 'Type de demande', cell: (ligne) => ligne.volet },
    { key: 'niveau', header: 'Niveau', cell: (ligne) => ligne.niveau },
    { key: 'date', header: 'Dépôt', className: 'tabular-nums', cell: (ligne) => ligne.date },
    {
        key: 'etat',
        header: 'État du dossier',
        cell: (ligne) => (
            <div className="flex flex-col items-start gap-1">
                {/* Libellé du serveur : état réel d'un dossier soumis (recevable, irrecevable…), « Validé », « Résident »… */}
                {ligne.sous_etat ? (
                    <Badge variant={VARIANTES_SOUS_ETAT[ligne.sous_etat]}>{ligne.etat_label}</Badge>
                ) : ligne.etat === 'soumis' ? (
                    <Badge variant="info">{ligne.etat_label}</Badge>
                ) : (
                    <EtatDossierBadge etat={ligne.etat} labels={{ [ligne.etat]: ligne.etat_label }} />
                )}
                {ligne.derogation && <Badge variant="neutral">Dérogé</Badge>}
            </div>
        ),
    },
];

/** Filtres de `FiltresListe` (la recherche reste dans la barre de la liste). */
const CLES_FILTRES = ['etat', 'volet', 'genre', 'niveau', 'filiere', 'groupe_sanguin', 'boursier', 'derogation'] as const;
const VIDES: Filtres = { recherche: '', etat: '', volet: '', genre: '', niveau: '', filiere: '', groupe_sanguin: '', boursier: '', derogation: '', depot: '', depot_repere: '' };

/** Types de période de dépôt, comme le choix de période du tableau de bord ; « Toutes les dates » par défaut. */
const PERIODES_DEPOT = [
    { value: 'toutes', label: 'Toutes les dates' },
    { value: 'today', label: 'Aujourd’hui' },
    { value: 'week', label: 'Semaine' },
    { value: 'month', label: 'Mois' },
    { value: 'quarter', label: 'Trimestre' },
    { value: 'year', label: 'Année' },
    { value: 'campaign', label: 'Année de campagne' },
    { value: 'custom', label: 'Période personnalisée' },
];

/** Repère d'une période personnalisée (`PeriodeAffichee::CUSTOM_PERIOD`). */
const repereDates = ({ debut, fin }: Dates) => `${debut}_${fin}`;

const TRIGGER_PERIODE =
    'h-10 w-full border-primary bg-white font-semibold text-primary hover:bg-soft focus:ring-0 focus-visible:bg-soft data-[state=open]:bg-soft sm:w-auto [&_svg]:text-primary';
const BOUTON_NAV =
    'inline-flex size-10 shrink-0 items-center justify-center rounded-brand border border-primary bg-white text-primary hover:bg-soft disabled:cursor-not-allowed disabled:border-gray-300 disabled:text-gray-300 disabled:hover:bg-white';

/**
 * Période de dépôt (ou d'entrée, liste des résidents) : type puis canevas précis, avec navigation précédent / suivant
 * (modèle du tableau de bord), ou deux dates libres (« Période personnalisée »).
 */
export function PeriodeDepot({
    depot,
    repere,
    reperes,
    onChange,
    libelle = 'Période de dépôt',
}: {
    depot: string;
    repere: string;
    reperes: { value: string; label: string }[];
    onChange: (depot: string, repere?: string) => void;
    libelle?: string;
}) {
    const index = reperes.findIndex((option) => option.value === repere);
    // La liste va du plus récent au plus ancien : « précédent » descend dans la liste.
    const precedent = index >= 0 ? reperes[index + 1] : undefined;
    const suivant = index > 0 ? reperes[index - 1] : undefined;
    const [debut, fin] = repere.split('_');

    return (
        <div className="flex w-full flex-col gap-2 sm:w-auto sm:flex-row sm:items-center">
            <Select value={depot || 'toutes'} onValueChange={(value) => (value === 'custom' ? onChange(value, repereDates(datesParDefaut())) : onChange(value === 'toutes' ? '' : value))}>
                <SelectTrigger aria-label={libelle} className={TRIGGER_PERIODE}>
                    <span className="flex items-center gap-2">
                        <CalendarDays {...ICON} className="text-primary" />
                        <SelectValue />
                    </span>
                </SelectTrigger>
                <SelectContent align="start">
                    {PERIODES_DEPOT.map((option) => (
                        <SelectItem key={option.value} value={option.value}>
                            {option.label}
                        </SelectItem>
                    ))}
                </SelectContent>
            </Select>
            {depot === 'custom' && fin && <DatesPeriode debut={debut} fin={fin} onChange={(dates) => onChange('custom', repereDates(dates))} />}
            {reperes.length > 0 && (
                <div className="flex items-center gap-2">
                    <button type="button" className={BOUTON_NAV} disabled={!precedent} onClick={() => precedent && onChange(depot, precedent.value)} aria-label="Période précédente" title="Période précédente">
                        <ChevronLeft {...ICON} />
                    </button>
                    <Select value={repere} onValueChange={(value) => onChange(depot, value)}>
                        <SelectTrigger aria-label="Choisir la période précise" className={cn(TRIGGER_PERIODE, 'min-w-0 flex-1')}>
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent align="end" className="max-h-80">
                            {reperes.map((option) => (
                                <SelectItem key={option.value} value={option.value}>
                                    {option.label}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>
                    <button type="button" className={BOUTON_NAV} disabled={!suivant} onClick={() => suivant && onChange(depot, suivant.value)} aria-label="Période suivante" title="Période suivante">
                        <ChevronRight {...ICON} />
                    </button>
                </div>
            )}
        </div>
    );
}

/**
 * Onglet « Détail des demandes » du rapport Campagnes et admissions (modèle : « Détail des chambres » du parc) :
 * demandes de la campagne affichée, filtres côté serveur (seule la liste est rechargée, la campagne
 * est conservée) et exports Excel / PDF des demandes filtrées.
 */
export function ListeDemandes({ demandes, campagne }: { demandes: DemandesProps; campagne: string }) {
    const { liste, filtres, options, exports, toutes } = demandes;
    const [recherche, setRecherche] = useState(filtres.recherche);
    const premierRendu = useRef(true);

    useEffect(() => setRecherche(filtres.recherche), [filtres.recherche]);

    // Recherche 350 ms après la dernière frappe (retour en page 1).
    useEffect(() => {
        if (premierRendu.current) {
            premierRendu.current = false;
            return;
        }
        if (recherche === filtres.recherche) return;
        const timer = window.setTimeout(() => appliquer({ recherche }), 350);
        return () => window.clearTimeout(timer);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [recherche]);

    function appliquer(changes: Partial<Filtres>) {
        // Les bornes de la période sont recalculées par le serveur.
        const { depot_debut: _debut, depot_fin: _fin, ...courants } = filtres;
        const suivants = { ...courants, recherche, ...changes };
        router.get(
            window.location.pathname,
            { ...Object.fromEntries(Object.entries(suivants).filter(([, value]) => value !== '')), campagne, onglet: 'demandes' },
            { only: ['demandes'], preserveState: true, preserveScroll: true, replace: true },
        );
    }

    const actifs = (Object.keys(VIDES) as (keyof Filtres)[]).some((cle) => (filtres[cle] ?? '') !== '');
    const nombreFiltres = CLES_FILTRES.filter((cle) => filtres[cle] !== '').length;
    const choisir = (cle: keyof Filtres) => (value: string) => appliquer({ [cle]: value });

    return (
        <DataTable
            columns={colonnes(toutes)}
            data={liste}
            rowKey={(ligne) => ligne.id}
            emptyMessage={actifs ? 'Aucune demande ne correspond à ces filtres.' : 'Aucune demande déposée pour cette campagne.'}
            toolbar={
                <div className="flex w-full flex-col gap-3 sm:flex-row sm:flex-wrap sm:items-center">
                    <div className="w-full sm:max-w-72">
                        <Input
                            type="search"
                            value={recherche}
                            onChange={(event) => setRecherche(event.target.value)}
                            placeholder="Nom, matricule, n° de demande…"
                            aria-label="Rechercher une demande par nom, matricule, téléphone ou numéro de demande"
                            icon={<Search />}
                            className="h-10"
                        />
                    </div>
                    <FiltresListe
                        sujet="Liste des demandes"
                        actifs={nombreFiltres}
                        onEffacer={() => appliquer(Object.fromEntries(CLES_FILTRES.map((cle) => [cle, ''])))}
                        voir={`Voir ${nombre.format(liste.total)} demande${liste.total > 1 ? 's' : ''}`}
                    >
                        <ChoixFiltre id="filtre-etat" valeur={filtres.etat} onChange={choisir('etat')} label="État du dossier" tous="Tous les états" options={options.etats} icone={CircleDot} />
                        <ChoixFiltre id="filtre-volet" valeur={filtres.volet} onChange={choisir('volet')} label="Type de demande" tous="Tous les types" options={options.volets} icone={RotateCcw} />
                        <ChoixFiltre id="filtre-genre" valeur={filtres.genre} onChange={choisir('genre')} label="Genre" tous="Hommes et femmes" options={options.genres} icone={Users} />
                        <ChoixFiltre id="filtre-niveau" valeur={filtres.niveau} onChange={choisir('niveau')} label="Niveau d’étude" tous="Tous les niveaux" options={options.niveaux} icone={GraduationCap} />
                        {options.filieres.length > 0 && (
                            <ChoixFiltre id="filtre-filiere" valeur={filtres.filiere} onChange={choisir('filiere')} label="Filière" tous="Toutes les filières" options={options.filieres} icone={BookOpen} />
                        )}
                        {options.groupes_sanguins.length > 0 && (
                            <ChoixFiltre
                                id="filtre-groupe-sanguin"
                                valeur={filtres.groupe_sanguin}
                                onChange={choisir('groupe_sanguin')}
                                label="Groupe sanguin"
                                tous="Tous les groupes"
                                options={options.groupes_sanguins}
                                icone={Droplet}
                            />
                        )}
                        {options.bourses.length > 0 && (
                            <ChoixFiltre id="filtre-boursier" valeur={filtres.boursier} onChange={choisir('boursier')} label="Bourse" tous="Boursiers et non boursiers" options={options.bourses} icone={HandCoins} />
                        )}
                        {options.derogations.length > 0 && (
                            <ChoixFiltre
                                id="filtre-derogation"
                                valeur={filtres.derogation}
                                onChange={choisir('derogation')}
                                label="Dérogation"
                                tous="Tous les dossiers"
                                options={options.derogations}
                                icone={ShieldCheck}
                            />
                        )}
                    </FiltresListe>
                    <PeriodeDepot
                        depot={filtres.depot}
                        repere={filtres.depot_repere}
                        reperes={options.reperes}
                        onChange={(depot, repere) => appliquer({ depot, depot_repere: repere ?? '' })}
                    />
                    {actifs && (
                        <Button
                            variant="ghost"
                            size="sm"
                            className="h-10 self-start sm:self-auto"
                            onClick={() => {
                                setRecherche('');
                                appliquer(VIDES);
                            }}
                        >
                            <X className="size-4" aria-hidden />
                            Réinitialiser
                        </Button>
                    )}
                    <div className="sm:ml-auto">
                        <MenuExport exports={exports} vide={liste.total === 0} />
                    </div>
                </div>
            }
        />
    );
}
