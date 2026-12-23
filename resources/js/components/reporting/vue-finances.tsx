import { AlertTriangle } from 'lucide-react';
import { ICON } from '@/components/layout/app-sidebar';
import { nombre } from '@/components/reporting/report-charts';
import { KPI_TONES, StatCard } from '@/components/ui/stat-card';
import { cn } from '@/lib/utils';

type Metriques = Record<string, number>;

/**
 * Vue générale « Loyers et paiements » : une seule rangée de 4 cartes clés, au style des autres modules (choix du CROU,
 * 2026-12-22, après des rangées de cartes jugées peu intuitives) — Taux de recouvrement, Impayés en retard,
 * Encaissements validés, Cautions (versées et remboursées côte à côte). Les paiements à traiter n'apparaissent, sous
 * les cartes, que s'il y en a. Métriques : FinanceReportingService::vueGenerale.
 */

const f = (value: number | undefined) => (value === undefined ? '—' : nombre.format(value));
const fcfa = (value: number | undefined) => `${f(value)} F CFA`;
const s = (n: number) => (n > 1 ? 's' : '');
/** Contenu des cartes calé en haut : les libellés restent alignés quelle que soit la hauteur du détail. */
const HAUT = 'items-start';

/** Barre de progression des cartes teintées (même rendu que la jauge de KpiGroupes). */
function Jauge({ pourcent }: { pourcent: number }) {
    return (
        <div className="h-1.5 overflow-hidden rounded-full bg-white/70" aria-hidden>
            <span className="block h-full rounded-full bg-current" style={{ width: `${Math.min(100, Math.max(0, pourcent))}%` }} />
        </div>
    );
}

/** Carte « Cautions » : versées et remboursées côte à côte (modèle de la carte Hommes / Femmes), teinte orange. */
function CarteCautions({ m }: { m: Metriques }) {
    const versees = m['Cautions versées (F CFA)'] ?? 0;
    const paiements = m['Cautions versées · paiements'] ?? 0;
    const remboursees = m['Cautions remboursées (F CFA)'];
    const dossiers = m['Cautions remboursées · dossiers'] ?? 0;
    const tuiles = [
        { label: 'Versées', valeur: versees, detail: `${f(paiements)} paiement${s(paiements)}` },
        ...(remboursees !== undefined ? [{ label: 'Remboursées', valeur: remboursees, detail: `${f(dossiers)} dossier${s(dossiers)}` }] : []),
    ];

    return (
        <article className={cn('flex flex-col gap-2 rounded-md border p-3.5', KPI_TONES.amber.card)}>
            <small className="text-xs leading-4 font-medium">Cautions</small>
            <div className={cn('grid gap-2', tuiles.length > 1 && 'grid-cols-2')}>
                {tuiles.map((tuile) => (
                    <div key={tuile.label} className="flex min-w-0 flex-col rounded-brand bg-white/70 px-2.5 py-1.5">
                        <span className="text-xs">{tuile.label}</span>
                        <strong className="text-base leading-6 font-bold whitespace-nowrap tabular-nums">{fcfa(tuile.valeur)}</strong>
                        <span className="text-xs leading-4 opacity-80">{tuile.detail}</span>
                    </div>
                ))}
            </div>
        </article>
    );
}

export function VueFinances({ metrics: m }: { metrics: Metriques }) {
    const residents = m['Résidents'] ?? 0;
    const enRetard = m['Résidents en retard'] ?? 0;
    const mois = m['Mois en retard'] ?? 0;
    const encaisse = m['Encaissements validés (F CFA)'] ?? 0;
    const loyers = m['Loyers et avances (F CFA)'] ?? 0;
    const attente = m['Paiements en attente'] ?? 0;
    const enLigne = m['Paiements en ligne à vérifier'] ?? 0;
    const aTraiter = [
        ...(attente > 0 ? [`${f(attente)} paiement${s(attente)} en attente de validation (${fcfa(m['Paiements en attente (F CFA)'])})`] : []),
        ...(enLigne > 0 ? [`${f(enLigne)} paiement${s(enLigne)} en ligne à vérifier`] : []),
    ];

    return (
        <div className="flex flex-col gap-3">
            {/* Quatre colonnes seulement en grand écran : en dessous, 2 × 2 pour que les montants restent entiers. */}
            <div className="grid gap-3 sm:grid-cols-2 2xl:grid-cols-4">
                <StatCard label="Taux de recouvrement" value={`${f(m['Taux de recouvrement (%)'])} %`} tone="green" className={HAUT}>
                    <Jauge pourcent={m['Taux de recouvrement (%)'] ?? 0} />
                    <p className="text-xs leading-4 opacity-80">
                        {fcfa(m['Loyers recouvrés (F CFA)'])} sur {fcfa(m['Loyers attendus (F CFA)'])} attendus
                    </p>
                </StatCard>

                <StatCard label="Impayés en retard" value={fcfa(m['Impayés en retard (F CFA)'])} tone="red" className={HAUT}>
                    <p className="text-xs leading-4 opacity-80">
                        {f(mois)} mois de loyer échu{s(mois)} non payé{s(mois)}
                        <br />
                        {f(enRetard)} résident{s(enRetard)} en retard sur {f(residents)}
                    </p>
                </StatCard>

                <StatCard label="Encaissements validés" value={fcfa(encaisse)} tone="blue" className={HAUT}>
                    <Jauge pourcent={encaisse > 0 ? (100 * loyers) / encaisse : 0} />
                    <p className="text-xs leading-4 opacity-80">dont {fcfa(loyers)} de loyers et avances</p>
                </StatCard>

                <CarteCautions m={m} />
            </div>

            {aTraiter.length > 0 && (
                <p role="status" className="flex items-center gap-2 rounded-brand border border-[#F9D98A] bg-[#FEEBC0] px-3 py-2 text-sm text-[#6B3F00]">
                    <AlertTriangle {...ICON} className="shrink-0" />
                    <span>À traiter : {aTraiter.join(' · ')}</span>
                </p>
            )}
        </div>
    );
}
