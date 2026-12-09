import { Clock } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { Popover, PopoverContent, PopoverTrigger } from '@/components/ui/popover';
import { cn } from '@/lib/utils';

type TimePickerProps = {
    id?: string;
    /** Heure au format `hh:mm` (valeur échangée avec Laravel), chaîne vide si aucune. */
    value: string;
    onChange: (value: string) => void;
    placeholder?: string;
    /** Pas des minutes proposées (5 par défaut). */
    pasMinutes?: number;
    invalid?: boolean;
    disabled?: boolean;
    className?: string;
    'aria-label'?: string;
    'aria-describedby'?: string;
};

const pad = (n: number) => String(n).padStart(2, '0');
const HEURES = Array.from({ length: 24 }, (_, i) => pad(i));

/** Sélecteur d'heure au style des champs (remplace le `<input type="time">` natif) : colonnes heures et minutes. */
export function TimePicker({ id, value, onChange, placeholder = 'hh:mm', pasMinutes = 5, invalid, disabled, className, ...props }: TimePickerProps) {
    const [open, setOpen] = useState(false);
    const [heure = '', minute = ''] = value ? value.slice(0, 5).split(':') : [];
    const pas = Array.from({ length: Math.ceil(60 / pasMinutes) }, (_, i) => pad(i * pasMinutes));
    // Une minute enregistrée hors du pas (ex. 08:07) reste proposée pour ne pas être perdue.
    const minutes = minute && !pas.includes(minute) ? [...pas, minute].sort() : pas;

    const colonneHeures = useRef<HTMLDivElement>(null);
    const colonneMinutes = useRef<HTMLDivElement>(null);
    useEffect(() => {
        if (!open) return;
        // Amène l'heure et la minute choisies dans la zone visible à l'ouverture.
        requestAnimationFrame(() => {
            [colonneHeures, colonneMinutes].forEach((colonne) =>
                colonne.current?.querySelector('[aria-selected="true"]')?.scrollIntoView({ block: 'center' }),
            );
        });
    }, [open]);

    const choisir = (h: string, m: string, fermer: boolean) => {
        onChange(`${h}:${m}`);
        if (fermer) setOpen(false);
    };

    const option = (libelle: string, choisie: boolean, onClick: () => void) => (
        <button
            key={libelle}
            type="button"
            role="option"
            aria-selected={choisie}
            onClick={onClick}
            className={cn(
                'w-full cursor-pointer rounded-[6px] px-3 py-1.5 text-center text-sm tabular-nums transition-colors',
                choisie ? 'bg-primary font-medium text-white' : 'text-gray-900 hover:bg-soft hover:text-primary',
            )}
        >
            {libelle}
        </button>
    );

    return (
        <Popover open={open && !disabled} onOpenChange={(ouvert) => setOpen(ouvert && !disabled)}>
            <PopoverTrigger asChild>
                <button
                    type="button"
                    id={id}
                    disabled={disabled}
                    aria-label={props['aria-label']}
                    aria-describedby={props['aria-describedby']}
                    aria-invalid={invalid || undefined}
                    className={cn(
                        'flex h-11 w-full cursor-pointer items-center gap-2 rounded-brand border border-gray-300 bg-white px-3 text-left text-sm whitespace-nowrap transition-colors',
                        'focus:border-primary focus:ring-2 focus:ring-soft focus:outline-none',
                        'aria-invalid:border-red-500 aria-invalid:focus:ring-red-100',
                        'disabled:cursor-not-allowed disabled:bg-gray-50 disabled:text-gray-500',
                        value ? 'text-gray-900 tabular-nums' : 'text-gray-400',
                        className,
                    )}
                >
                    <Clock className="size-4 shrink-0 text-muted" aria-hidden />
                    <span className="truncate">{value ? `${heure}:${minute}` : placeholder}</span>
                </button>
            </PopoverTrigger>
            <PopoverContent className="w-44 p-0" align="start">
                <div className="grid grid-cols-2 border-b text-center text-xs font-medium text-muted">
                    <span className="py-2">Heures</span>
                    <span className="border-l py-2">Minutes</span>
                </div>
                <div className="grid grid-cols-2">
                    <div ref={colonneHeures} role="listbox" aria-label="Heures" className="max-h-56 space-y-0.5 overflow-y-auto p-1">
                        {HEURES.map((h) => option(h, h === heure, () => choisir(h, minute || '00', !!minute)))}
                    </div>
                    <div ref={colonneMinutes} role="listbox" aria-label="Minutes" className="max-h-56 space-y-0.5 overflow-y-auto border-l p-1">
                        {minutes.map((m) => option(m, m === minute, () => choisir(heure || '08', m, true)))}
                    </div>
                </div>
            </PopoverContent>
        </Popover>
    );
}
