import { Tabs as TabsPrimitive } from 'radix-ui';
import * as React from 'react';
import { cn } from '@/lib/utils';

/** Onglets shadcn/ui, style « souligné » : onglet actif en vert #006400. */
function Tabs({ className, ...props }: React.ComponentProps<typeof TabsPrimitive.Root>) {
    return <TabsPrimitive.Root data-slot="tabs" className={cn('flex flex-col gap-5', className)} {...props} />;
}

type TabsListProps = React.ComponentProps<typeof TabsPrimitive.List> & {
    /** Soulignement animé qui glisse vers l'onglet actif (désactivable pour les onglets encadrés). */
    indicator?: boolean;
    /**
     * Petits écrans (< md) : onglets en grille de 2 colonnes encadrés, sans défilement horizontal
     * (espace étudiant). Le soulignement animé, calculé sur une seule ligne, y est masqué : l'onglet actif est encadré en vert.
     */
    mobileGrid?: boolean;
};

function TabsList({ className, indicator = true, mobileGrid = false, children, ...props }: TabsListProps) {
    const listRef = React.useRef<HTMLDivElement>(null);
    const [position, setPosition] = React.useState<{ left: number; top: number; width: number } | null>(null);

    React.useLayoutEffect(() => {
        const list = listRef.current;
        if (!indicator || !list) return;

        let dernierActif: HTMLElement | null = null;
        const update = () => {
            const active = list.querySelector<HTMLElement>('[data-slot="tabs-trigger"][data-state="active"]');
            // Nouvel onglet actif en partie masqué : la rangée défile pour l'afficher en entier (la page ne bouge pas).
            if (active && active !== dernierActif) {
                const fin = active.offsetLeft + active.offsetWidth;
                if (active.offsetLeft < list.scrollLeft) list.scrollTo({ left: active.offsetLeft });
                else if (fin > list.scrollLeft + list.clientWidth) list.scrollTo({ left: fin - list.clientWidth });
            }
            dernierActif = active;
            setPosition(active ? { left: active.offsetLeft, top: active.offsetTop + active.offsetHeight - 2, width: active.offsetWidth } : null);
        };

        update();
        const mutations = new MutationObserver(update);
        mutations.observe(list, { attributes: true, attributeFilter: ['data-state'], subtree: true, childList: true });
        const resize = new ResizeObserver(update);
        resize.observe(list);

        return () => {
            mutations.disconnect();
            resize.disconnect();
        };
    }, [indicator]);

    return (
        <TabsPrimitive.List
            ref={listRef}
            data-slot="tabs-list"
            data-mobile-grid={mobileGrid ? '' : undefined}
            className={cn(
                'group/tabs relative flex w-full items-center gap-1 overflow-x-auto overflow-y-hidden border-b',
                // Onglets sur une seule ligne, défilement horizontal conservé ; la barre de défilement n'est jamais affichée
                // (« ! » nécessaire pour passer devant la règle globale « * { scrollbar-width: thin } » d'admin.css).
                '[scrollbar-width:none]! [&::-webkit-scrollbar]:hidden!',
                className,
                mobileGrid &&
                    'max-md:grid max-md:grid-cols-2 max-md:gap-2 max-md:overflow-visible max-md:border-b-0 max-md:bg-transparent max-md:px-0 max-md:[&>[data-slot=tabs-indicator]]:hidden',
            )}
            {...props}
        >
            {children}
            {indicator && position && (
                <span
                    aria-hidden
                    data-slot="tabs-indicator"
                    className="pointer-events-none absolute top-0 left-0 h-0.5 bg-primary transition-[transform,width] duration-300 ease-out motion-reduce:transition-none"
                    style={{ width: position.width, transform: `translate(${position.left}px, ${position.top}px)` }}
                />
            )}
        </TabsPrimitive.List>
    );
}

function TabsTrigger({ className, ...props }: React.ComponentProps<typeof TabsPrimitive.Trigger>) {
    return (
        <TabsPrimitive.Trigger
            data-slot="tabs-trigger"
            className={cn(
                'inline-flex h-11 shrink-0 cursor-pointer items-center gap-2 px-3 text-sm whitespace-nowrap text-muted transition-colors duration-300',
                'hover:text-primary focus-visible:ring-2 focus-visible:ring-secondary focus-visible:outline-none focus-visible:ring-inset',
                'data-[state=active]:font-medium data-[state=active]:text-primary',
                // Grille mobile (TabsList mobileGrid) : bouton encadré, libellé centré sur deux lignes au besoin.
                'max-md:group-data-[mobile-grid]/tabs:h-auto max-md:group-data-[mobile-grid]/tabs:min-h-11 max-md:group-data-[mobile-grid]/tabs:justify-center',
                'max-md:group-data-[mobile-grid]/tabs:rounded-brand max-md:group-data-[mobile-grid]/tabs:border max-md:group-data-[mobile-grid]/tabs:bg-white',
                'max-md:group-data-[mobile-grid]/tabs:px-2 max-md:group-data-[mobile-grid]/tabs:py-2 max-md:group-data-[mobile-grid]/tabs:text-center max-md:group-data-[mobile-grid]/tabs:whitespace-normal',
                'max-md:group-data-[mobile-grid]/tabs:data-[state=active]:border-primary max-md:group-data-[mobile-grid]/tabs:data-[state=active]:bg-soft',
                className,
            )}
            {...props}
        />
    );
}

function TabsContent({ className, ...props }: React.ComponentProps<typeof TabsPrimitive.Content>) {
    return (
        <TabsPrimitive.Content
            data-slot="tabs-content"
            className={cn('outline-none data-[state=active]:animate-in data-[state=active]:fade-in-0 data-[state=active]:slide-in-from-bottom-1 data-[state=active]:duration-300 motion-reduce:animate-none', className)}
            {...props}
        />
    );
}

export { Tabs, TabsList, TabsTrigger, TabsContent };
