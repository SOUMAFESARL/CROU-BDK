import { EllipsisVertical, Eye, Pencil, Power, PowerOff, Trash2 } from 'lucide-react';
import { RowAction, RowActions } from '@/components/data-table/row-action';
import { ICON } from '@/components/layout/app-sidebar';
import { Button } from '@/components/ui/button';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuSeparator, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { estActif } from './labels';
import type { ParcItem } from './types';

/** Actions disponibles sur un élément du parc (gérées par la page : panneau, fenêtres de confirmation…). */
export type ParcActions = {
    voir: (item: ParcItem) => void;
    ouvrir: (item: ParcItem) => void;
    modifier: ((item: ParcItem) => void) | null;
    basculer: (item: ParcItem) => void;
    supprimer: (item: ParcItem) => void;
};

/** Le formulaire de modification existe pour les cités et bâtiments (lien) ; les chambres passent par la fenêtre. */
export const peutModifier = (item: ParcItem, actions: ParcActions) => item.type === 'chambre' ? actions.modifier !== null : item.urls.edit !== null;

/** Icônes d'action (voir, modifier, activer/désactiver, supprimer) avec info-bulles. */
export function ItemActions({ item, actions }: { item: ParcItem; actions: ParcActions }) {
    const actif = estActif(item);

    return (
        <RowActions>
            <RowAction label="Voir les détails" icon={Eye} tone="view" onClick={() => actions.voir(item)} />
            {peutModifier(item, actions) &&
                (item.type === 'chambre' ? (
                    <RowAction label="Modifier" icon={Pencil} tone="edit" onClick={() => actions.modifier?.(item)} />
                ) : (
                    <RowAction label="Modifier" icon={Pencil} tone="edit" href={item.urls.edit ?? undefined} />
                ))}
            {item.urls.status &&
                (actif ? (
                    <RowAction label="Désactiver" icon={PowerOff} tone="danger" onClick={() => actions.basculer(item)} />
                ) : (
                    <RowAction label="Activer" icon={Power} tone="success" onClick={() => actions.basculer(item)} />
                ))}
            {item.urls.destroy && <RowAction label="Supprimer" icon={Trash2} tone="danger" onClick={() => actions.supprimer(item)} />}
        </RowActions>
    );
}

/** Menu « 3 points » des cartes cité/bâtiment : chaque action avec son icône et son libellé. */
export function ItemActionsMenu({ item, actions }: { item: ParcItem; actions: ParcActions }) {
    const actif = estActif(item);
    const dangereuses = item.urls.status !== null || item.urls.destroy !== null;

    return (
        // Non modal : la fenêtre de confirmation s'ouvre dès la fermeture du menu.
        <DropdownMenu modal={false}>
            <DropdownMenuTrigger asChild>
                <Button
                    variant="outline"
                    size="icon"
                    aria-label={`Actions pour ${item.name}`}
                    title="Actions"
                    className="size-9 border-[1.5px] border-primary/30 text-primary hover:border-primary hover:bg-soft hover:text-primary data-[state=open]:border-primary data-[state=open]:bg-soft"
                >
                    <EllipsisVertical {...ICON} aria-hidden />
                </Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="end" className="w-52">
                <DropdownMenuItem className="cursor-pointer" onSelect={() => actions.voir(item)}>
                    <Eye {...ICON} aria-hidden className="text-primary" /> Voir les détails
                </DropdownMenuItem>
                {peutModifier(item, actions) &&
                    (item.type === 'chambre' ? (
                        <DropdownMenuItem className="cursor-pointer" onSelect={() => actions.modifier?.(item)}>
                            <Pencil {...ICON} aria-hidden className="text-primary" /> Modifier
                        </DropdownMenuItem>
                    ) : (
                        <DropdownMenuItem asChild className="cursor-pointer">
                            <a href={item.urls.edit ?? undefined}>
                                <Pencil {...ICON} aria-hidden className="text-primary" /> Modifier
                            </a>
                        </DropdownMenuItem>
                    ))}
                {dangereuses && <DropdownMenuSeparator />}
                {item.urls.status &&
                    (actif ? (
                        <DropdownMenuItem variant="destructive" className="cursor-pointer" onSelect={() => actions.basculer(item)}>
                            <PowerOff {...ICON} aria-hidden /> Désactiver
                        </DropdownMenuItem>
                    ) : (
                        <DropdownMenuItem className="cursor-pointer" onSelect={() => actions.basculer(item)}>
                            <Power {...ICON} aria-hidden className="text-primary" /> Activer
                        </DropdownMenuItem>
                    ))}
                {item.urls.destroy && (
                    <DropdownMenuItem variant="destructive" className="cursor-pointer" onSelect={() => actions.supprimer(item)}>
                        <Trash2 {...ICON} aria-hidden /> Supprimer
                    </DropdownMenuItem>
                )}
            </DropdownMenuContent>
        </DropdownMenu>
    );
}
