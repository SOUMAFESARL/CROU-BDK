import { AireInteractive } from '@/components/reporting/aire-interactive';
import { nombre, SERIES } from '@/components/reporting/report-charts';

/** Encaissements validés d'un jour : [`aaaa-mm-jj`, montant] (`FinanceReportingService::encaissementsParJour`). */
export type LigneEncaissement = [string, number];

const ENCAISSE = [{ nom: 'Encaissé (F CFA)', couleur: SERIES[0] }];

/** Encaissements dans le temps, toutes cités confondues (demande du CROU). */
export function EncaissementsChart({ lignes }: { lignes: LigneEncaissement[] }) {
    return (
        <AireInteractive
            titre="Encaissements"
            lignes={lignes}
            series={ENCAISSE}
            vide="Aucun encaissement validé sur cette période."
            resume={([total]) => (
                <>
                    <span className="font-semibold text-gray-900 tabular-nums">{nombre.format(total)} F CFA</span> sur la période
                </>
            )}
        />
    );
}
