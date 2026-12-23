import { Link, router } from '@inertiajs/react';
import { Accessibility, Droplet, BedDouble, BookOpen, Building, Building2, FileSignature, GraduationCap, HandCoins, RotateCcw, Search, Users, X } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { DataTable, type DataTableColumn } from '@/components/data-table/data-table';
import { MenuExport, type ExportsListe } from '@/components/data-table/menu-export';
import { BoutonFiltres, ChoixFiltre, TiroirFiltres, type OptionFiltre } from '@/components/data-table/tiroir-filtres';
import { CelluleLogement } from '@/components/reporting/cellule-logement';
import { nombre } from '@/components/reporting/report-charts';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import type { Paginated } from '@/types/global';

/** Un résident de la liste (`ResidentReportingService::affichage`). */
export type LigneResident = {
    id: string;
    etudiant: string;
    matricule: string;
    genre: string;
    volet: string;
    niveau: string;
    campagne: string;
    cite: string;
    batiment: string;
    /** Chambre et lit ; null si inconnus. */
    chambre: string | null;
    lit: number | null;
    type: string;
    entree: string;
    contrat: 'approuve' | 'a_approuver';
    contrat_label: string;
    /** Dossier de l’étudiant, si l’agent peut l’ouvrir. */
    lien: string | null;
};

/** Valeurs des filtres (`ResidentReportingService::filtresEtOptions`). */
type Filtres = {
    recherche: string;
    residence: string;
    batiment: string;
    type: string;
    genre: string;
    volet: string;
    niveau: string;
    filiere: string;
    pmr: string;
    groupe_sanguin: string;
    boursier: string;
    contrat: string;
};

export type ResidentsProps = {
    liste: Paginated<LigneResident>;
    filtres: Filtres;
    options: {
        cites: OptionFiltre[];
        batiments: OptionFiltre[];
        types: OptionFiltre[];
        genres: OptionFiltre[];
        pmr: OptionFiltre[];
        groupes_sanguins: OptionFiltre[];
        volets: OptionFiltre[];
        niveaux: OptionFiltre[];
        filieres: OptionFiltre[];
        bourses: OptionFiltre[];
        contrats: OptionFiltre[];
    };
    /** « Toutes les campagnes » : la colonne Campagne s’affiche. */
    toutes: boolean;
    exports: ExportsListe;
};

