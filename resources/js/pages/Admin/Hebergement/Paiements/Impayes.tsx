import { router } from '@inertiajs/react';
import { CircleCheck, Search, Send, X } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { DataTable, type DataTableColumn } from '@/components/data-table/data-table';
import { colonnesNomPrenoms, type NomPrenoms } from '@/components/etudiant/colonnes-nom';
import { AdminLayout } from '@/components/layout/admin-layout';
import { ICON } from '@/components/layout/app-sidebar';
import { RelanceDialog } from '@/components/paiements/relance-dialog';
import { type CampagneOption, ChoixCampagne, fcfa, libelleLogement } from '@/components/paiements/shared';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { PageHeader } from '@/components/ui/page-header';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { StatCard } from '@/components/ui/stat-card';
import { dateFr, nombre } from '@/lib/text';
import type { Paginated } from '@/types/global';

/** Un mois de loyer impayé d'un résident (`EtudiantPaiements::impayesDesResidents`, une ligne par mois). */
type MoisImpaye = NomPrenoms & {
    id: string;
    resident_id: string;
    matricule: string | null;
    telephone: string | null;
    residence: string | null;
    batiment: string | null;
    chambre: string | null;
    lit: number | null;
    /** Mois de loyer (`aaaa-mm`). */
    cle: string;
    periode: string;
    montant: number;
    echeance: string | null;
    en_retard: boolean;
};

type Filtres = { campagne: string; mois: string; recherche: string };

type Props = {
    lignes: Paginated<MoisImpaye>;
    /** Indicateurs de la liste filtrée, toutes pages confondues. */
    kpis: { montant: number; residents: number; loyers: number; en_retard: number };
    campagnes: CampagneOption[];
    /** Mois de loyer (`aaaa-mm`) ayant au moins un impayé dans la campagne. */
    mois: { value: string; label: string }[];
    filters: Filtres;
    urls: { index: string; relances: string | null };
};

const TOUS = 'tous';

const COLONNES: DataTableColumn<MoisImpaye>[] = [
    ...colonnesNomPrenoms<MoisImpaye>((r) => (r.nom || r.prenoms ? r : null), { sous: (r) => r.telephone ?? r.matricule ?? '—' }),
    {
        key: 'logement',
        header: 'Logement',
        cell: (r) => <div className="max-w-64 min-w-44">{libelleLogement(r) ?? <span className="text-muted">—</span>}</div>,
    },
    { key: 'mois', header: 'Mois impayé', className: 'whitespace-nowrap text-gray-900', cell: (r) => r.periode },
    {
        key: 'echeance',
        header: 'Échéance',
        className: 'whitespace-nowrap tabular-nums',
        cell: (r) => (r.echeance ? dateFr(r.echeance) : <span className="text-muted">—</span>),
    },
    {
        key: 'statut',
        header: 'Statut',
        cell: (r) => <Badge variant={r.en_retard ? 'danger' : 'warning'}>{r.en_retard ? 'En retard' : r.echeance ? 'À échoir' : 'Impayé'}</Badge>,
    },
    {
        key: 'montant',
        header: 'Montant dû',
        headClassName: 'text-right',
        className: 'text-right font-medium whitespace-nowrap text-gray-900 tabular-nums',
        cell: (r) => fcfa(r.montant),
    },
];

