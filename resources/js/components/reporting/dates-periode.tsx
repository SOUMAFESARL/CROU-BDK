import { DatePicker } from '@/components/ui/date-picker';

const deux = (n: number) => String(n).padStart(2, '0');
/** Date locale → `aaaa-mm-jj`. */
export const cleJour = (date: Date) => `${date.getFullYear()}-${deux(date.getMonth() + 1)}-${deux(date.getDate())}`;

/** Dates au format `aaaa-mm-jj`, bornes comprises. */
export type Dates = { debut: string; fin: string };

/** Repère d'une période personnalisée (`PeriodeAffichee::CUSTOM_PERIOD`) : `2026-12-05_2026-12-28`. */
export const repereDates = ({ debut, fin }: Dates) => `${debut}_${fin}`;

/** Dates proposées à l'ouverture d'une période personnalisée : du 1er du mois à aujourd'hui. */
export function datesParDefaut(): Dates {
    const jour = new Date();
    return { debut: cleJour(new Date(jour.getFullYear(), jour.getMonth(), 1)), fin: cleJour(jour) };
}

/** Période personnalisée « du … au … ». Une date qui dépasse l'autre l'entraîne : le début ne suit jamais la fin. */
export function DatesPeriode({ debut, fin, onChange, className = 'h-10' }: Dates & { onChange: (dates: Dates) => void; className?: string }) {
    const aujourdhui = cleJour(new Date());

    return (
        <div className="flex flex-wrap items-center gap-2 text-sm text-muted" role="group" aria-label="Période personnalisée">
            <div className="flex items-center gap-2">
                <span className="w-5" aria-hidden>
                    Du
                </span>
                <div className="w-36">
                    <DatePicker
                        value={debut}
                        max={aujourdhui}
                        aria-label="Date de début"
                        className={className}
                        onChange={(date) => date && onChange({ debut: date, fin: date > fin ? date : fin })}
                    />
                </div>
            </div>
            <div className="flex items-center gap-2">
                <span className="w-5" aria-hidden>
                    au
                </span>
                <div className="w-36">
                    <DatePicker
                        value={fin}
                        max={aujourdhui}
                        aria-label="Date de fin"
                        className={className}
                        onChange={(date) => date && onChange({ debut: date < debut ? date : debut, fin: date })}
                    />
                </div>
            </div>
        </div>
    );
}
