import { EllipsisVertical, type LucideIcon } from 'lucide-react';
import { Children, Fragment, isValidElement, type ReactElement, type ReactNode } from 'react';
import { ICON } from '@/components/layout/app-sidebar';
import { LienOuPdf } from '@/components/pdf/lien-pdf';
import { Button } from '@/components/ui/button';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { Tooltip, TooltipContent, TooltipTrigger } from '@/components/ui/tooltip';
import { cn } from '@/lib/utils';

type RowActionProps = {
    label: string;
    icon: LucideIcon;
    /** Lien classique (écrans Blade non migrés : rechargement complet). */
    href?: string;
    /** Le lien est un PDF : ouvert dans le volet d'aperçu, sous ce titre. */
    apercuPdf?: string;
    onClick?: () => void;
    tone?: Tone;
};

/** Nature de l'action, qui donne la couleur de son icône ; `default` : document, impression, mouvement… */
type Tone = 'view' | 'edit' | 'success' | 'danger' | 'default';

/** Une couleur distincte par nature, la même en icône directe et dans le menu ; « view » reprend le vert de la charte. */
const couleurs: Record<Tone, string> = {
    view: 'text-primary',
    edit: 'text-amber-600',
    success: 'text-emerald-500',
    danger: 'text-red-600',
    default: 'text-sky-600',
};

/** Fond teinté au survol de l'icône directe. */
const survols: Record<Tone, string> = {
    view: 'hover:bg-soft hover:text-primary-hover',
    edit: 'hover:bg-amber-50 hover:text-amber-700',
    success: 'hover:bg-emerald-50 hover:text-emerald-600',
    danger: 'hover:bg-red-50 hover:text-red-700',
    default: 'hover:bg-sky-50 hover:text-sky-700',
};

const base =
    'inline-flex size-8 cursor-pointer items-center justify-center rounded-brand transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-secondary';

/** Bouton d'action d'une ligne de tableau : icône seule + info-bulle (le libellé sert aussi d'aria-label). */
export function RowAction({ label, icon: Icon, href, apercuPdf, onClick, tone = 'default' }: RowActionProps) {
    const className = cn(base, couleurs[tone], survols[tone]);
    const content = <Icon className="size-4.5" strokeWidth={1.5} aria-hidden />;

    return (
        <Tooltip>
            <TooltipTrigger asChild>
                {href ? (
                    <LienOuPdf href={href} apercuPdf={apercuPdf} aria-label={label} className={className}>
                        {content}
                    </LienOuPdf>
                ) : (
                    <button type="button" aria-label={label} onClick={onClick} className={className}>
                        {content}
                    </button>
                )}
            </TooltipTrigger>
            <TooltipContent sideOffset={4}>{label}</TooltipContent>
        </Tooltip>
    );
}

/** Nombre d'actions affichées directement sur une ligne ; au-delà, elles passent dans le menu « 3 points ». */
const MAX_ACTIONS_DIRECTES = 3;

const estAction = (element: ReactElement): element is ReactElement<RowActionProps> => element.type === RowAction;

/** Éléments affichés parmi les enfants, fragments compris (les actions absentes, `false` ou `null`, sont ignorées). */
const elements = (children: ReactNode): ReactElement[] =>
    Children.toArray(children)
        .filter((enfant): enfant is ReactElement<{ children?: ReactNode }> => isValidElement(enfant))
        .flatMap((enfant) => (enfant.type === Fragment ? elements(enfant.props.children) : [enfant]));

/**
 * Actions d'une ligne, règle commune à tous les tableaux : icônes jusqu'à trois `RowAction`, menu « 3 points » (icône et
 * libellé) au-delà. Les `RowAction` sont des enfants directs (ou dans un fragment) ; tout autre élément reste affiché à
 * côté du menu. `nom` : la ligne concernée, pour les lecteurs d'écran (« Actions pour … »).
 */
export function RowActions({ children, nom }: { children: ReactNode; nom?: string }) {
    const enfants = elements(children);
    const actions = enfants.filter(estAction);
    const enMenu = actions.length > MAX_ACTIONS_DIRECTES;

    return (
        <div data-slot="actions-ligne" className="flex items-center justify-end gap-1">
            {enMenu ? enfants.filter((enfant) => !estAction(enfant)) : children}
            {enMenu && <MenuActions actions={actions.map((action) => action.props)} nom={nom} />}
        </div>
    );
}

function MenuActions({ actions, nom }: { actions: RowActionProps[]; nom?: string }) {
    return (
        // Non modal : une fenêtre peut s'ouvrir dès la fermeture du menu.
        <DropdownMenu modal={false}>
            <DropdownMenuTrigger asChild>
                <Button variant="ghost" size="icon" aria-label={nom ? `Actions pour ${nom}` : 'Actions'} title="Actions">
                    <EllipsisVertical {...ICON} aria-hidden />
                </Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="end" className="w-60">
                {actions.map(({ label, icon: Icon, href, apercuPdf, onClick, tone = 'default' }) => {
                    const contenu = (
                        <>
                            <Icon {...ICON} aria-hidden className={couleurs[tone]} /> {label}
                        </>
                    );

                    return href ? (
                        <DropdownMenuItem key={label} asChild className="cursor-pointer">
                            <LienOuPdf href={href} apercuPdf={apercuPdf}>
                                {contenu}
                            </LienOuPdf>
                        </DropdownMenuItem>
                    ) : (
                        <DropdownMenuItem key={label} variant={tone === 'danger' ? 'destructive' : 'default'} className="cursor-pointer" onSelect={onClick}>
                            {contenu}
                        </DropdownMenuItem>
                    );
                })}
            </DropdownMenuContent>
        </DropdownMenu>
    );
}