/** Paiements › Loyers impayés : un mois impayé par ligne (les mois d'un résident se suivent), filtré par campagne, mois de loyer et recherche. */
export default function LoyersImpayes({ lignes, kpis, campagnes, mois, filters, urls }: Props) {
    const [relance, setRelance] = useState(false);
    const [recherche, setRecherche] = useState(filters.recherche);
    const minuterie = useRef<number | undefined>(undefined);
    /** Derniers filtres demandés : une saisie et un choix de filtre rapprochés ne s'annulent pas. */
    const demandes = useRef(filters);

    const appliquer = (valeurs: Partial<Filtres>) => {
        window.clearTimeout(minuterie.current);
        minuterie.current = undefined;
        demandes.current = { ...demandes.current, recherche: recherche.trim(), ...valeurs };
        router.get(urls.index, Object.fromEntries(Object.entries(demandes.current).filter(([, v]) => v)), { preserveState: true, preserveScroll: true, replace: true });
    };

    // Recherche côté serveur, lancée 400 ms après la dernière frappe.
    const rechercher = (valeur: string) => {
        setRecherche(valeur);
        window.clearTimeout(minuterie.current);
        minuterie.current = window.setTimeout(() => appliquer({ recherche: valeur.trim() }), 400);
    };
    useEffect(() => () => window.clearTimeout(minuterie.current), []);

    // Le champ suit les filtres renvoyés par le serveur, sauf pendant une saisie.
    useEffect(() => {
        demandes.current = filters;
        if (minuterie.current === undefined) setRecherche((saisie) => (saisie.trim() === filters.recherche ? saisie : filters.recherche));
    }, [filters]);

    const filtreActif = Boolean(filters.mois || filters.recherche);
    const reinitialiser = () => {
        setRecherche('');
        appliquer({ mois: '', recherche: '' });
    };

    return (
        <AdminLayout title="Loyers impayés">
            <PageHeader
                title="Loyers impayés"
                actions={
                    (campagnes.length > 0 || urls.relances) && (
                        <>
                            {/* Les mois proposés dépendent de la campagne : en changer remet « Tous les mois ». */}
                            {campagnes.length > 0 && <ChoixCampagne campagnes={campagnes} valeur={filters.campagne} onChange={(valeur) => appliquer({ campagne: valeur, mois: '' })} />}
                            {urls.relances && (
                                <Button variant="secondary" size="sm" className="h-10 px-4" onClick={() => setRelance(true)}>
                                    <Send {...ICON} aria-hidden /> Relancer les impayés
                                </Button>
                            )}
                        </>
                    )
                }
            />

            <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
                <StatCard tone="amber" label="Montant impayé" value={fcfa(kpis.montant)} extra={`${nombre(kpis.loyers)} loyer(s)`} />
                <StatCard tone="red" label="Loyers en retard" value={nombre(kpis.en_retard)} />
                <StatCard tone="blue" label="Résidents concernés" value={nombre(kpis.residents)} />
            </div>

            <section className="mt-6">
                <DataTable
                    columns={COLONNES}
                    data={lignes}
                    rowKey={(r) => r.id}
                    toolbar={
                        <>
                            <div className="flex flex-1 flex-col gap-2 sm:flex-row sm:flex-wrap sm:items-center">
                                <div className="w-full sm:w-64">
                                    <Input
                                        type="search"
                                        value={recherche}
                                        onChange={(event) => rechercher(event.target.value)}
                                        placeholder="Nom, matricule, chambre…"
                                        aria-label="Rechercher un résident par nom, prénoms, matricule, téléphone ou logement"
                                        maxLength={100}
                                        icon={<Search />}
                                        className="h-9 text-[13px]"
                                    />
                                </div>
                                <Select value={filters.mois || TOUS} onValueChange={(valeur) => appliquer({ mois: valeur === TOUS ? '' : valeur })}>
                                    <SelectTrigger className="h-9 w-full text-[13px] sm:w-44" aria-label="Filtrer par mois de loyer impayé">
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        <SelectItem value={TOUS}>Tous les mois</SelectItem>
                                        {mois.map((item) => (
                                            <SelectItem key={item.value} value={item.value}>
                                                {item.label}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                            </div>
                            {filtreActif && (
                                <Button variant="ghost" size="sm" className="h-9" onClick={reinitialiser}>
                                    <X className="size-4" aria-hidden /> Réinitialiser
                                </Button>
                            )}
                        </>
                    }
                    emptyMessage={
                        <span className="flex flex-col items-center gap-2">
                            <CircleCheck {...ICON} aria-hidden />
                            {filtreActif ? 'Aucun loyer impayé ne correspond à cette recherche ou à ce mois.' : 'Aucun loyer impayé.'}
                        </span>
                    }
                />
            </section>

            {urls.relances && <RelanceDialog open={relance} onClose={() => setRelance(false)} url={urls.relances} />}
        </AdminLayout>
    );
}
