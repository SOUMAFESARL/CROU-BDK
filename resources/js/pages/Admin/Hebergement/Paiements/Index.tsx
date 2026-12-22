import { Link, router } from '@inertiajs/react';
import { CalendarDays, Check, Download, Eye, Plus, Printer, Search, Send, Undo2, Wallet, X } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { DataTable, type DataTableColumn } from '@/components/data-table/data-table';
import { RowAction, RowActions } from '@/components/data-table/row-action';
import { ConfirmDialog } from '@/components/feedback/confirm-dialog';
import { AdminLayout } from '@/components/layout/admin-layout';
import { ICON } from '@/components/layout/app-sidebar';
import { type CalendrierLoyers, CalendrierLoyersOnglet } from '@/components/paiements/calendrier-loyers';
import { NouveauPaiementDialog, type OptionTypePaiement } from '@/components/paiements/nouveau-paiement-dialog';
import { RelanceDialog } from '@/components/paiements/relance-dialog';
import { type CampagneOption, ChoixCampagne, fcfa, libelleLogement, MOIS, TypePaiementBadge } from '@/components/paiements/shared';
import { Button, buttonVariants } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { PageHeader } from '@/components/ui/page-header';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { StatCard } from '@/components/ui/stat-card';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { colonnesNomPrenoms } from '@/components/etudiant/colonnes-nom';
import { dateFr, nombre } from '@/lib/text';
import { cn } from '@/lib/utils';
import type { Paginated } from '@/types/global';

type Paiement = {
    id: string;
    numero: string | null;
    resident: string | null;
    nom: string | null;
    prenoms: string | null;
    telephone: string | null;
    residence: string | null;
    batiment: string | null;
    chambre: string | null;
    lit: number | null;
    mois: string | null;
    montant: number;
    type: string;
    type_code: string;
    statut: string;
    statut_label: string;
    date_paiement: string | null;
    /** `recu` : reçu PDF, unique pour les types de paiement enregistrés ensemble. */
    urls: { show: string | null; recu: string | null; valider: string | null; annuler: string | null };
};

type Filtres = { campagne: string; residence: string; statut: string; mois: string; recherche: string };

type Props = {
    paiements: Paginated<Paiement>;
    /** Aucune pénalité de retard ne s'applique : `prochaine_echeance` vient du calendrier des loyers de la campagne. */
    kpis: { total_encaisse: number; taux_recouvrement: number; impayes: number; prochaine_echeance: { date: string; mois: string } | null; nombre_paiements: number; nombre_retard: number };
    residences: { id: string; name: string }[];
    /** Types de paiement actifs (Paramétrage hébergement › Types de paiement). */
    typesPaiement: OptionTypePaiement[];
    /** Campagnes, de la plus récente à la plus ancienne ; la page affiche celle de `filters.campagne` (ou `toutes`). */
    campagnes: CampagneOption[];
    filters: Filtres;
    /** Onglet ouvert (`?onglet=calendrier` après l'enregistrement du calendrier). */
    onglet: 'paiements' | 'calendrier';
    /** Calendrier des loyers de la campagne affichée (null pour « Toutes les campagnes »). */
    calendrier: CalendrierLoyers | null;
    urls: { index: string; export: string | null; store: string | null; recherche: string | null; quittance: string | null; relances: string | null; impayes: string | null; remboursements: string | null; calendrier: string | null };
};

const TOUS = 'tous';
const STATUTS = [
    { value: 'valide', label: 'Payé' },
    { value: 'en_attente', label: 'En attente' },
    { value: 'annule', label: 'Annulé' },
];

/** Les 24 derniers mois au format `aaaa-mm` (filtre « Mois » de l'action `index`). */
const moisRecents = () => {
    const maintenant = new Date();
    return Array.from({ length: 24 }, (_, index) => {
        const date = new Date(maintenant.getFullYear(), maintenant.getMonth() - index, 1);
        const mois = String(date.getMonth() + 1).padStart(2, '0');
        return { value: `${date.getFullYear()}-${mois}`, label: `${MOIS[date.getMonth()].label} ${date.getFullYear()}` };
    });
};

