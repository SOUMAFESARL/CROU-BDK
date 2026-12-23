import { Link, router } from '@inertiajs/react';
import { Building, Building2, CircleDot, Search, X } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { DataTable, type DataTableColumn } from '@/components/data-table/data-table';
import { MenuExport, type ExportsListe } from '@/components/data-table/menu-export';
import { BoutonFiltres, ChoixFiltre, TiroirFiltres, type OptionFiltre } from '@/components/data-table/tiroir-filtres';
import { nombre } from '@/components/reporting/report-charts';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import type { Paginated } from '@/types/global';

/** Un dossier de remboursement de caution (`RemboursementReportingService::affichage`). */
export type LigneRemboursement = {
    id: string;
    reference: string;
    date_sortie: string;
    resident: string;
    matricule: string;
    cite: string;
    batiment: string;
    /** « Chambre 101 », chambre quittée. */
    logement: string;
    /** Montants du décompte de sortie : null tant que l’état des lieux n’est pas fait. */
    caution: number | null;
    retenues: number | null;
    a_rembourser: number | null;
    verse: number | null;
    date_versement: string;
    /** Étape regroupée (`RemboursementCautionController::GROUPES`). */
    etape: 'en_attente' | 'a_valider' | 'a_verser' | 'rembourse' | 'clos' | string;
    etape_label: string;
    /** Statut précis quand l’étape en regroupe plusieurs (« Demande rejetée »…). */
    precision: string | null;
    /** Dossier de l’étudiant, si l’agent peut l’ouvrir. */
    lien: string | null;
};

/** Valeurs des filtres (`RemboursementReportingService::filtresEtOptions`), envoyées préfixées de `rb_` dans l’URL. */
type Filtres = {
    recherche: string;
    residence: string;
    batiment: string;
    etape: string;
};

export type RemboursementsProps = {
    liste: Paginated<LigneRemboursement>;
    filtres: Filtres;
    options: { cites: OptionFiltre[]; batiments: OptionFiltre[]; etapes: OptionFiltre[] };
    exports: ExportsListe;
};

/** Préfixe des paramètres de la liste (`RemboursementReportingService::PREFIXE`) : la liste des paiements utilise les mêmes noms. */
const PREFIXE = 'rb_';

const COULEURS_ETAPE: Record<string, 'success' | 'warning' | 'neutral' | 'info'> = {
    en_attente: 'neutral',
    a_valider: 'info',
    a_verser: 'warning',
    rembourse: 'success',
    clos: 'neutral',
};

const montant = (valeur: number | null) => (valeur === null ? '—' : `${nombre.format(valeur)} F CFA`);

const colonnes: DataTableColumn<LigneRemboursement>[] = [
    { key: 'date_sortie', header: 'Sortie', className: 'tabular-nums', cell: (ligne) => ligne.date_sortie },
    { key: 'reference', header: 'Référence', className: 'tabular-nums', cell: (ligne) => ligne.reference },
    {
        key: 'resident',
        header: 'Résident',
        cell: (ligne) => (
            <div className="flex flex-col">
                {ligne.lien ? (
                    <Link href={ligne.lien} className="font-medium text-primary hover:underline">
                        {ligne.resident}
                    </Link>
                ) : (
                    <span className="font-medium text-gray-900">{ligne.resident}</span>
                )}
                <span className="text-xs text-muted">{ligne.matricule}</span>
            </div>
        ),
    },
    {
        key: 'logement',
        header: 'Logement quitté',
        cell: (ligne) => (
            <div className="flex flex-col">
                <span className="font-medium text-gray-900">{ligne.logement}</span>
                {[ligne.batiment, ligne.cite].some((part) => part !== '—') && (
                    <span className="text-xs text-muted">{[ligne.batiment, ligne.cite].filter((part) => part !== '—').join(' · ')}</span>
                )}
            </div>
        ),
    },
    { key: 'caution', header: 'Caution', className: 'text-right tabular-nums whitespace-nowrap', cell: (ligne) => montant(ligne.caution) },
    { key: 'retenues', header: 'Retenues', className: 'text-right tabular-nums whitespace-nowrap', cell: (ligne) => montant(ligne.retenues) },
    {
        key: 'a_rembourser',
        header: 'À rembourser',
        className: 'text-right tabular-nums whitespace-nowrap',
        cell: (ligne) => <span className="font-medium text-gray-900">{montant(ligne.a_rembourser)}</span>,
    },
    {
        key: 'verse',
        header: 'Versé',
        className: 'text-right tabular-nums whitespace-nowrap',
        cell: (ligne) => (
            <div className="flex flex-col items-end">
                <span className="font-medium text-gray-900">{montant(ligne.verse)}</span>
                {ligne.date_versement !== '—' && <span className="text-xs text-muted">le {ligne.date_versement}</span>}
            </div>
        ),
    },
    {
        key: 'etape',
        header: 'Étape',
        cell: (ligne) => (
            <div className="flex flex-col items-start gap-0.5">
                <Badge variant={COULEURS_ETAPE[ligne.etape] ?? 'neutral'}>{ligne.etape_label}</Badge>
                {ligne.precision && <span className="text-xs text-muted">{ligne.precision}</span>}
            </div>
        ),
    },
];

