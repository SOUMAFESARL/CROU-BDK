import { ChevronRight } from 'lucide-react';
import type { ReactNode } from 'react';
import { StatutBadge } from './labels';
import { tauxOccupation } from './occupation-bar';
import type { Resume } from './types';

/** Liste encadrée de lignes d'occupation (cités, bâtiments). */
export function Liste({ vide, children }: { vide: string; children: ReactNode[] }) {
    if (children.length === 0) return <Vide>{vide}</Vide>;

    return <ul className="divide-y rounded-brand border">{children}</ul>;
}

/** Ligne cliquable : nom, statut, résumé et taux d'occupation ; ouvre la cité ou le bâtiment dans le parc. */
export function Ligne({
    titre,
    sousTitre,
    statut,
    resume,
    onClick,
}: {
    titre: string;
    sousTitre: string;
    statut?: string;
    resume: Resume;
    onClick: () => void;
}) {
    return (
        <li>
            <button
                type="button"
                onClick={onClick}
                className="group flex w-full cursor-pointer items-center gap-3 px-3.5 py-3 text-left transition-colors hover:bg-soft focus-visible:bg-soft focus-visible:outline-none"
            >
                <div className="min-w-0 flex-1 space-y-1">
                    <div className="flex items-center gap-2">
                        <span className="truncate text-sm font-medium text-gray-900 group-hover:text-primary">{titre}</span>
                        {statut && <StatutBadge statut={statut} />}
                    </div>
                    <p className="truncate text-xs text-muted">{sousTitre}</p>
                </div>
                <span className="shrink-0 text-right">
                    <span className="block text-sm font-medium text-gray-900 tabular-nums">{tauxOccupation(resume)} %</span>
                    <span className="block text-[11px] text-muted">occupation</span>
                </span>
                <ChevronRight size={16} strokeWidth={1.25} className="shrink-0 text-gray-400 group-hover:text-primary" aria-hidden />
            </button>
        </li>
    );
}

export function Vide({ children }: { children: ReactNode }) {
    return <p className="rounded-brand border border-dashed px-4 py-6 text-center text-sm text-muted">{children}</p>;
}
