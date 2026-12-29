import { Search, X } from 'lucide-react';
import { useEffect, useRef } from 'react';
import { ICON } from '@/components/layout/app-sidebar';

/**
 * Ligne de recherche des pages d'accueil de module (hébergement, paramétrage, reporting) : titre à gauche,
 * barre à droite, empilés sous 1024 px. Filtre à la saisie, « / » place le curseur dans la barre,
 * Entrée ouvre le premier module trouvé, Échap vide la recherche.
 */
export function ModuleSearch({
    titre,
    value,
    onChange,
    onOuvrirPremier,
    label,
    placeholder,
    id = 'module-search',
}: {
    /** Précise l'action des cartes affichées dessous (ex. « Choisissez un module à ouvrir »). */
    titre: string;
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
        <div className="flex flex-col gap-3 lg:flex-row lg:items-center lg:justify-between lg:gap-6">
            <h2 className="shrink-0 text-base font-medium text-gray-900">{titre}</h2>
            <div role="search" className="relative w-full lg:max-w-xl print:hidden">
                <label htmlFor={id} className="sr-only">
                    {label}
                </label>
                <Search {...ICON} className="pointer-events-none absolute top-1/2 left-3.5 -translate-y-1/2 text-[#54595F]" />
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
                    className="h-10 w-full rounded-brand border border-gray-200 bg-white pr-12 pl-10 text-sm text-gray-900 shadow-sm transition-colors outline-none placeholder:text-sm placeholder:text-gray-400 hover:border-gray-300 focus:border-primary focus:ring-2 focus:ring-secondary/40 [&::-webkit-search-cancel-button]:hidden"
                />
                <div className="absolute top-1/2 right-2 flex -translate-y-1/2 items-center gap-2">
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
        </div>
    );
}
