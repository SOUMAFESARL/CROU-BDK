 import { Link, router } from '@inertiajs/react';
import { CalendarCheck, CalendarDays, CalendarX2, ChevronDown, CircleDot, Eye, PauseCircle, Pencil, PlayCircle, Plus, Search, SlidersHorizontal, Trash2, X } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import type { Volet } from '@/components/campagnes/criteres';
import { CloturerCampagneDialog } from '@/components/campagnes/cloturer-campagne-dialog';
import { CampagneDetailsSheet, EtatCampagneBadge, StatutCampagneBadge } from '@/components/campagnes/details-sheet';
import { OngletsCampagnesAdmissions } from '@/components/campagnes/onglets-campagnes-admissions';
import { SuspendreCampagneDialog } from '@/components/campagnes/suspendre-campagne-dialog';
import { ETATS_CAMPAGNE, formatDate, nomCampagne, STATUTS_CAMPAGNE, typeCampagne, type CampagneItem, type CampagnesProps, type FiltreCampagne, type FiltreCloture, type StatutCampagne } from '@/components/campagnes/types';
import { DataTable, type DataTableColumn } from '@/components/data-table/data-table';
import { ConfirmDialog } from '@/components/feedback/confirm-dialog';
import { AdminLayout } from '@/components/layout/admin-layout';
import { ICON } from '@/components/layout/app-sidebar';
import { Badge } from '@/components/ui/badge';
import { Button, buttonVariants } from '@/components/ui/button';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuSeparator, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { Input } from '@/components/ui/input';
import { PageHeader } from '@/components/ui/page-header';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { StatCard, type KpiTone } from '@/components/ui/stat-card';
import { cn } from '@/lib/utils';

const FILTRES: { filtre: FiltreCampagne; label: string; titre: string; stat: keyof CampagnesProps['stats']; tone: KpiTone }[] = [
    { filtre: 'tous', label: 'Toutes les campagnes', titre: 'Toutes les campagnes', stat: 'total', tone: 'blue' },
    { filtre: 'active', label: 'Actives', titre: 'Campagnes actives', stat: 'active', tone: 'green' },
    { filtre: 'planifier', label: 'Planifiées', titre: 'Campagnes planifiées', stat: 'planifier', tone: 'plum' },
    { filtre: 'terminer', label: 'Terminées', titre: 'Campagnes terminées', stat: 'terminer', tone: 'amber' },
];

