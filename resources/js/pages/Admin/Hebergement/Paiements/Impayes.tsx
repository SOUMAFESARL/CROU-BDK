import { Link, router } from '@inertiajs/react';
import { ArrowLeft, CircleCheck, Search, X } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { DataTable, type DataTableColumn } from '@/components/data-table/data-table';
import { colonnesNomPrenoms, type NomPrenoms } from '@/components/etudiant/colonnes-nom';
import { AdminLayout } from '@/components/layout/admin-layout';
import { ICON } from '@/components/layout/app-sidebar';
import { type CampagneOption, ChoixCampagne, fcfa, libelleLogement } from '@/components/paiements/shared';
import { Badge } from '@/components/ui/badge';
import { Button, buttonVariants } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { PageHeader } from '@/components/ui/page-header';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { StatCard } from '@/components/ui/stat-card';
import { dateFr, nombre } from '@/lib/text';
import { cn } from '@/lib/utils';
import type { Paginated } from '@/types/global';

/** Résident ayant au moins un loyer impayé (`EtudiantPaiements::impayesDesResidents`). */
type ResidentImpaye = NomPrenoms & {
    id: string;
    matricule: string | null;
    telephone: string | null;
    residence: string | null;
    batiment: string | null;
    chambre: string | null;
    lit: number | null;
    mois: { cle: string; periode: string; montant: number; echeance: string | null; en_retard: boolean }[];
    en_retard: number;
    montant: number;
};

type Filtres = { campagne: string; mois: string; recherche: string };

type Props = {
    residents: Paginated<ResidentImpaye>;
    /** Indicateurs de la liste filtrée, toutes pages confondues. */
    kpis: { montant: number; residents: number; loyers: number; en_retard: number };
    campagnes: CampagneOption[];
    /** Mois de loyer (`aaaa-mm`) ayant au moins un impayé dans la campagne. */
    mois: { value: string; label: string }[];
    filters: Filtres;
    urls: { index: string; paiements: string | null };
};

const TOUS = 'tous';

const COLONNES: DataTableColumn<ResidentImpaye>[] = [
    ...colonnesNomPrenoms<ResidentImpaye>((r) => (r.nom || r.prenoms ? r : null), { sous: (r) => r.telephone ?? r.matricule ?? '—' }),
    {
        key: 'logement',
        header: 'Logement',
        cell: (r) => <div className="max-w-64 min-w-44">{libelleLogement(r) ?? <span className="text-muted">—</span>}</div>,
    },
    {
        key: 'mois',
        header: 'Mois impayés',
        cell: (r) => (
            <ul className="flex max-w-96 min-w-44 flex-wrap gap-1.5">
                {r.mois.map((m, index) => (
                    <li key={`${m.cle}-${index}`} title={`${fcfa(m.montant)}${m.echeance ? ` · échéance le ${dateFr(m.echeance)}` : ''}`}>
                        <Badge variant={m.en_retard ? 'danger' : 'warning'}>
                            {m.periode}
                            {!m.en_retard && m.echeance && ' · à échoir'}
                        </Badge>
                    </li>
                ))}
            </ul>
        ),
    },
    {
        key: 'montant',
        header: 'Montant dû',
        headClassName: 'text-right',
        className: 'text-right font-medium whitespace-nowrap text-gray-900 tabular-nums',
        cell: (r) => fcfa(r.montant),
    },
];

/** Paiements › Loyers impayés : un résident par ligne, filtré par campagne, mois de loyer et recherche. */
export default function LoyersImpayes({ residents, kpis, campagnes, mois, filters, urls }: Props) {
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
    const campagne = campagnes.find((item) => item.id === filters.campagne);
    const moisChoisi = mois.find((item) => item.value === filters.mois);
    const periode = [campagne ? `Campagne ${campagne.libelle}` : 'Toutes les campagnes', moisChoisi?.label].filter(Boolean).join(' · ');

    return (
        <AdminLayout title="Loyers impayés">
            <PageHeader
                title="Loyers impayés"
                aside={
                    urls.paiements && (
                        <Link href={urls.paiements} className={cn(buttonVariants({ variant: 'secondary', size: 'sm' }), 'h-10 px-4')}>
                            <ArrowLeft {...ICON} aria-hidden /> Paiements des loyers
                        </Link>
                    )
                }
                // Les mois proposés dépendent de la campagne : en changer remet « Tous les mois ».
                actions={campagnes.length > 0 && <ChoixCampagne campagnes={campagnes} valeur={filters.campagne} onChange={(valeur) => appliquer({ campagne: valeur, mois: '' })} />}
            />

            <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
                <StatCard tone="amber" label="Montant impayé" value={fcfa(kpis.montant)} extra={`${nombre(kpis.loyers)} loyer(s)`} />
                <StatCard tone="red" label="Loyers en retard" value={nombre(kpis.en_retard)} />
                <StatCard tone="blue" label="Résidents concernés" value={nombre(kpis.residents)} />
            </div>

            <section className="mt-6">
                <div className="mb-3 flex items-baseline justify-between gap-3">
                    <div>
                        <h2 className="text-base font-medium text-gray-900">Résidents ayant un loyer impayé</h2>
                        <p className="text-xs text-muted">{periode}</p>
                    </div>
                    <span className="text-sm text-muted">{nombre(residents.total)} résident(s)</span>
                </div>
                <DataTable
                    columns={COLONNES}
                    data={residents}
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
        </AdminLayout>
    );
}
