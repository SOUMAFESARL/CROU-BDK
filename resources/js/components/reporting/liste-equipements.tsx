import { Building2, CircleDot, Package, Search, Tags, X } from 'lucide-react';
import { useMemo, useState } from 'react';
import { DataTable, type DataTableColumn } from '@/components/data-table/data-table';
import { MenuExport, type ExportsListe } from '@/components/data-table/menu-export';
import { BoutonFiltres, ChoixFiltre, TiroirFiltres } from '@/components/data-table/tiroir-filtres';
import { nombre, type ReportTable } from '@/components/reporting/report-charts';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { sansAccents } from '@/lib/text';
import { cn } from '@/lib/utils';
import type { Paginated } from '@/types/global';

/**
 * Onglets « Inventaire » et « Équipements par cité » du rapport Équipements et stocks. Toutes les lignes sont déjà dans le
 * rapport : filtres côté navigateur, tableau à défilement ; les exports reprennent les mêmes filtres.
 */

type Ligne = { id: string; cellules: (string | number)[]; total?: boolean };
type Props = { table: ReportTable; exports: ExportsListe | null };

/** Couleur de l'état du stock (`HousingReportingService`). */
export const COULEURS_STOCK: Record<string, 'success' | 'warning' | 'danger'> = {
    Disponible: 'success',
    'Stock faible': 'warning',
    Rupture: 'danger',
};
const ETATS = Object.keys(COULEURS_STOCK).map((nom) => ({ id: nom, name: nom }));
const LIGNES_VISIBLES = 12;

const valeurs = (table: ReportTable, colonne: number) =>
    [...new Set(table.rows.map((ligne) => String(ligne[colonne])))].sort((a, b) => a.localeCompare(b, 'fr')).map((nom) => ({ id: nom, name: nom }));

/** Une seule page : le tableau défile au lieu d'être paginé. La ligne de total n'est pas comptée. */
function page(lignes: Ligne[]): Paginated<Ligne> {
    const total = lignes.filter((ligne) => !ligne.total).length;
    return { data: lignes, current_page: 1, last_page: 1, per_page: total, total, from: total ? 1 : null, to: total || null, first_page_url: '', prev_page_url: null, next_page_url: null, links: [] };
}

/** Liens d'export de la liste, avec les filtres en cours. */
function avecFiltres(exports: ExportsListe | null, filtres: Record<string, string>): ExportsListe {
    const urls: ExportsListe = {};
    for (const format of ['excel', 'pdf'] as const) {
        const lien = exports?.[format];
        if (!lien) continue;
        const url = new URL(lien);
        for (const [cle, valeur] of Object.entries(filtres)) if (valeur) url.searchParams.set(cle, valeur);
        urls[format] = url.href;
    }
    return urls;
}

const colonneNombre = (table: ReportTable, index: number, fort = false): DataTableColumn<Ligne> => ({
    key: table.headers[index],
    header: table.headers[index],
    headClassName: 'text-right',
    className: 'text-right tabular-nums',
    cell: ({ cellules, total }) => <span className={cn((fort || total) && 'font-medium text-gray-900')}>{nombre.format(Number(cellules[index]))}</span>,
});

function Reinitialiser({ onClick }: { onClick: () => void }) {
    return (
        <Button variant="ghost" size="sm" className="h-10 self-start sm:self-auto" onClick={onClick}>
            <X className="size-4" aria-hidden />
            Réinitialiser
        </Button>
    );
}

export function ListeInventaire({ table, exports }: Props) {
    const [recherche, setRecherche] = useState('');
    const [type, setType] = useState('');
    const [etat, setEtat] = useState('');
    const [tiroir, setTiroir] = useState(false);
    const terme = sansAccents(recherche.trim());
    const lignes = useMemo(
        () =>
            table.rows
                .filter((ligne) => (!type || ligne[1] === type) && (!etat || ligne[7] === etat) && sansAccents(String(ligne[0])).includes(terme))
                .map((cellules, index) => ({ id: `${cellules[0]}-${index}`, cellules })),
        [table, type, etat, terme],
    );
    const donnees = useMemo(() => page(lignes), [lignes]);
    const filtres = [type, etat].filter(Boolean).length;
    const effacer = () => {
        setType('');
        setEtat('');
    };
    const colonnes: DataTableColumn<Ligne>[] = [
        {
            key: 'equipement',
            header: 'Équipement',
            cell: ({ cellules }) => (
                <div className="flex flex-col">
                    <span className="font-medium text-gray-900 first-letter:uppercase">{cellules[0]}</span>
                    <span className="text-xs text-muted">{cellules[1]}</span>
                </div>
            ),
        },
        colonneNombre(table, 2),
        colonneNombre(table, 3),
        colonneNombre(table, 4),
        colonneNombre(table, 5, true),
        colonneNombre(table, 6),
        { key: 'etat', header: 'État', cell: ({ cellules }) => <Badge variant={COULEURS_STOCK[String(cellules[7])] ?? 'neutral'}>{cellules[7]}</Badge> },
    ];

    return (
        <>
            <DataTable
                columns={colonnes}
                data={donnees}
                rowKey={(ligne) => ligne.id}
                visibleRows={LIGNES_VISIBLES}
                emptyMessage={filtres || terme ? 'Aucun équipement ne correspond à ces filtres.' : 'Aucun équipement enregistré.'}
                toolbar={
                    <div className="flex w-full flex-col gap-3 sm:flex-row sm:flex-wrap sm:items-center">
                        <div className="w-full sm:max-w-72">
                            <Input type="search" value={recherche} onChange={(event) => setRecherche(event.target.value)} placeholder="Nom de l’équipement…" aria-label="Rechercher un équipement" icon={<Search />} className="h-10" />
                        </div>
                        <BoutonFiltres actifs={filtres} onClick={() => setTiroir(true)} />
                        {(filtres > 0 || terme) && (
                            <Reinitialiser
                                onClick={() => {
                                    setRecherche('');
                                    effacer();
                                }}
                            />
                        )}
                        {exports && (
                            <div className="sm:ml-auto">
                                <MenuExport exports={avecFiltres(exports, { liste: 'inventaire', recherche: recherche.trim(), type, etat })} vide={lignes.length === 0} />
                            </div>
                        )}
                    </div>
                }
            />
            <TiroirFiltres ouvert={tiroir} onOpenChange={setTiroir} sujet="Inventaire" actifs={filtres} onEffacer={effacer} voir={`Voir ${lignes.length} équipement${lignes.length > 1 ? 's' : ''}`}>
                <ChoixFiltre id="filtre-type" valeur={type} onChange={setType} label="Type d’équipement" tous="Tous les types" options={valeurs(table, 1)} icone={Tags} />
                <ChoixFiltre id="filtre-etat" valeur={etat} onChange={setEtat} label="État du stock" tous="Tous les états" options={ETATS} icone={CircleDot} />
            </TiroirFiltres>
        </>
    );
}

