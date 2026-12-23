import { Link } from '@inertiajs/react';
import { AlertTriangle } from 'lucide-react';
import type { ReactNode } from 'react';
import { ICON } from '@/components/layout/app-sidebar';
import { CelluleLogement } from '@/components/reporting/cellule-logement';
import { EncaissementsChart, type LigneEncaissement } from '@/components/reporting/encaissements-chart';
import { nombre, type ReportTable } from '@/components/reporting/report-charts';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { KPI_TONES, type KpiTone } from '@/components/ui/stat-card';
import { cn } from '@/lib/utils';

type Metriques = Record<string, number>;

/** Étudiants ayant des impayés (`FinanceReportingService::etudiantsImpayes`) : les premiers seulement, `total` les compte tous. */
export type EtudiantsImpayes = {
    total: number;
    /** Page « Loyers impayés » de la campagne affichée. */
    lien: string;
    lignes: {
        id: string;
        resident: string;
        chambre: string | null;
        lit: number | null;
        /** Mois de loyer impayés, dont `en_retard` échus. */
        mois: number;
        en_retard: number;
        montant: number;
        /** Dossier de l’étudiant, si l’agent peut l’ouvrir. */
        lien: string | null;
    }[];
};

/**
 * Vue générale « Loyers et paiements », en tableau de bord (modèle fourni par le CROU, 2026-12-23) : à gauche, le total
 * encaissé et sa répartition ; à droite, trois chiffres clés au-dessus des encaissements par mois ; puis le recouvrement
 * par cité et les étudiants ayant des impayés. Cartes colorées aux teintes de la charte et sans icône dans les titres, à la
 * demande du CROU. Métriques et tableaux : FinanceReportingService::vueGenerale et ::etudiantsImpayes.
 */

const f = (value: number | undefined) => (value === undefined ? '—' : nombre.format(value));
const fcfa = (value: number | undefined) => `${f(value)} F CFA`;
const s = (n: number) => (n > 1 ? 's' : '');

/** `vert` : fond vert de la charte, texte blanc (carte principale) ; sinon une teinte des KPI, ou blanc (graphique, tableau). */
type Teinte = KpiTone | 'vert' | 'blanc';
const TEINTES: Record<Teinte, string> = {
    ...(Object.fromEntries(Object.entries(KPI_TONES).map(([cle, teinte]) => [cle, teinte.card])) as Record<KpiTone, string>),
    vert: 'border-primary bg-primary text-white',
    blanc: 'bg-white text-gray-900',
};

function Carte({ titre, teinte = 'blanc', action, className, children }: { titre: string; teinte?: Teinte; action?: ReactNode; className?: string; children: ReactNode }) {
    return (
        <section className={cn('flex min-w-0 flex-col gap-3 rounded-brand border p-4', TEINTES[teinte], className)}>
            <header className="flex items-center gap-3">
                <h2 className="min-w-0 flex-1 text-sm font-medium">{titre}</h2>
                {action}
            </header>
            {children}
        </section>
    );
}

/** Montant dans la couleur de sa carte. */
function Montant({ valeur, className }: { valeur: number | undefined; className?: string }) {
    return (
        <strong className={cn('font-semibold whitespace-nowrap tabular-nums', className)}>
            {f(valeur)} <span className="text-[0.6em] font-medium opacity-80">F CFA</span>
        </strong>
    );
}

/** Jauge dans la couleur du texte de sa carte. */
function Jauge({ pourcent }: { pourcent: number }) {
    return (
        <div className="h-1.5 overflow-hidden rounded-full bg-white/70" aria-hidden>
            <span className="block h-full rounded-full bg-current" style={{ width: `${Math.min(100, Math.max(0, pourcent))}%` }} />
        </div>
    );
}

/** Chiffre clé compact : libellé, grande valeur et précision, sans barre ni espace vide (demande du CROU). */
function ChiffreCle({ teinte, label, valeur, detail }: { teinte: KpiTone; label: string; valeur: ReactNode; detail: string }) {
    return (
        <section className={cn('flex min-w-0 flex-col rounded-brand border px-4 py-3', KPI_TONES[teinte].card)}>
            <h2 className="text-sm leading-5 font-medium">{label}</h2>
            <strong className="text-2xl leading-8 font-semibold whitespace-nowrap tabular-nums">{valeur}</strong>
            <span className="text-xs leading-4">{detail}</span>
        </section>
    );
}

