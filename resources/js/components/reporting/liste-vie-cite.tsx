import { Link, router } from '@inertiajs/react';
import { ListFilter, Search, X } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { DataTable, type DataTableColumn } from '@/components/data-table/data-table';
import { MenuExport, type ExportsListe } from '@/components/data-table/menu-export';
import { BoutonFiltres, ChoixFiltre, TiroirFiltres, type OptionFiltre } from '@/components/data-table/tiroir-filtres';
import { nombre } from '@/components/reporting/report-charts';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import type { Paginated } from '@/types/global';

/** Valeur simple, ou texte avec une 2e ligne (`sous`), une pastille (`ton`) ou un lien. */
type Cellule = string | number | null | { texte: string; sous?: string | null; ton?: 'success' | 'warning' | 'danger' | 'info' | 'neutral'; lien?: string | null };
type Ligne = { id: string; cellules: Cellule[] };

/** Liste d’un onglet de « Vie résidentielle » (`VieResidentielleReportingService::props`). */
export type ListeVieCiteProps = {
    titre: string;
    placeholder: string;
    colonnes: string[];
    liste: Paginated<Ligne>;
    /** `recherche`, puis une valeur par filtre de `choix` (chaîne vide : tous). */
    filtres: Record<string, string>;
    choix: { cle: string; label: string; tous: string; options: OptionFiltre[] }[];
    /** Période et cité du rapport, conservées quand la liste est filtrée. */
    base: Record<string, string>;
    exports: ExportsListe;
};

function AfficheCellule({ valeur }: { valeur: Cellule }) {
    if (valeur === null) return <span className="text-muted">—</span>;
    if (typeof valeur === 'number') return <span className="tabular-nums">{nombre.format(valeur)}</span>;
    if (typeof valeur === 'string') return <>{valeur}</>;
    if (valeur.ton) return <Badge variant={valeur.ton}>{valeur.texte}</Badge>;
    return (
        <div className="flex flex-col">
            {valeur.lien ? (
                <Link href={valeur.lien} className="font-medium text-primary hover:underline">
                    {valeur.texte}
                </Link>
            ) : (
                <span className="text-gray-900">{valeur.texte}</span>
            )}
            {valeur.sous && <span className="text-xs text-muted">{valeur.sous}</span>}
        </div>
    );
}

/** Liste détaillée d’un onglet : recherche, filtres dans un tiroir et exports des lignes filtrées ; seules les listes sont rechargées. */
export function ListeVieCite({ onglet, donnees }: { onglet: string; donnees: ListeVieCiteProps }) {
    const { titre, placeholder, colonnes, liste, filtres, choix, base, exports } = donnees;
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

    function appliquer(changes: Record<string, string>) {
        const suivants = Object.fromEntries(Object.entries({ ...filtres, recherche, ...changes }).filter(([, valeur]) => valeur !== ''));
        const params = onglet === 'etats-lieux'
            ? { ...Object.fromEntries(Object.entries(suivants).map(([cle, valeur]) => ['edl_' + cle, valeur])), onglet: 'departs' }
            : { ...suivants, onglet };
        router.get(window.location.pathname, { ...base, ...params }, { only: ['listesVieCite'], preserveState: true, preserveScroll: true, replace: true });
    }

    const vides = Object.fromEntries(choix.map(({ cle }) => [cle, '']));
    const nombreFiltres = choix.filter(({ cle }) => filtres[cle]).length;
    const actifs = nombreFiltres > 0 || filtres.recherche !== '';
    const columns: DataTableColumn<Ligne>[] = colonnes.map((header, index) => ({
        key: header,
        header,
        cell: (ligne) => <AfficheCellule valeur={ligne.cellules[index]} />,
    }));

    return (
        <section aria-label={titre} className="flex flex-col gap-3">
            <h3 className="text-sm font-semibold text-gray-900">{titre}</h3>
            <DataTable
                columns={columns}
                data={liste}
                rowKey={(ligne) => ligne.id}
                emptyMessage={actifs ? 'Aucune ligne ne correspond à ces filtres.' : 'Aucune donnée pour cette période.'}
                toolbar={
                    <div className="flex w-full flex-col gap-3 sm:flex-row sm:flex-wrap sm:items-center">
                        <div className="w-full sm:max-w-72">
                            <Input
                                type="search"
                                value={recherche}
                                onChange={(event) => setRecherche(event.target.value)}
                                placeholder={placeholder}
                                aria-label={`Rechercher : ${titre}`}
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
                                    appliquer({ ...vides, recherche: '' });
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
                sujet={titre}
                actifs={nombreFiltres}
                onEffacer={() => appliquer(vides)}
                voir={`Voir ${nombre.format(liste.total)} ligne${liste.total > 1 ? 's' : ''}`}
            >
                {choix.map((item) => (
                    <ChoixFiltre
                        key={item.cle}
                        id={`filtre-${onglet}-${item.cle}`}
                        valeur={filtres[item.cle] ?? ''}
                        onChange={(valeur) => appliquer({ [item.cle]: valeur })}
                        label={item.label}
                        tous={item.tous}
                        options={item.options}
                        icone={ListFilter}
                    />
                ))}
            </TiroirFiltres>
        </section>
    );
}