export function ListeAffectations({ table, exports }: Props) {
    const [cite, setCite] = useState('');
    const [equipement, setEquipement] = useState('');
    const [tiroir, setTiroir] = useState(false);
    const lignes = useMemo(
        () => table.rows.filter((ligne) => (!cite || ligne[0] === cite) && (!equipement || ligne[1] === equipement)).map((cellules, index): Ligne => ({ id: `${cellules[0]}-${cellules[1]}-${index}`, cellules })),
        [table, cite, equipement],
    );
    const donnees = useMemo(() => {
        const totaux = table.headers.slice(2).map((_, index) => lignes.reduce((somme, { cellules }) => somme + Number(cellules[index + 2]), 0));
        return page(lignes.length > 1 ? [...lignes, { id: 'total', cellules: ['Total', '', ...totaux], total: true }] : lignes);
    }, [table, lignes]);
    const filtres = [cite, equipement].filter(Boolean).length;
    const effacer = () => {
        setCite('');
        setEquipement('');
    };
    // « Autre état » ne s'affiche que s'il y en a.
    const autres = table.rows.some((ligne) => Number(ligne[8]) > 0);
    const colonnes: DataTableColumn<Ligne>[] = [
        { key: 'cite', header: 'Cité', cell: ({ cellules }) => <span className="font-medium text-gray-900">{cellules[0]}</span> },
        { key: 'equipement', header: 'Équipement', cell: ({ cellules }) => <span className="inline-block first-letter:uppercase">{cellules[1]}</span> },
        colonneNombre(table, 2),
        colonneNombre(table, 3),
        colonneNombre(table, 4, true),
        colonneNombre(table, 5),
        colonneNombre(table, 6),
        colonneNombre(table, 7),
        ...(autres ? [colonneNombre(table, 8)] : []),
    ];

    return (
        <>
            <DataTable
                columns={colonnes}
                data={donnees}
                rowKey={(ligne) => ligne.id}
                visibleRows={LIGNES_VISIBLES}
                emptyMessage={filtres ? 'Aucun équipement ne correspond à ces filtres.' : 'Aucun matériel affecté aux cités.'}
                toolbar={
                    <div className="flex w-full flex-col gap-3 sm:flex-row sm:flex-wrap sm:items-center">
                        <BoutonFiltres actifs={filtres} onClick={() => setTiroir(true)} />
                        {filtres > 0 && <Reinitialiser onClick={effacer} />}
                        <p className="text-xs text-muted">Envois et retours cumulés depuis le début ; états du matériel encore sur place.</p>
                        {exports && (
                            <div className="sm:ml-auto">
                                <MenuExport exports={avecFiltres(exports, { liste: 'affectations', residence: cite, equipement })} vide={lignes.length === 0} />
                            </div>
                        )}
                    </div>
                }
            />
            <TiroirFiltres ouvert={tiroir} onOpenChange={setTiroir} sujet="Équipements par cité" actifs={filtres} onEffacer={effacer} voir={`Voir ${lignes.length} ligne${lignes.length > 1 ? 's' : ''}`}>
                <ChoixFiltre id="filtre-cite" valeur={cite} onChange={setCite} label="Cité" tous="Toutes les cités" options={valeurs(table, 0)} icone={Building2} />
                <ChoixFiltre id="filtre-equipement" valeur={equipement} onChange={setEquipement} label="Équipement" tous="Tous les équipements" options={valeurs(table, 1)} icone={Package} />
            </TiroirFiltres>
        </>
    );
}