/** Part du total encaissé, sur la carte verte. */
function Tuile({ label, valeur, detail }: { label: string; valeur: number; detail: string }) {
    return (
        <div className="flex min-w-0 flex-col justify-center gap-1 rounded-brand bg-soft p-3 text-[#004D00]">
            <span className="text-xs">{label}</span>
            <Montant valeur={valeur} className="text-base" />
            <span className="text-xs opacity-80">{detail}</span>
        </div>
    );
}

/** Une ligne par cité : part recouvrée du total (recouvré + à échoir + en retard). */
function RecouvrementParCite({ table }: { table?: ReportTable }) {
    const cites = (table?.rows ?? []).map(([cite, recouvre, aEchoir, retard]) => {
        const total = Number(recouvre) + Number(aEchoir) + Number(retard);
        return { cite: String(cite), recouvre: Number(recouvre), retard: Number(retard), total, taux: total > 0 ? Math.round((1000 * Number(recouvre)) / total) / 10 : 0 };
    });
    return (
        <Carte titre="Recouvrement par cité" className="self-start">
            {cites.length === 0 ? (
                <p className="py-6 text-center text-sm text-muted">Aucun loyer pour cette campagne.</p>
            ) : (
                <ul className="flex max-h-80 flex-col gap-3 overflow-y-auto" tabIndex={cites.length > 3 ? 0 : undefined}>
                    {cites.map((ligne) => (
                        <li key={ligne.cite} className="flex flex-col gap-2 rounded-brand border border-[#C6E3A6] bg-soft p-3 text-[#004D00]">
                            <span className="flex items-baseline justify-between gap-3 text-sm">
                                <span className="font-medium">{ligne.cite}</span>
                                <span className="font-semibold tabular-nums">{f(ligne.taux)} %</span>
                            </span>
                            <Jauge pourcent={ligne.taux} />
                            <span className="flex flex-wrap justify-between gap-x-3 text-xs tabular-nums">
                                <span>
                                    {f(ligne.recouvre)} / {fcfa(ligne.total)}
                                </span>
                                {ligne.retard > 0 && <span className="text-red-700">{fcfa(ligne.retard)} en retard</span>}
                            </span>
                        </li>
                    ))}
                </ul>
            )}
        </Carte>
    );
}