type Action = { type: 'valider' | 'annuler'; paiement: Paiement } | null;

/** Paiements des loyers (remplace `vie_residentielle/paiement/index.blade.php`). */
export default function PaiementsIndex({ paiements, kpis, residences, typesPaiement, campagnes, filters, onglet, calendrier, urls }: Props) {
    const [ongletActif, setOngletActif] = useState<string>(onglet);
    const [nouveau, setNouveau] = useState(false);
    const [relance, setRelance] = useState(false);
    const [action, setAction] = useState<Action>(null);
    const [traitement, setTraitement] = useState(false);
    const mois = moisRecents();
    if (filters.mois && !mois.some((item) => item.value === filters.mois)) mois.push({ value: filters.mois, label: filters.mois });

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
    const filtrer = (cle: keyof Filtres, valeur: string) => appliquer({ [cle]: valeur === TOUS ? '' : valeur });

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

    // « Réinitialiser » vide la recherche et les filtres de la liste, pas la campagne choisie.
    const filtreActif = Boolean(filters.residence || filters.statut || filters.mois || filters.recherche);
    const reinitialiser = () => {
        setRecherche('');
        appliquer({ residence: '', statut: '', mois: '', recherche: '' });
    };
    const campagne = campagnes.find((item) => item.id === filters.campagne) ?? null;
    const periode = campagne ? `Campagne ${campagne.libelle}` : 'Toutes les campagnes';

    const confirmer = () => {
        const url = action && action.paiement.urls[action.type];
        if (!url) return;
        router.post(url, {}, {
            preserveScroll: true,
            onStart: () => setTraitement(true),
            onFinish: () => {
                setTraitement(false);
                setAction(null);
            },
        });
    };

    const colonnes: DataTableColumn<Paiement>[] = [
        ...colonnesNomPrenoms<Paiement>((p) => (p.resident ? p : null), { sous: (p) => p.telephone ?? '—', absent: 'N/A' }),
        {
            key: 'logement',
            header: 'Logement',
            cell: (p) => {
                // Chambre et lit seulement ; le logement complet figure sur la fiche du paiement.
                const logement = libelleLogement({ chambre: p.chambre, lit: p.lit });
                return logement ? <p className="whitespace-nowrap">{logement}</p> : <span className="text-muted">—</span>;
            },
        },
        { key: 'type', header: 'Type', cell: (p) => <TypePaiementBadge code={p.type_code} label={p.type} /> },
        { key: 'mois', header: 'Mois', cell: (p) => (p.mois ? <span className="line-clamp-2 max-w-48 capitalize">{p.mois}</span> : <span className="text-muted">—</span>) },
        {
            key: 'date',
            header: 'Date de paiement',
            className: 'whitespace-nowrap',
            cell: (p) =>
                p.date_paiement ? (
                    <>
                        {dateFr(p.date_paiement)}
                        <p className="text-xs text-muted">{p.date_paiement.slice(11, 16)}</p>
                    </>
                ) : (
                    <span className="text-muted">—</span>
                ),
        },
        {
            key: 'actions',
            header: <span className="sr-only">Actions</span>,
            className: 'text-right',
            cell: (p) => (
                <RowActions>
                    {p.urls.valider && <RowAction label="Valider le paiement" icon={Check} tone="success" onClick={() => setAction({ type: 'valider', paiement: p })} />}
                    {p.urls.annuler && <RowAction label="Annuler le paiement" icon={X} tone="danger" onClick={() => setAction({ type: 'annuler', paiement: p })} />}
                    {p.urls.recu && <RowAction label="Imprimer le reçu" icon={Printer} href={p.urls.recu} newTab />}
                    {p.urls.show && <RowAction label="Voir le détail" icon={Eye} href={p.urls.show} tone="view" />}
                </RowActions>
            ),
        },
    ];

    return (
        <AdminLayout title="Paiements des loyers">
            <PageHeader
                title="Paiements des loyers"
                aside={
                    urls.store &&
                    urls.recherche && (
                        <Button size="sm" className="h-10 px-4" onClick={() => setNouveau(true)}>
                            <Plus {...ICON} aria-hidden /> Nouveau paiement
                        </Button>
                    )
                }
                actions={
                    (urls.remboursements || urls.relances || campagnes.length > 0) && (
                        <>
                            {/* Les indicateurs et la liste des paiements portent sur la campagne choisie : en haut à gauche des KPI. */}
                            {campagnes.length > 0 && <ChoixCampagne campagnes={campagnes} valeur={filters.campagne} onChange={(valeur) => filtrer('campagne', valeur)} />}
                            {urls.remboursements && (
                                <Link href={urls.remboursements} className={cn(buttonVariants({ variant: 'secondary', size: 'sm' }), 'h-10 px-4')}>
                                    <Undo2 {...ICON} aria-hidden /> Remboursement de caution
                                </Link>
                            )}
                            {urls.relances && (
                                <Button variant="secondary" size="sm" className="h-10 px-4" onClick={() => setRelance(true)}>
                                    <Send {...ICON} aria-hidden /> Relancer les impayés
                                </Button>
                            )}
                        </>
                    )
                }
            />

            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-4">
                <StatCard tone="green" label="Total encaissé" value={fcfa(kpis.total_encaisse)} />
                <StatCard tone="blue" label="Taux de recouvrement" value={`${nombre(kpis.taux_recouvrement, 2)} %`} highlight={kpis.taux_recouvrement < 95} />
                <StatCard tone="amber" label="Impayés" value={fcfa(kpis.impayes)} extra={`${nombre(kpis.nombre_retard)} loyer(s) en retard`} highlight={kpis.nombre_retard > 0} href={urls.impayes} />
                <StatCard
                    tone="plum"
                    label="Prochaine échéance"
                    value={kpis.prochaine_echeance ? dateFr(kpis.prochaine_echeance.date) : '—'}
                    extra={kpis.prochaine_echeance ? `Loyer de ${kpis.prochaine_echeance.mois}` : calendrier ? 'Calendrier non configuré' : 'Choisissez une campagne'}
                    highlight={calendrier !== null && !calendrier.configure}
                />
            </div>

            <Tabs value={ongletActif} onValueChange={setOngletActif} className="mt-6">
                <TabsList aria-label="Paiements">
                    <TabsTrigger value="paiements">
                        <Wallet {...ICON} aria-hidden /> Paiements
                    </TabsTrigger>
                    <TabsTrigger value="calendrier">
                        <CalendarDays {...ICON} aria-hidden /> Calendrier des loyers
                    </TabsTrigger>
                </TabsList>
                <TabsContent value="calendrier">
                    <CalendrierLoyersOnglet calendrier={calendrier} url={urls.calendrier} />
                </TabsContent>
                <TabsContent value="paiements">
                    <section>
                        <div className="mb-3 flex items-baseline justify-between gap-3">
                            <div>
                                <h2 className="text-base font-medium text-gray-900">Liste des paiements</h2>
                                <p className="text-xs text-muted">{periode}</p>
                            </div>
                            <span className="text-sm text-muted">{nombre(paiements.total)} paiement(s)</span>
                        </div>
                        <DataTable
                            columns={colonnes}
                            data={paiements}
                            rowKey={(p) => p.id}
                            toolbar={
                                <>
                                    <div className="flex flex-1 flex-col gap-2 sm:flex-row sm:flex-wrap sm:items-center">
                                        <div className="w-full sm:w-64">
                                            <Input
                                                type="search"
                                                value={recherche}
                                                onChange={(event) => rechercher(event.target.value)}
                                                placeholder="Nom, prénoms, n° quittance…"
                                                title="Nom, prénoms, n° de quittance ou n° de paiement"
                                                aria-label="Rechercher un paiement par nom, prénoms, n° de quittance ou n° de paiement"
                                                maxLength={100}
                                                icon={<Search />}
                                                className="h-9 text-[13px]"
                                            />
                                        </div>
                                        <Select value={filters.residence || TOUS} onValueChange={(valeur) => filtrer('residence', valeur)}>
                                            <SelectTrigger className="h-9 w-full text-[13px] sm:w-44" aria-label="Filtrer par cité">
                                                <SelectValue />
                                            </SelectTrigger>
                                            <SelectContent>
                                                <SelectItem value={TOUS}>Toutes les cités</SelectItem>
                                                {residences.map((residence) => (
                                                    <SelectItem key={residence.id} value={residence.id}>
                                                        {residence.name}
                                                    </SelectItem>
                                                ))}
                                            </SelectContent>
                                        </Select>
                                        <Select value={filters.statut || TOUS} onValueChange={(valeur) => filtrer('statut', valeur)}>
                                            <SelectTrigger className="h-9 w-full text-[13px] sm:w-36" aria-label="Filtrer par statut">
                                                <SelectValue />
                                            </SelectTrigger>
                                            <SelectContent>
                                                <SelectItem value={TOUS}>Tous les statuts</SelectItem>
                                                {STATUTS.map((statut) => (
                                                    <SelectItem key={statut.value} value={statut.value}>
                                                        {statut.label}
                                                    </SelectItem>
                                                ))}
                                            </SelectContent>
                                        </Select>
                                        <Select value={filters.mois || TOUS} onValueChange={(valeur) => filtrer('mois', valeur)}>
                                            <SelectTrigger className="h-9 w-full text-[13px] sm:w-36" aria-label="Filtrer par mois de paiement">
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
                                    <div className="flex shrink-0 gap-2">
                                        {filtreActif && (
                                            <Button variant="ghost" size="sm" className="h-9" onClick={reinitialiser}>
                                                <X className="size-4" aria-hidden /> Réinitialiser
                                            </Button>
                                        )}
                                        {urls.export && (
                                            <a href={urls.export} title="Export CSV" className={cn(buttonVariants({ variant: 'outline', size: 'sm' }), 'h-10 px-4')}>
                                                <Download {...ICON} aria-hidden /> Exporter
                                            </a>
                                        )}
                                    </div>
                                </>
                            }
                            emptyMessage={
                                <span className="flex flex-col items-center gap-2">
                                    <Wallet {...ICON} aria-hidden />
                                    {filtreActif ? 'Aucun paiement ne correspond à cette recherche ou à ces filtres.' : campagne ? 'Aucun paiement enregistré pour cette campagne.' : 'Aucun paiement enregistré.'}
                                </span>
                            }
                        />
                    </section>
                </TabsContent>
            </Tabs>

            {urls.store && urls.recherche && <NouveauPaiementDialog open={nouveau} onClose={() => setNouveau(false)} urlStore={urls.store} urlRecherche={urls.recherche} urlQuittance={urls.quittance} types={typesPaiement} />}
            {urls.relances && <RelanceDialog open={relance} onClose={() => setRelance(false)} url={urls.relances} nombreRetard={kpis.nombre_retard} />}

            <ConfirmDialog
                open={action !== null}
                onOpenChange={(ouvert) => !ouvert && setAction(null)}
                title={action?.type === 'valider' ? 'Valider ce paiement ?' : 'Annuler ce paiement ?'}
                description={
                    action && (
                        <>
                            {action.paiement.resident ?? 'Résident inconnu'} · <strong className="font-medium text-gray-900">{fcfa(action.paiement.montant)}</strong>
                            {action.type === 'valider' ? '. Le paiement sera marqué comme payé à la date du jour.' : '. Le paiement sera marqué comme annulé.'}
                        </>
                    )
                }
                confirmLabel={action?.type === 'valider' ? 'Valider le paiement' : 'Annuler le paiement'}
                confirmIcon={action?.type === 'valider' ? <Check className="size-4" aria-hidden /> : <X className="size-4" aria-hidden />}
                danger={action?.type === 'annuler'}
                processing={traitement}
                onConfirm={confirmer}
            />
        </AdminLayout>
    );
}
