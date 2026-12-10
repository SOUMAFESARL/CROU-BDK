import type { ReactNode } from 'react';
import { Separator } from '@/components/ui/separator';
import { cn } from '@/lib/utils';

type PageHeaderProps = {
    title: string;
    description?: ReactNode;
    /** Boutons d'action, alignés à droite sous un séparateur (masqués s'il n'y en a aucun). */
    actions?: ReactNode;
    /** Élément affiché en haut, à l'opposé du titre (ex. choix de la campagne). */
    aside?: ReactNode;
    /** Séparateur sous l'en-tête même sans actions (ex. bouton placé sur la ligne du titre). */
    separator?: boolean;
};

/** En-tête commun des pages admin : titre (barre orange), description, séparateur puis actions. */
export function PageHeader({ title, description, actions, aside, separator = false }: PageHeaderProps) {
    return (
        <div className="mb-6 flex flex-col gap-4">
            {/* Sans description, l'élément de droite est centré sur la ligne du titre. */}
            <div className={cn('flex flex-col gap-3 sm:flex-row sm:justify-between', description ? 'sm:items-start' : 'sm:items-center')}>
                <div className="flex flex-col gap-1">
                    <h1 className="page-title text-xl font-medium text-gray-900">{title}</h1>
                    {description && <div className="text-sm text-muted">{description}</div>}
                </div>
                {aside && <div className="shrink-0">{aside}</div>}
            </div>
            {separator && !actions && <Separator />}
            {actions && (
                <>
                    <Separator />
                    <div className="flex flex-wrap items-center justify-end gap-2">{actions}</div>
                </>
            )}
        </div>
    );
}