function ListeImpayes({ impayes }: { impayes: EtudiantsImpayes | null }) {
    const lignes = impayes?.lignes ?? [];
    return (
        <Carte
            titre={`Étudiants ayant des impayés${impayes?.total ? ` (${f(impayes.total)})` : ''}`}
            className="self-start"
            action={
                impayes && lignes.length > 0 ? (
                    <Link href={impayes.lien} className="rounded-brand text-sm font-semibold text-primary hover:underline focus-visible:ring-2 focus-visible:ring-secondary focus-visible:outline-none">
                        Voir tout
                    </Link>
                ) : undefined
            }
        >
            {lignes.length === 0 ? (
                <p className="py-6 text-center text-sm text-muted">Aucun étudiant n’a d’impayé.</p>
            ) : (
                <div className="overflow-x-auto">
                    <table className="w-full text-sm">
                        <thead>
                            <tr className="bg-soft text-left text-xs text-[#004D00]">
                                {['Étudiant', 'Logement', 'Mois impayés', 'Montant dû'].map((entete) => (
                                    <th key={entete} scope="col" className={cn('px-3 py-2 font-medium whitespace-nowrap', entete === 'Montant dû' && 'text-right')}>
                                        {entete}
                                    </th>
                                ))}
                            </tr>
                        </thead>
                        <tbody className="divide-y">
                            {lignes.map((ligne) => (
                                <tr key={ligne.id}>
                                    <td className="px-3 py-2.5 font-medium">
                                        {ligne.lien ? (
                                            <Link href={ligne.lien} className="text-primary hover:underline">
                                                {ligne.resident}
                                            </Link>
                                        ) : (
                                            <span className="text-gray-900">{ligne.resident}</span>
                                        )}
                                    </td>
                                    <td className="px-3 py-2.5 text-gray-700">
                                        <CelluleLogement ligne={ligne} />
                                    </td>
                                    <td className="px-3 py-2.5 whitespace-nowrap">
                                        <Badge variant={ligne.en_retard > 0 ? 'danger' : 'warning'}>
                                            {f(ligne.mois)} mois{ligne.en_retard === 0 ? ' à échoir' : ligne.en_retard === ligne.mois ? ' en retard' : ` dont ${f(ligne.en_retard)} en retard`}
                                        </Badge>
                                    </td>
                                    <td className="px-3 py-2.5 text-right font-medium whitespace-nowrap text-gray-900 tabular-nums">{fcfa(ligne.montant)}</td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}
        </Carte>
    );
}

export function VueFinances({
    metrics: m,
    tables,
    impayes,
    encaissements,
    remboursements,
    onOnglet,
}: {
    metrics: Metriques;
    tables: ReportTable[];
    impayes: EtudiantsImpayes | null;
    encaissements: LigneEncaissement[];
    /** L'agent a accès à l'onglet « Détail des remboursements ». */
    remboursements: boolean;
    onOnglet: (onglet: string) => void;
}) {
    const tableau = (titre: string) => tables.find((table) => table.title === titre);
    const valides = m['Paiements validés'] ?? 0;
    const cautions = m['Cautions versées · paiements'] ?? 0;
    const dossiers = m['Cautions remboursées · dossiers'] ?? 0;
    const enRetard = m['Résidents en retard'] ?? 0;
    const mois = m['Mois en retard'] ?? 0;
    const enLigne = m['Paiements en ligne à vérifier'] ?? 0;

    return (
        <div className="flex flex-col gap-4">
            {enLigne > 0 && (
                <p role="status" className="flex items-center gap-2 rounded-brand border border-[#F9D98A] bg-[#FEEBC0] px-3 py-2 text-sm text-[#6B3F00]">
                    <AlertTriangle {...ICON} className="shrink-0" />
                    À traiter : {f(enLigne)} paiement{s(enLigne)} en ligne à vérifier
                </p>
            )}

            <div className="grid gap-4 xl:grid-cols-[minmax(0,2fr)_minmax(0,3fr)]">
                <Carte titre="Total encaissé" teinte="vert">
                    <Montant valeur={m['Encaissements validés (F CFA)']} className="text-3xl" />
                    <p className="text-xs opacity-90">
                        {f(valides)} paiement{s(valides)} validé{s(valides)} sur la campagne affichée
                    </p>
                    <div className="flex flex-wrap gap-2 py-1">
                        <Button variant="accent" className="flex-1 whitespace-nowrap shadow-none hover:shadow-none" onClick={() => onOnglet('paiements')}>
                            Paiements
                        </Button>
                        {remboursements && (
                            <Button variant="secondary" className="flex-1 whitespace-nowrap" onClick={() => onOnglet('remboursements')}>
                                Remboursements
                            </Button>
                        )}
                    </div>
                    <h3 className="text-sm font-medium">Répartition</h3>
                    {/* Loyers sur toute la ligne, puis les cautions côte à côte (une caution seule prend aussi la ligne). */}
                    <div className="grid flex-1 grid-cols-2 gap-3 [&>*:first-child]:col-span-2 [&>*:last-child:nth-child(even)]:col-span-2">
                        <Tuile label="Loyers" valeur={m['Loyers et avances (F CFA)'] ?? 0} detail={`${f(m['Loyers et avances (%)'])} % du total`} />
                        <Tuile label="Cautions versées" valeur={m['Cautions versées (F CFA)'] ?? 0} detail={`${f(cautions)} paiement${s(cautions)}`} />
                        {m['Cautions remboursées (F CFA)'] !== undefined && (
                            <Tuile label="Cautions remboursées" valeur={m['Cautions remboursées (F CFA)']} detail={`${f(dossiers)} dossier${s(dossiers)}`} />
                        )}
                    </div>
                </Carte>

                <div className="flex min-w-0 flex-col gap-4">
                    <div className="grid gap-4 sm:grid-cols-3">
                        <ChiffreCle teinte="green" label="Taux de recouvrement" valeur={`${f(m['Taux de recouvrement (%)'])} %`} detail={`sur ${fcfa(m['Loyers attendus (F CFA)'])} attendus`} />
                        <ChiffreCle
                            teinte="red"
                            label="Impayés en retard"
                            valeur={<Montant valeur={m['Impayés en retard (F CFA)']} />}
                            detail={mois > 0 ? `${f(mois)} mois non payé${s(mois)}` : 'Aucun retard'}
                        />
                        <ChiffreCle
                            teinte="amber"
                            label="Résidents à jour"
                            valeur={
                                <>
                                    {f(m['Résidents à jour'])} <span className="text-[0.6em] font-medium opacity-80">sur {f(m['Résidents'])}</span>
                                </>
                            }
                            detail={enRetard > 0 ? `${f(enRetard)} en retard` : 'Tous à jour'}
                        />
                    </div>
                    <EncaissementsChart lignes={encaissements} />
                </div>

                <RecouvrementParCite table={tableau('Recouvrement par cité')} />
                <ListeImpayes impayes={impayes} />
            </div>
        </div>
    );
}
