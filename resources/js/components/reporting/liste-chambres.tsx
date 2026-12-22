import { router } from '@inertiajs/react';
import { Accessibility, BedDouble, Building, Building2, CircleDot, Search, SlidersHorizontal, Users, X, type LucideIcon } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { DataTable, type DataTableColumn } from '@/components/data-table/data-table';
import { MenuExport, type ExportsListe } from '@/components/data-table/menu-export';
import { ICON } from '@/components/layout/app-sidebar';
import { ETATS } from '@/components/parc-immobilier/labels';
import type { EtatChambre } from '@/components/parc-immobilier/types';
import { nombre } from '@/components/reporting/report-charts';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Field } from '@/components/ui/field';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Sheet, SheetClose, SheetContent, SheetDescription, SheetTitle } from '@/components/ui/sheet';
import type { Paginated } from '@/types/global';

/** Une chambre de la liste (`ParkReportingService::lignesChambres`). */
export type LigneChambre = {
    id: string;
    numero: string;
    cite: string;
    batiment: string;
    type: string;
    genre: string;
    capacite: number;
    occupants: number;
    /** Places encore attribuables ; null pour une chambre non attribuable (maintenance, hors service, fermée…). */
    libres: number | null;
    etat: string;
    etat_label: string;
    /** OT correctifs ou urgents ouverts (chambre en maintenance ou hors service, droit maintenance requis). */
    intervention: string | null;
};

/** `genre` : hommes, femmes, mixte, a_verifier ; `pmr` : oui, non (`ParkReportingService::GENRES` et `PMR`). */
type Filtres = { recherche: string; residence: string; batiment: string; etat: string; type: string; genre: string; pmr: string };
type Option = { id: string; name: string };

export type ChambresProps = {
    liste: Paginated<LigneChambre>;
    filtres: Filtres;
    options: { cites: Option[]; batiments: Option[]; types: Option[]; etats: Option[]; genres: Option[]; pmr: Option[] };
    exports: ExportsListe;
};

const TOUS = 'all';

/** Liste déroulante d'un filtre du tiroir, avec son libellé ; « Tous » vaut la chaîne vide. */
function ChoixFiltre({
    id,
    valeur,
    onChange,
    label,
    tous,
    options,
    icone: Icone,
}: {
    id: string;
    valeur: string;
    onChange: (valeur: string) => void;
    label: string;
    tous: string;
    options: Option[];
    icone: LucideIcon;
}) {
    return (
        <Field id={id} label={label}>
            <Select value={valeur || TOUS} onValueChange={(value) => onChange(value === TOUS ? '' : value)}>
                <SelectTrigger id={id} className="h-10 w-full">
                    <span className="flex min-w-0 items-center gap-2">
                        <Icone {...ICON} className="shrink-0 text-primary" aria-hidden />
                        <SelectValue />
                    </span>
                </SelectTrigger>
                <SelectContent>
                    <SelectItem value={TOUS}>{tous}</SelectItem>
                    {options.map((option) => (
                        <SelectItem key={option.id} value={option.id}>
                            {option.name}
                        </SelectItem>
                    ))}
                </SelectContent>
            </Select>
        </Field>
    );
}

function EtatChambreBadge({ ligne }: { ligne: LigneChambre }) {
    const style = ETATS[ligne.etat as EtatChambre];
    return style ? <Badge className={style.badge}>{ligne.etat_label}</Badge> : <Badge variant="neutral">{ligne.etat_label}</Badge>;
}