/** Liste des campagnes d'admission et de réadmission (remplace la vue Blade `campagnes.blade.php`). */
export default function CampagnesIndex({ campagnes, stats, etat, filters, annees, motifsCloture, urls }: CampagnesProps) {
    // Identifiant seulement : le panneau suit les données rechargées (ex. lien de demande masqué depuis le panneau).
    const [detailsId, setDetailsId] = useState<string | null>(null);
    const details = campagnes.data.find((campagne) => campagne.id === detailsId) ?? null;
    const setDetails = (campagne: CampagneItem | null) => setDetailsId(campagne?.id ?? null);
    const [suppression, setSuppression] = useState<CampagneItem | null>(null);
    const [suspension, setSuspension] = useState<CampagneItem | null>(null);
    const [reprise, setReprise] = useState<CampagneItem | null>(null);
    const [cloture, setCloture] = useState<CampagneItem | null>(null);
    const [traitement, setTraitement] = useState(false);
    const filtre = FILTRES.find((item) => item.filtre === etat) ?? FILTRES[0];
    const [recherche, setRecherche] = useState(filters.q);
    const premierRendu = useRef(true);
    // Rechargement de la liste en cours (indicateur, recherche, année, statut) : le tableau s'estompe le temps de la réponse.
    const [chargement, setChargement] = useState(false);
    const suiviChargement = { onStart: () => setChargement(true), onFinish: () => setChargement(false) };

    // Recherche, année universitaire et état de la campagne côté serveur (retour en page 1, période de dépôt
    // conservée par le segment de l'URL).
    type Valeurs = { q: string; annee: string; cloture: FiltreCloture };
    const courants: Valeurs = { q: recherche, annee: filters.annee, cloture: filters.cloture };
    const appliquer = (valeurs: Valeurs, chemin = window.location.pathname) => {
        const parametres: Record<string, string> = {};
        if (valeurs.q.trim() !== '') parametres.q = valeurs.q.trim();
        if (valeurs.annee !== '') parametres.annee = valeurs.annee;
        if (valeurs.cloture !== '') parametres.cloture = valeurs.cloture;
        router.get(chemin, parametres, { preserveState: true, preserveScroll: true, replace: true, ...suiviChargement });
    };
    // Les URL des périodes de dépôt portent déjà les autres filtres : on ne garde que leur chemin.
    const cheminStatut = (statut: FiltreCampagne) => urls.filtres[statut].split('?')[0];

    // Recherche lancée 350 ms après la dernière frappe.
    useEffect(() => {
        if (premierRendu.current) {
            premierRendu.current = false;
            return;
        }
        if (recherche.trim() === filters.q) return;
        const minuteur = window.setTimeout(() => appliquer(courants), 350);
        return () => window.clearTimeout(minuteur);
    }, [recherche]);

    const filtreActif = filters.q !== '' || filters.annee !== '' || filters.cloture !== '' || filtre.filtre !== 'tous';

    const colonnes: DataTableColumn<CampagneItem>[] = [
        {
            key: 'campagne',
            header: 'Campagne',
            cell: (campagne) => (
                <div className="min-w-44">
                    <p className="font-medium whitespace-nowrap text-gray-900">{nomCampagne(campagne)}</p>
                    {campagne.libelle && <p className="text-xs text-muted tabular-nums">Année {campagne.annee}</p>}
                    {campagne.description && <p className="line-clamp-1 max-w-72 text-xs text-muted">{campagne.description}</p>}
                </div>
            ),
        },
        { key: 'type', header: 'Type', cell: (campagne) => <Badge variant="success">{typeCampagne(campagne.conditions)}</Badge> },
        {
            key: 'statut',
            header: 'Période de dépôt',
            cell: (campagne) => (
                <div className="min-w-36">
                    <div className="flex flex-wrap gap-1">
                        <StatutCampagneBadge statut={campagne.statut} />
                        {campagne.suspension && <Badge variant="danger">Suspendue</Badge>}
                    </div>
                    <p className="mt-1 text-xs whitespace-nowrap text-muted tabular-nums">
                        {formatDate(campagne.periode_debut)} <span aria-hidden>→</span>
                        <span className="sr-only">au</span> {formatDate(campagne.periode_fin)}
                    </p>
                </div>
            ),
        },
        {
            key: 'etat',
            header: 'État de la campagne',
            cell: (campagne) => (
                <div className="min-w-36">
                    <EtatCampagneBadge cloturee={campagne.cloturee} />
                    {campagne.cloture ? (
                        <p className="mt-1 text-xs whitespace-nowrap text-muted tabular-nums">Clôturée le {formatDate(campagne.cloture.date)}</p>
                    ) : campagne.date_echeance_contrat && (
                        <p className="mt-1 text-xs whitespace-nowrap text-muted tabular-nums">
                            {campagne.cloturee ? 'Contrats échus le' : 'Contrats jusqu’au'} {formatDate(campagne.date_echeance_contrat)}
                        </p>
                    )}
                </div>
            ),
        },
        {
            key: 'criteres',
            header: 'Critères',
            cell: (campagne) => {
                // Appliqués seulement si les critères de chaque volet ouvert par la campagne sont en vigueur.
                const etats = (['admission', 'readmission'] as Volet[]).map((volet) => campagne.criteres_etat[volet]).filter(Boolean);
                const appliques = etats.length > 0 && etats.every((etat) => etat!.etat === 'en_vigueur');
                return <Badge variant={appliques ? 'success' : 'warning'}>{appliques ? 'Appliqués' : 'Non appliqués'}</Badge>;
            },
        },
        {
            key: 'residences',
            header: 'Résidences (places libres)',
            cell: (campagne) => <Puces valeurs={campagne.residences.map((residence) => `${residence.name} (${residence.places})`)} variant="success" />,
        },
        {
            key: 'actions',
            header: <span className="sr-only">Actions</span>,
            headClassName: 'w-28',
            className: 'text-right',
            cell: (campagne) => (
                <div className="flex justify-end">
                    {/* Non modal : les actions ouvrent un panneau ou une boîte de dialogue (pas de focus bloqué à la fermeture du menu). */}
                    <DropdownMenu modal={false}>
                        <DropdownMenuTrigger asChild>
                            <Button
                                size="sm"
                                className="h-9 border border-primary/30 bg-soft px-3 text-primary hover:bg-primary hover:text-white data-[state=open]:bg-primary data-[state=open]:text-white"
                                aria-label={`Gérer la campagne ${nomCampagne(campagne)}`}>
                                Gérer <ChevronDown {...ICON} aria-hidden />
                            </Button>
                        </DropdownMenuTrigger>
                        <DropdownMenuContent align="end" className="w-60">
                            <DropdownMenuItem className="cursor-pointer" onSelect={() => setDetails(campagne)}>
                                <Eye {...ICON} aria-hidden /> Voir le détail
                            </DropdownMenuItem>
                            {campagne.urls.criteres && (
                                <DropdownMenuItem className="cursor-pointer" onSelect={() => router.visit(campagne.urls.criteres!)}>
                                    <SlidersHorizontal {...ICON} aria-hidden /> Paramétrer les critères
                                </DropdownMenuItem>
                            )}
                            {campagne.urls.edit && (
                                <DropdownMenuItem className="cursor-pointer" onSelect={() => router.visit(campagne.urls.edit!)}>
                                    <Pencil {...ICON} aria-hidden /> Modifier la campagne
                                </DropdownMenuItem>
                            )}
                            {campagne.urls.suspendre && (
                                <DropdownMenuItem className="cursor-pointer" onSelect={() => setSuspension(campagne)}>
                                    <PauseCircle {...ICON} aria-hidden /> Suspendre la campagne
                                </DropdownMenuItem>
                            )}
                            {campagne.urls.reprendre && (
                                <DropdownMenuItem className="cursor-pointer" onSelect={() => setReprise(campagne)}>
                                    <PlayCircle {...ICON} aria-hidden /> Reprendre la campagne
                                </DropdownMenuItem>
                            )}
                            {campagne.urls.cloturer && (
                                <DropdownMenuItem className="cursor-pointer" onSelect={() => setCloture(campagne)}>
                                    <CalendarX2 {...ICON} aria-hidden /> Clôturer la campagne
                                </DropdownMenuItem>
                            )}
                            {campagne.urls.destroy && (
                                <>
                                    <DropdownMenuSeparator />
                                    <DropdownMenuItem variant="destructive" className="cursor-pointer" onSelect={() => setSuppression(campagne)}>
                                        <Trash2 {...ICON} aria-hidden /> Supprimer
                                    </DropdownMenuItem>
                                </>
                            )}
                        </DropdownMenuContent>
                    </DropdownMenu>
                </div>
            ),
        },
    ];

    const supprimer = () => {
        if (!suppression?.urls.destroy) return;
        router.delete(suppression.urls.destroy, {
            preserveScroll: true,
            onStart: () => setTraitement(true),
            onFinish: () => {
                setTraitement(false);
                setSuppression(null);
            },
        });
    };

    const reprendre = () => {
        if (!reprise?.urls.reprendre) return;
        router.patch(reprise.urls.reprendre, {}, {
            preserveScroll: true,
            onStart: () => setTraitement(true),
            onFinish: () => {
                setTraitement(false);
                setReprise(null);
            },
        });
    };

    return (
        <AdminLayout title="Campagnes">
            <PageHeader
                title="Campagnes"
                aside={
                    urls.create && (
                        <Link href={urls.create} className={cn(buttonVariants({ size: 'sm' }), 'h-10 px-4')}>
                            <Plus {...ICON} aria-hidden />
                            Nouvelle campagne
                        </Link>
                    )
                }
            />

            <OngletsCampagnesAdmissions actif="campagnes" urls={{ campagnes: urls.filtres.tous, admissions: urls.admissions, validees: urls.validees, definitives: urls.definitives }} />

            {/* Indicateurs par période de dépôt, qui servent aussi de filtres : le tableau n'affiche plus que leurs campagnes. */}
            <nav aria-label="Filtrer les campagnes par période de dépôt" className="grid grid-cols-2 gap-3 lg:grid-cols-4">
                {FILTRES.map((item) => (
                    <StatCard
                        key={item.filtre}
                        tone={item.tone}
                        label={item.label}
                        value={stats[item.stat] ?? 0}
                        selected={item.filtre === filtre.filtre}
                        onClick={() => router.visit(urls.filtres[item.filtre], { preserveState: true, preserveScroll: true, ...suiviChargement })}
                    />
                ))}
            </nav>

            <section
                aria-busy={chargement}
                className={cn('lignes-en-fondu mt-6 [&_table]:transition-opacity [&_table]:duration-200', chargement && '[&_table]:opacity-50')}
            >
                <div className="mb-3 flex items-baseline justify-between gap-3">
                    <h2 className="text-base font-medium text-gray-900">{filtre.titre}</h2>
                    <span className="text-sm text-muted">{campagnes.total} campagne(s)</span>
                </div>
                <DataTable
                    columns={colonnes}
                    data={campagnes}
                    rowKey={(campagne) => campagne.id}
                    emptyMessage={filters.q !== '' || filters.annee !== '' || filters.cloture !== '' ? 'Aucune campagne ne correspond à votre recherche.' : 'Aucune campagne trouvée pour ce filtre.'}
                    toolbar={
                        <div className="flex w-full flex-col gap-3 sm:flex-row sm:flex-wrap sm:items-center">
                            <div className="w-full sm:max-w-sm">
                                <Input
                                    type="search"
                                    value={recherche}
                                    onChange={(event) => setRecherche(event.target.value)}
                                    placeholder="Rechercher par libellé, année ou description…"
                                    aria-label="Rechercher une campagne"
                                    icon={<Search />}
                                    className="h-10"
                                />
                            </div>
                            <Select value={filters.annee || 'toutes'} onValueChange={(valeur) => appliquer({ ...courants, annee: valeur === 'toutes' ? '' : valeur })}>
                                <SelectTrigger aria-label="Filtrer par année universitaire" className="h-10 w-full sm:w-60">
                                    <CalendarDays {...ICON} className="text-muted" aria-hidden />
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="toutes">Toutes les années universitaires</SelectItem>
                                    {annees.map((annee) => (
                                        <SelectItem key={annee} value={annee}>
                                            {annee}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                            <Select
                                value={filtre.filtre}
                                onValueChange={(valeur) => appliquer(courants, cheminStatut(valeur as FiltreCampagne))}
                            >
                                <SelectTrigger aria-label="Filtrer par période de dépôt" className="h-10 w-full sm:w-60">
                                    <CircleDot {...ICON} className="text-muted" aria-hidden />
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="tous">Toutes les périodes de dépôt</SelectItem>
                                    {(Object.keys(STATUTS_CAMPAGNE) as StatutCampagne[]).map((statut) => (
                                        <SelectItem key={statut} value={statut}>
                                            {STATUTS_CAMPAGNE[statut].label}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                            <Select value={filters.cloture || 'tous'} onValueChange={(valeur) => appliquer({ ...courants, cloture: valeur === 'tous' ? '' : (valeur as FiltreCloture) })}>
                                <SelectTrigger aria-label="Filtrer par état de la campagne" className="h-10 w-full sm:w-48">
                                    <CalendarCheck {...ICON} className="text-muted" aria-hidden />
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="tous">Tous les états</SelectItem>
                                    <SelectItem value="en_cours">{ETATS_CAMPAGNE.en_cours.label}</SelectItem>
                                    <SelectItem value="cloturee">{ETATS_CAMPAGNE.cloturee.label}</SelectItem>
                                </SelectContent>
                            </Select>
                            {filtreActif && (
                                <Button
                                    variant="ghost"
                                    size="sm"
                                    className="h-10"
                                    onClick={() => {
                                        setRecherche('');
                                        appliquer({ q: '', annee: '', cloture: '' }, cheminStatut('tous'));
                                    }}
                                >
                                    <X className="size-4" aria-hidden />
                                    Réinitialiser
                                </Button>
                            )}
                        </div>
                    }
                />
            </section>

            <CampagneDetailsSheet campagne={details} onClose={() => setDetails(null)} />

            <SuspendreCampagneDialog campagne={suspension} onClose={() => setSuspension(null)} />

            <CloturerCampagneDialog campagne={cloture} motifs={motifsCloture} onClose={() => setCloture(null)} />

            <ConfirmDialog
                open={reprise !== null}
                onOpenChange={(ouvert) => !ouvert && setReprise(null)}
                title="Reprendre cette campagne ?"
                description={
                    reprise && (
                        <>
                            La suspension de « {nomCampagne(reprise)} » est levée : le lien « Faire une demande d’hébergement » suit de nouveau la période d’admission. Les
                            dates ne changent pas ; modifiez la campagne pour prolonger sa clôture si besoin.
                        </>
                    )
                }
                confirmLabel="Reprendre"
                confirmIcon={<PlayCircle className="size-4" aria-hidden />}
                processing={traitement}
                onConfirm={reprendre}
            />

            <ConfirmDialog
                open={suppression !== null}
                onOpenChange={(ouvert) => !ouvert && setSuppression(null)}
                title="Supprimer cette campagne ?"
                description={
                    suppression && (
                        <>
                            La campagne « {nomCampagne(suppression)} » ne sera plus proposée aux étudiants. Une campagne pour laquelle des demandes ont déjà été déposées
                            ne peut pas être supprimée.
                        </>
                    )
                }
                confirmLabel="Supprimer"
                confirmIcon={<Trash2 className="size-4" aria-hidden />}
                danger
                processing={traitement}
                onConfirm={supprimer}
            />
        </AdminLayout>
    );
}

/** Pastilles d'une cellule (résidences), avec « +n » au-delà. */
function Puces({ valeurs, reste = 0, variant }: { valeurs: string[]; reste?: number; variant: 'success' | 'info' }) {
    if (valeurs.length === 0) return <span className="text-muted">—</span>;

    return (
        <div className="flex max-w-80 flex-wrap gap-1">
            {valeurs.map((valeur, index) => (
                <Badge key={`${valeur}-${index}`} variant={variant}>
                    {valeur}
                </Badge>
            ))}
            {reste > 0 && <Badge variant="neutral">+{reste}</Badge>}
        </div>
    );
}
