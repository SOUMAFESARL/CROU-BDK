import { Link, router } from '@inertiajs/react';
import { Building, Building2, CircleDot, Search, Smartphone, Tags, X } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { DataTable, type DataTableColumn } from '@/components/data-table/data-table';
import { MenuExport, type ExportsListe } from '@/components/data-table/menu-export';
import { BoutonFiltres, ChoixFiltre, TiroirFiltres, type OptionFiltre } from '@/components/data-table/tiroir-filtres';
import { PeriodeDepot } from '@/components/reporting/liste-demandes';
import { nombre } from '@/components/reporting/report-charts';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import type { Paginated } from '@/types/global';

/** Un paiement de la liste (`FinanceReportingService::affichage`). */
export type LignePaiement = {
    id: string;
    date: string;
    numero: string;
    resident: string;
    matricule: string;
    cite: string;
    batiment: string;
    /** « Chambre 101 · lit 2 », ou « — » sans chambre (paiement avant l’attribution). */
    logement: string;
    type: string;
    /** Nature du type (`FinanceReportingService::NATURES`) : loyers (loyer, avance), cautions ou autres frais. */
    nature: 'loyers' | 'cautions' | 'autres' | string;
    mois: string;
    canal: string;
    montant: number;
    statut: 'valide' | 'en_attente' | 'echoue' | 'annule' | 'rembourse' | string;
    statut_label: string;
    /** Dossier de l’étudiant, si l’agent peut l’ouvrir. */
    lien: string | null;
};

/** Valeurs des filtres (`FinanceReportingService::filtresEtOptions`). */
type Filtres = {
    recherche: string;
    residence: string;
    batiment: string;
    statut: string;
    type: string;
    canal: string;
    /** Période de paiement : type (PeriodeAffichee) et canevas précis. */
    date: string;
    date_repere: string;
};

export type PaiementsProps = {
    liste: Paginated<LignePaiement>;
    filtres: Filtres;
    options: {
        cites: OptionFiltre[];
        batiments: OptionFiltre[];
        statuts: OptionFiltre[];
        types: OptionFiltre[];
        canaux: OptionFiltre[];
        /** Canevas du type de période choisi, du plus récent au plus ancien (PeriodeAffichee::periodReferences). */
        reperes: { value: string; label: string }[];
    };
    exports: ExportsListe;
};

/** Couleur du type selon sa nature : loyer et avance (vert, une avance est un loyer payé d’avance), caution (orange), autres frais (gris). */
const COULEURS_TYPE: Record<string, 'success' | 'warning' | 'neutral'> = {
    loyers: 'success',
    cautions: 'warning',
    autres: 'neutral',
};

const colonnes: DataTableColumn<LignePaiement>[] = [
    { key: 'date', header: 'Date', className: 'tabular-nums', cell: (ligne) => ligne.date },
    { key: 'numero', header: 'N° de paiement', className: 'tabular-nums', cell: (ligne) => ligne.numero },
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
        header: 'Logement',
        cell: (ligne) => (
            <div className="flex flex-col">
                <span className="font-medium text-gray-900">{ligne.logement}</span>
                {[ligne.batiment, ligne.cite].some((part) => part !== '—') && (
                    <span className="text-xs text-muted">{[ligne.batiment, ligne.cite].filter((part) => part !== '—').join(' · ')}</span>
                )}
            </div>
        ),
    },
    { key: 'type', header: 'Type', cell: (ligne) => <Badge variant={COULEURS_TYPE[ligne.nature] ?? 'neutral'}>{ligne.type}</Badge> },
    { key: 'mois', header: 'Mois', cell: (ligne) => ligne.mois },
    { key: 'canal', header: 'Moyen de paiement', cell: (ligne) => ligne.canal },
    {
        key: 'montant',
        header: 'Montant',
        className: 'text-right tabular-nums whitespace-nowrap',
        cell: (ligne) => <span className="font-medium text-gray-900">{nombre.format(ligne.montant)} F CFA</span>,
    },
];

/** Filtres rangés dans le tiroir (la recherche et la période de paiement restent dans la barre de la liste). */
const FILTRES_TIROIR = ['residence', 'batiment', 'statut', 'type', 'canal'] as const;
const VIDES: Filtres = { recherche: '', residence: '', batiment: '', statut: '', type: '', canal: '', date: '', date_repere: '' };

/**
 * Onglet « Détail des paiements » du rapport Loyers et paiements (modèle : « Détail des demandes ») : paiements de la
 * campagne affichée, tous statuts, filtres côté serveur (seule la liste est rechargée, la campagne est conservée) et
 * exports Excel / PDF des paiements filtrés.
 */
export function ListePaiements({ paiements, campagne }: { paiements: PaiementsProps; campagne: string }) {
    const { liste, filtres, options, exports } = paiements;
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
            { ...Object.fromEntries(Object.entries(suivants).filter(([, value]) => value !== '')), campagne, onglet: 'paiements' },
            { only: ['paiements'], preserveState: true, preserveScroll: true, replace: true },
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
                emptyMessage={actifs ? 'Aucun paiement ne correspond à ces filtres.' : 'Aucun paiement pour cette campagne.'}
                toolbar={
                    <div className="flex w-full flex-col gap-3 sm:flex-row sm:flex-wrap sm:items-center">
                        <div className="w-full sm:max-w-72">
                            <Input
                                type="search"
                                value={recherche}
                                onChange={(event) => setRecherche(event.target.value)}
                                placeholder="Nom, matricule, n° de paiement…"
                                aria-label="Rechercher un paiement par nom, matricule, téléphone, numéro de paiement ou de quittance"
                                icon={<Search />}
                                className="h-10"
                            />
                        </div>
                        <BoutonFiltres actifs={nombreFiltres} onClick={() => setTiroir(true)} />
                        <PeriodeDepot
                            depot={filtres.date}
                            repere={filtres.date_repere}
                            reperes={options.reperes}
                            libelle="Période de paiement"
                            onChange={(date, repere) => appliquer({ date, date_repere: repere ?? '' })}
                        />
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
                sujet="Liste des paiements"
                actifs={nombreFiltres}
                onEffacer={() => appliquer(Object.fromEntries(FILTRES_TIROIR.map((cle) => [cle, ''])))}
                voir={`Voir ${nombre.format(liste.total)} paiement${liste.total > 1 ? 's' : ''}`}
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
                <ChoixFiltre id="filtre-statut" valeur={filtres.statut} onChange={choisir('statut')} label="Statut" tous="Tous les statuts" options={options.statuts} icone={CircleDot} />
                <ChoixFiltre id="filtre-type" valeur={filtres.type} onChange={choisir('type')} label="Type de paiement" tous="Tous les types" options={options.types} icone={Tags} />
                <ChoixFiltre id="filtre-canal" valeur={filtres.canal} onChange={choisir('canal')} label="Moyen de paiement" tous="Tous les moyens de paiement" options={options.canaux} icone={Smartphone} />
            </TiroirFiltres>
        </>
    );
}