const colonnes: DataTableColumn<LigneChambre>[] = [
    { key: 'numero', header: 'Chambre', cell: (ligne) => <span className="font-medium text-gray-900">{ligne.numero}</span> },
    { key: 'cite', header: 'Cité', cell: (ligne) => ligne.cite },
    { key: 'batiment', header: 'Bâtiment', cell: (ligne) => ligne.batiment },
    { key: 'type', header: 'Type', cell: (ligne) => ligne.type },
    { key: 'genre', header: 'Genre admis', cell: (ligne) => ligne.genre },
    {
        key: 'capacite',
        header: 'Nombre de lits',
        headClassName: 'text-right',
        className: 'text-right tabular-nums',
        cell: (ligne) => nombre.format(ligne.capacite),
    },
    {
        key: 'occupants',
        header: 'Occupants',
        headClassName: 'text-right',
        className: 'text-right tabular-nums',
        cell: (ligne) => nombre.format(ligne.occupants),
    },
    {
        key: 'libres',
        header: 'Places libres',
        headClassName: 'text-right',
        className: 'text-right tabular-nums',
        cell: (ligne) => (ligne.libres === null ? <span className="text-muted">—</span> : nombre.format(ligne.libres)),
    },
    {
        key: 'etat',
        header: 'État',
        cell: (ligne) => (
            <div className="flex flex-col items-start gap-1">
                <EtatChambreBadge ligne={ligne} />
                {ligne.intervention && <span className="max-w-64 text-xs leading-4 text-muted">{ligne.intervention}</span>}
            </div>
        ),
    },
];

/** Filtres rangés dans le tiroir (la recherche par numéro reste dans la barre de la liste). */
const FILTRES_TIROIR = ['residence', 'batiment', 'type', 'etat', 'genre', 'pmr'] as const;
const VIDES: Filtres = { recherche: '', residence: '', batiment: '', etat: '', type: '', genre: '', pmr: '' };

/**
 * Onglet « Chambres » du rapport Parc immobilier : toutes les chambres avec leur état, filtres côté serveur
 * (seule la liste est rechargée) et exports Excel / PDF des chambres filtrées. Les filtres sont dans un tiroir
 * ouvert par le bouton « Filtres », en cascade : le bâtiment ne se choisit qu'une fois la cité choisie (ou d'emblée
 * s'il n'y a qu'une cité), et les autres listes ne proposent que les valeurs présentes dans la cité ou le bâtiment
 * choisis (`ParkReportingService::filtresEtOptions`).
 */
