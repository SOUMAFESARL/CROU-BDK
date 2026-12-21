import { Link } from '@inertiajs/react';
import { ArrowLeftRight, History, Minus, Plus } from 'lucide-react';
import { useState } from 'react';
import { DataTable, type DataTableColumn } from '@/components/data-table/data-table';
import { MouvementDialog } from '@/components/equipements/mouvement-dialog';
import { STATUTS_STOCK, type EquipementItem, type StatutStock } from '@/components/equipements/types';
import { AdminLayout } from '@/components/layout/admin-layout';
import { ICON } from '@/components/layout/app-sidebar';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { KpiFilters } from '@/components/ui/kpi-filters';
import { PageHeader } from '@/components/ui/page-header';
import { StatCard, type KpiTone } from '@/components/ui/stat-card';
import { dateFr, nombre } from '@/lib/text';
import type { Paginated } from '@/types/global';

type Filtre = 'tous' | 'entry' | 'exit';

type Mouvement = {
    id: string;
    date: string | null;
    type: 'entry' | 'exit';
    quantite: number;
    motif: string | null;
    auteur: string | null;
};

type Props = {
    equipement: EquipementItem & { reference: string | null };
    stats: { tous: number; entry: number; exit: number; entrees: number; sorties: number; dernier: string | null };
    type: Filtre;
    mouvements: Paginated<Mouvement>;
    /** Sortie de stock vers les chambres : proposée avec les droits de mouvement et d'affectation. */
    canAllocate: boolean;
    chambres: { value: string; label: string }[];
    urls: { catalogue: string | null; storeMouvement: string | null; filtres: Record<Filtre, string> };
};

/** Teinte de la carte « Stock actuel » selon l'état du stock. */
const TONS_STOCK: Record<StatutStock, KpiTone> = { disponible: 'green', faible: 'amber', rupture: 'red' };

const TITRES: Record<Filtre, string> = { tous: 'Journal des mouvements', entry: 'Entrées en magasin', exit: 'Sorties du magasin' };

/** Historique des entrées et sorties de stock d'un équipement (remplace `equipements/historique.blade.php`). */
export default function EquipementHistorique({ equipement, stats, type, mouvements, canAllocate, chambres, urls }: Props) {
    const [mouvement, setMouvement] = useState(false);

    const colonnes: DataTableColumn<Mouvement>[] = [
        { key: 'num', header: '#', headClassName: 'w-12', className: 'text-muted tabular-nums', cell: (ligne) => (mouvements.from ?? 1) + mouvements.data.indexOf(ligne) },
        {
            key: 'date',
            header: 'Date',
            cell: (ligne) => (
                <div className="flex flex-col whitespace-nowrap">
                    <span className="font-medium text-gray-900">{dateFr(ligne.date)}</span>
                    <span className="text-xs text-muted">à {ligne.date?.slice(11, 16)}</span>
                </div>
            ),
        },
        {
            key: 'type',
            header: 'Type',
            cell: (ligne) =>
                ligne.type === 'entry' ? (
                    <Badge variant="success">
                        <Plus className="size-3.5" aria-hidden /> Entrée
                    </Badge>
                ) : (
                    <Badge variant="danger">
                        <Minus className="size-3.5" aria-hidden /> Sortie
                    </Badge>
                ),
        },
        {
            key: 'quantite',
            header: 'Quantité',
            cell: (ligne) => (
                <span className={ligne.type === 'entry' ? 'font-medium text-primary tabular-nums' : 'font-medium text-red-700 tabular-nums'}>
                    {ligne.type === 'entry' ? '+' : '−'}
                    {nombre(ligne.quantite)}
                </span>
            ),
        },
        {
            key: 'motif',
            header: 'Motif',
            cell: (ligne) =>
                ligne.motif ? (
                    <span title={ligne.motif} className="line-clamp-2 max-w-90">
                        {ligne.motif}
                    </span>
                ) : (
                    <span className="text-muted">—</span>
                ),
        },
        { key: 'auteur', header: 'Saisi par', cell: (ligne) => ligne.auteur ?? <span className="text-muted">Non renseigné</span> },
    ];

    return (
        <AdminLayout title="Historique des mouvements">
            <PageHeader
                title="Historique des mouvements"
                aside={
                    urls.storeMouvement && (
                        <Button size="sm" className="h-10 px-4" onClick={() => setMouvement(true)}>
                            <ArrowLeftRight {...ICON} aria-hidden />
                            Mouvement de stock
                        </Button>
                    )
                }
            />

            {/* Fiche de l'équipement */}
            <section aria-label="Fiche de l’équipement" className="mb-6 grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-4">
                <StatCard tone="neutral" label={equipement.type ?? 'Type non défini'} value={equipement.name} extra={equipement.reference ?? undefined} compact />
                <StatCard tone={TONS_STOCK[equipement.statut]} label="Stock actuel" value={nombre(equipement.stock_actuel)} extra={STATUTS_STOCK[equipement.statut].label} />
                <StatCard tone="blue" label="Stock initial" value={nombre(equipement.stock_initial)} />
                <StatCard tone="amber" label="Seuil d’alerte" value={nombre(equipement.threshold)} />
            </section>

            <KpiFilters
                label="Filtrer les mouvements"
                active={type}
                className="xl:grid-cols-3"
                items={[
                    {
                        key: 'tous',
                        label: 'Tous les mouvements',
                        value: nombre(stats.tous),
                        tone: 'blue',
                        href: urls.filtres.tous,
                        extra: stats.dernier ? `dernier le ${dateFr(stats.dernier)}` : undefined,
                    },
                    { key: 'entry', label: 'Entrées en magasin', value: nombre(stats.entry), tone: 'green', href: urls.filtres.entry, extra: `+${nombre(stats.entrees)} unité(s)` },
                    { key: 'exit', label: 'Sorties du magasin', value: nombre(stats.exit), tone: 'plum', href: urls.filtres.exit, extra: `−${nombre(stats.sorties)} unité(s)` },
                ]}
            />

            <section className="mt-6">
                <div className="mb-3 flex items-baseline justify-between gap-3">
                    <h2 className="text-base font-medium text-gray-900">{TITRES[type]}</h2>
                    {type !== 'tous' && (
                        <Link href={urls.filtres.tous} preserveScroll className="text-sm font-medium text-primary hover:underline">
                            Voir tous les mouvements
                        </Link>
                    )}
                </div>
                <DataTable
                    columns={colonnes}
                    data={mouvements}
                    rowKey={(ligne) => ligne.id}
                    emptyMessage={
                        <span className="flex flex-col items-center gap-2">
                            <History {...ICON} aria-hidden />
                            {type !== 'tous' ? 'Aucun mouvement de ce type pour cet équipement.' : 'Aucun mouvement enregistré pour cet équipement.'}
                        </span>
                    }
                />
            </section>

            {urls.storeMouvement && (
                <MouvementDialog
                    equipement={mouvement ? equipement : null}
                    url={urls.storeMouvement}
                    canAllocate={canAllocate}
                    chambres={chambres}
                    onClose={() => setMouvement(false)}
                />
            )}
        </AdminLayout>
    );
}
