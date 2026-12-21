import type { ReactNode } from 'react';
import { Separator } from '@/components/ui/separator';

type PageHeaderProps = {
    title: string;
    /** Boutons d'action, alignés à droite sous le séparateur (masqués s'il n'y en a aucun). */
    actions?: ReactNode;
    /** Élément affiché sur la ligne du titre, à l'opposé (ex. choix de la campagne, statut). */
    aside?: ReactNode;
};

/** En-tête commun des pages : titre (barre orange) puis séparateur, sans description, puis actions éventuelles. */
export function PageHeader({ title, actions, aside }: PageHeaderProps) {
    return (
        <div className="mb-6 flex flex-col gap-4">
            <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                <h1 className="page-title text-xl font-medium text-gray-900">{title}</h1>
                {aside && <div className="shrink-0">{aside}</div>}
            </div>
            <Separator />
            {actions && <div className="flex flex-wrap items-center justify-end gap-2">{actions}</div>}
        </div>
    );
}