export function ListeChambres({ chambres }: { chambres: ChambresProps }) {
    const { liste, filtres, options, exports } = chambres;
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
            { ...Object.fromEntries(Object.entries(suivants).filter(([, value]) => value !== '')), onglet: 'chambres' },
            { only: ['chambres'], preserveState: true, preserveScroll: true, replace: true },
        );
    }

    const actifs = Object.values(filtres).some((value) => value !== '');
    const nombreFiltres = FILTRES_TIROIR.filter((cle) => filtres[cle] !== '').length;
    // Changer de cité remet le bâtiment à « Tous » (la liste des bâtiments suit la cité).
    const choisir = (cle: keyof Filtres) => (value: string) => appliquer({ [cle]: value, ...(cle === 'residence' ? { batiment: '' } : {}) });
    const plusieursCites = options.cites.length > 1;

    return (
        <>
            <DataTable
                columns={colonnes}
                data={liste}
                rowKey={(ligne) => ligne.id}
                emptyMessage={actifs ? 'Aucune chambre ne correspond à ces filtres.' : 'Aucune chambre configurée.'}
                toolbar={
                    <div className="flex w-full flex-col gap-3 sm:flex-row sm:flex-wrap sm:items-center">
                        <div className="w-full sm:max-w-56">
                            <Input
                                type="search"
                                value={recherche}
                                onChange={(event) => setRecherche(event.target.value)}
                                placeholder="Numéro de chambre…"
                                aria-label="Rechercher une chambre par numéro"
                                icon={<Search />}
                                className="h-10"
                            />
                        </div>
                        <Button variant="outline" className="h-10 self-start sm:self-auto" onClick={() => setTiroir(true)}>
                            <SlidersHorizontal {...ICON} aria-hidden />
                            Filtres
                            {nombreFiltres > 0 && (
                                <span className="rounded-sm bg-primary px-1.5 text-xs leading-5 font-medium text-white tabular-nums">
                                    {nombreFiltres}
                                </span>
                            )}
                        </Button>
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

            <Sheet open={tiroir} onOpenChange={setTiroir}>
                <SheetContent side="right" showCloseButton={false} className="w-full gap-0 p-0 sm:max-w-sm">
                    <header className="flex items-start gap-3 border-b px-5 py-4">
                        <span className="flex size-11 shrink-0 items-center justify-center rounded-brand bg-soft text-primary" aria-hidden>
                            <SlidersHorizontal {...ICON} />
                        </span>
                        <div className="min-w-0 flex-1">
                            <SheetDescription className="text-xs text-muted">Liste des chambres</SheetDescription>
                            <SheetTitle className="truncate text-lg font-medium text-gray-900">Filtres</SheetTitle>
                        </div>
                        <SheetClose className="inline-flex size-8 cursor-pointer items-center justify-center rounded-brand text-muted transition-colors hover:bg-soft hover:text-primary focus-visible:ring-2 focus-visible:ring-secondary focus-visible:outline-none">
                            <X {...ICON} />
                            <span className="sr-only">Fermer</span>
                        </SheetClose>
                    </header>

                    <div className="min-h-0 flex-1 space-y-4 overflow-y-auto px-5 py-5">
                        {plusieursCites && (
                            <ChoixFiltre
                                id="filtre-residence"
                                valeur={filtres.residence}
                                onChange={choisir('residence')}
                                label="Cité"
                                tous="Toutes les cités"
                                options={options.cites}
                                icone={Building2}
                            />
                        )}
                        {/* Bâtiment : seulement une fois la cité choisie (ou d'emblée avec une seule cité). */}
                        {options.batiments.length > 0 ? (
                            <ChoixFiltre
                                id="filtre-batiment"
                                valeur={filtres.batiment}
                                onChange={choisir('batiment')}
                                label="Bâtiment"
                                tous="Tous les bâtiments"
                                options={options.batiments}
                                icone={Building}
                            />
                        ) : (
                            plusieursCites &&
                            !filtres.residence && <p className="text-xs text-muted">Choisissez une cité pour filtrer par bâtiment.</p>
                        )}
                        <ChoixFiltre
                            id="filtre-type"
                            valeur={filtres.type}
                            onChange={choisir('type')}
                            label="Type de chambre"
                            tous="Tous les types"
                            options={options.types}
                            icone={BedDouble}
                        />
                        <ChoixFiltre
                            id="filtre-etat"
                            valeur={filtres.etat}
                            onChange={choisir('etat')}
                            label="État"
                            tous="Tous les états"
                            options={options.etats}
                            icone={CircleDot}
                        />
                        <ChoixFiltre
                            id="filtre-genre"
                            valeur={filtres.genre}
                            onChange={choisir('genre')}
                            label="Genre admis"
                            tous="Tous les genres"
                            options={options.genres}
                            icone={Users}
                        />
                        <ChoixFiltre
                            id="filtre-pmr"
                            valeur={filtres.pmr}
                            onChange={choisir('pmr')}
                            label="Chambre PMR"
                            tous="Toutes les chambres"
                            options={options.pmr}
                            icone={Accessibility}
                        />
                    </div>

                    <footer className="flex items-center gap-3 border-t px-5 py-4">
                        <Button
                            variant="ghost"
                            disabled={nombreFiltres === 0}
                            onClick={() => appliquer(Object.fromEntries(FILTRES_TIROIR.map((cle) => [cle, ''])))}
                        >
                            Effacer les filtres
                        </Button>
                        <Button className="ml-auto" onClick={() => setTiroir(false)}>
                            Voir {nombre.format(liste.total)} chambre{liste.total > 1 ? 's' : ''}
                        </Button>
                    </footer>
                </SheetContent>
            </Sheet>
        </>
    );
}