const colonnes = (toutes: boolean): DataTableColumn<LigneResident>[] => [
    ...(toutes ? [{ key: 'campagne', header: 'Campagne', cell: (ligne: LigneResident) => ligne.campagne }] : []),
    {
        key: 'etudiant',
        header: 'Résident',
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
    {
        key: 'logement',
        header: 'Logement',
        cell: (ligne) => <CelluleLogement ligne={ligne} />,
    },
    { key: 'type', header: 'Type de chambre', cell: (ligne) => ligne.type },
    { key: 'entree', header: 'Entrée', className: 'tabular-nums', cell: (ligne) => ligne.entree },
    {
        key: 'contrat',
        header: 'Contrat',
        cell: (ligne) => <Badge variant={ligne.contrat === 'approuve' ? 'success' : 'warning'}>{ligne.contrat_label}</Badge>,
    },
];

/** Filtres rangés dans le tiroir (la recherche reste dans la barre de la liste ; pas de filtre de date d’entrée). */
const FILTRES_TIROIR = ['residence', 'batiment', 'type', 'genre', 'pmr', 'groupe_sanguin', 'volet', 'niveau', 'filiere', 'boursier', 'contrat'] as const;
const VIDES: Filtres = {
    recherche: '',
    residence: '',
    batiment: '',
    type: '',
    genre: '',
    pmr: '',
    groupe_sanguin: '',
    volet: '',
    niveau: '',
    filiere: '',
    boursier: '',
    contrat: '',
};

/**
 * Onglet « Détail des résidents » du rapport Résidents et contrats (modèle : « Détail des demandes ») : résidents de la
 * campagne affichée, filtres côté serveur dans un tiroir (seule la liste est rechargée, la campagne est conservée) et
 * exports Excel / PDF des résidents filtrés.
 */
export function ListeResidents({ residents, campagne }: { residents: ResidentsProps; campagne: string }) {
    const { liste, filtres, options, exports, toutes } = residents;
    const [recherche, setRecherche] = useState(filtres.recherche);
    const [tiroir, setTiroir] = useState(false);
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
        const suivants = { ...filtres, recherche, ...changes };
        router.get(
            window.location.pathname,
            { ...Object.fromEntries(Object.entries(suivants).filter(([, value]) => value !== '')), campagne, onglet: 'residents' },
            { only: ['residents'], preserveState: true, preserveScroll: true, replace: true },
        );
    }

    const actifs = (Object.keys(VIDES) as (keyof Filtres)[]).some((cle) => (filtres[cle] ?? '') !== '');
    const nombreFiltres = FILTRES_TIROIR.filter((cle) => filtres[cle] !== '').length;
    // Changer de cité remet le bâtiment à « Tous » (la liste des bâtiments suit la cité).
    const choisir = (cle: keyof Filtres) => (value: string) => appliquer({ [cle]: value, ...(cle === 'residence' ? { batiment: '' } : {}) });
    const plusieursCites = options.cites.length > 1;

    return (
        <>
            <DataTable
                columns={colonnes(toutes)}
                data={liste}
                rowKey={(ligne) => ligne.id}
                emptyMessage={actifs ? 'Aucun résident ne correspond à ces filtres.' : 'Aucun résident pour cette campagne.'}
                toolbar={
                    <div className="flex w-full flex-col gap-3 sm:flex-row sm:flex-wrap sm:items-center">
                        <div className="w-full sm:max-w-72">
                            <Input
                                type="search"
                                value={recherche}
                                onChange={(event) => setRecherche(event.target.value)}
                                placeholder="Nom, matricule, n° de chambre…"
                                aria-label="Rechercher un résident par nom, matricule, téléphone ou numéro de chambre"
                                icon={<Search />}
                                className="h-10"
                            />
                        </div>
                        <BoutonFiltres actifs={nombreFiltres} onClick={() => setTiroir(true)} />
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

            <TiroirFiltres
                ouvert={tiroir}
                onOpenChange={setTiroir}
                sujet="Liste des résidents"
                actifs={nombreFiltres}
                onEffacer={() => appliquer(Object.fromEntries(FILTRES_TIROIR.map((cle) => [cle, ''])))}
                voir={`Voir ${nombre.format(liste.total)} résident${liste.total > 1 ? 's' : ''}`}
            >
                {plusieursCites && (
                    <ChoixFiltre id="filtre-residence" valeur={filtres.residence} onChange={choisir('residence')} label="Cité" tous="Toutes les cités" options={options.cites} icone={Building2} />
                )}
                {/* Bâtiment : seulement une fois la cité choisie (ou d'emblée avec une seule cité). */}
                {options.batiments.length > 0 ? (
                    <ChoixFiltre id="filtre-batiment" valeur={filtres.batiment} onChange={choisir('batiment')} label="Bâtiment" tous="Tous les bâtiments" options={options.batiments} icone={Building} />
                ) : (
                    plusieursCites && !filtres.residence && <p className="text-xs text-muted">Choisissez une cité pour filtrer par bâtiment.</p>
                )}
                <ChoixFiltre id="filtre-type" valeur={filtres.type} onChange={choisir('type')} label="Type de chambre" tous="Tous les types" options={options.types} icone={BedDouble} />
                <ChoixFiltre id="filtre-genre" valeur={filtres.genre} onChange={choisir('genre')} label="Genre" tous="Hommes et femmes" options={options.genres} icone={Users} />
                {options.pmr.length > 0 && (
                    <ChoixFiltre id="filtre-pmr" valeur={filtres.pmr} onChange={choisir('pmr')} label="PMR confirmé" tous="Tous les résidents" options={options.pmr} icone={Accessibility} />
                )}
                {options.groupes_sanguins.length > 0 && (
                    <ChoixFiltre id="filtre-groupe-sanguin" valeur={filtres.groupe_sanguin} onChange={choisir('groupe_sanguin')} label="Groupe sanguin" tous="Tous les groupes" options={options.groupes_sanguins} icone={Droplet} />
                )}
                <ChoixFiltre id="filtre-volet" valeur={filtres.volet} onChange={choisir('volet')} label="Type de demande" tous="Tous les types" options={options.volets} icone={RotateCcw} />
                <ChoixFiltre id="filtre-niveau" valeur={filtres.niveau} onChange={choisir('niveau')} label="Niveau d’étude" tous="Tous les niveaux" options={options.niveaux} icone={GraduationCap} />
                {options.filieres.length > 0 && (
                    <ChoixFiltre id="filtre-filiere" valeur={filtres.filiere} onChange={choisir('filiere')} label="Filière" tous="Toutes les filières" options={options.filieres} icone={BookOpen} />
                )}
                {options.bourses.length > 0 && (
                    <ChoixFiltre id="filtre-boursier" valeur={filtres.boursier} onChange={choisir('boursier')} label="Bourse" tous="Boursiers et non boursiers" options={options.bourses} icone={HandCoins} />
                )}
                <ChoixFiltre id="filtre-contrat" valeur={filtres.contrat} onChange={choisir('contrat')} label="Contrat" tous="Tous les contrats" options={options.contrats} icone={FileSignature} />
            </TiroirFiltres>
        </>
    );
}
