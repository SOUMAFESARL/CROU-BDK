import { Search, X } from 'lucide-react';
import { useEffect, useRef } from 'react';
import { ICON } from '@/components/layout/app-sidebar';

/**
 * Barre de recherche rapide des modules (même présentation que celle du reporting hébergement) :
 * filtre à la saisie, « / » place le curseur dans la barre, Entrée ouvre le premier module trouvé,
 * Échap vide la recherche.
 */
export function ModuleSearch({
    value,
    onChange,
    onOuvrirPremier,
    label,
    placeholder,
    id = 'module-search',
}: {
    value: string;
    onChange: (value: string) => void;
    /** Ouvre le premier module trouvé (Entrée) ; absent quand aucun module ne correspond. */
    onOuvrirPremier?: () => void;
    label: string;
    placeholder: string;
    id?: string;
}) {
    const champ = useRef<HTMLInputElement>(null);

    useEffect(() => {
        const raccourci = (event: KeyboardEvent) => {
            const cible = event.target as HTMLElement | null;
            const saisie = cible?.closest('input, textarea, select, [contenteditable="true"]');
            if (event.key === '/' && !saisie && !event.ctrlKey && !event.metaKey && !event.altKey) {
                event.preventDefault();
                champ.current?.focus();
            }
        };
        window.addEventListener('keydown', raccourci);
        return () => window.removeEventListener('keydown', raccourci);
    }, []);

    return (
        <div role="search" className="relative mx-auto w-full max-w-2xl print:hidden">
            <label htmlFor={id} className="sr-only">
                {label}
            </label>
            <Search {...ICON} className="pointer-events-none absolute top-1/2 left-5 -translate-y-1/2 text-[#54595F]" />
            <input
                ref={champ}
                id={id}
                type="search"
                autoComplete="off"
                value={value}
                onChange={(event) => onChange(event.target.value)}
                onKeyDown={(event) => {
                    if (event.key === 'Enter' && value.trim() && onOuvrirPremier) {
                        event.preventDefault();
                        onOuvrirPremier();
                    }
                    if (event.key === 'Escape' && value) {
                        event.preventDefault();
                        onChange('');
                    }
                }}
                placeholder={placeholder}
                className="h-14 w-full rounded-brand border border-gray-200 bg-white pr-24 pl-14 text-base text-gray-900 shadow-sm transition-colors outline-none placeholder:text-sm placeholder:text-gray-400 hover:border-gray-300 focus:border-primary focus:ring-2 focus:ring-secondary/40 [&::-webkit-search-cancel-button]:hidden"
            />
            <div className="absolute top-1/2 right-4 flex -translate-y-1/2 items-center gap-2">
                {value ? (
                    <button
                        type="button"
                        onClick={() => {
                            onChange('');
                            champ.current?.focus();
                        }}
                        className="grid size-8 place-items-center rounded-brand text-[#54595F] hover:bg-[#F8F8F8] focus-visible:ring-2 focus-visible:ring-secondary focus-visible:outline-none"
                        aria-label="Effacer la recherche"
                    >
                        <X {...ICON} />
                    </button>
                ) : (
                    <kbd className="hidden rounded-sm border border-gray-200 bg-[#F8F8F8] px-2 py-0.5 text-xs text-[#54595F] sm:inline">/</kbd>
                )}
            </div>
        </div>
    );
}