/** Filtres rangés dans le tiroir (la recherche reste dans la barre de la liste). */
const FILTRES_TIROIR = ['residence', 'batiment', 'etape'] as const;
const VIDES: Filtres = { recherche: '', residence: '', batiment: '', etape: '' };

/**
 * Onglet « Détail des remboursements » du rapport Loyers et paiements (modèle : « Détail des paiements ») : dossiers de
 * remboursement de caution de la campagne affichée, à toutes les étapes, filtres côté serveur (seule la liste est
 * rechargée, la campagne est conservée) et exports Excel / PDF des dossiers filtrés. Consultation seule : les dossiers
 * se traitent sur la page Paiements › « Remboursement de caution ».
 */
export function ListeRemboursements({ remboursements, campagne }: { remboursements: RemboursementsProps; campagne: string }) {
    const { liste, filtres, options, exports } = remboursements;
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
            {
                ...Object.fromEntries(Object.entries(suivants).filter(([, value]) => value !== '').map(([cle, value]) => [PREFIXE + cle, value])),
                campagne,
                onglet: 'remboursements',
            },
            { only: ['remboursements'], preserveState: true, preserveScroll: true, replace: true },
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
                columns={colonnes}
                data={liste}
                rowKey={(ligne) => ligne.id}
                emptyMessage={actifs ? 'Aucun remboursement ne correspond à ces filtres.' : 'Aucun remboursement de caution pour cette campagne.'}
                toolbar={
                    <div className="flex w-full flex-col gap-3 sm:flex-row sm:flex-wrap sm:items-center">
                        <div className="w-full sm:max-w-72">
                            <Input
                                type="search"
                                value={recherche}
                                onChange={(event) => setRecherche(event.target.value)}
                                placeholder="Nom, matricule, référence…"
                                aria-label="Rechercher un remboursement par nom, matricule, téléphone, référence du dossier ou du versement"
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
                sujet="Liste des remboursements"
                actifs={nombreFiltres}
                onEffacer={() => appliquer(Object.fromEntries(FILTRES_TIROIR.map((cle) => [cle, ''])))}
                voir={`Voir ${nombre.format(liste.total)} remboursement${liste.total > 1 ? 's' : ''}`}
            >
                {plusieursCites && (
                    <ChoixFiltre id="filtre-rb-residence" valeur={filtres.residence} onChange={choisir('residence')} label="Cité" tous="Toutes les cités" options={options.cites} icone={Building2} />
                )}
                {/* Bâtiment : seulement une fois la cité choisie (ou d'emblée avec une seule cité). */}
                {options.batiments.length > 0 ? (
                    <ChoixFiltre id="filtre-rb-batiment" valeur={filtres.batiment} onChange={choisir('batiment')} label="Bâtiment" tous="Tous les bâtiments" options={options.batiments} icone={Building} />
                ) : (
                    plusieursCites && !filtres.residence && <p className="text-xs text-muted">Choisissez une cité pour filtrer par bâtiment.</p>
                )}
                <ChoixFiltre id="filtre-rb-etape" valeur={filtres.etape} onChange={choisir('etape')} label="Étape" tous="Toutes les étapes" options={options.etapes} icone={CircleDot} />
            </TiroirFiltres>
        </>
    );
}
