import { Head, usePage } from '@inertiajs/react';
import { ChevronRight } from 'lucide-react';
import { Fragment, type ReactNode, useEffect } from 'react';
import { toast } from 'sonner';
import { AppSidebar } from '@/components/layout/app-sidebar';
import { CiteSelector } from '@/components/layout/cite-selector';
import { UserMenu } from '@/components/layout/user-menu';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { SidebarInset, SidebarProvider, SidebarTrigger } from '@/components/ui/sidebar';
import type { MenuItem, SharedProps } from '@/types/global';

/** Élément du fil d'Ariane ; sans `href` : page courante ou rubrique non cliquable. */
export type Breadcrumb = { label: string; href?: string };

/** Au-delà, les niveaux intermédiaires sont regroupés sous « … » (même seuil dans <x-admin-shell>). */
const NIVEAUX_VISIBLES = 3;

type AdminLayoutProps = {
    title: string;
    /** Par défaut : Accueil › rubrique active du menu › module actif du sous-menu › titre de la page. */
    breadcrumbs?: Breadcrumb[];
    /** Page parente (ex. liste d'où vient la fiche), ajoutée au fil d'Ariane par défaut juste avant le titre. */
    parent?: Breadcrumb;
    children: ReactNode;
};

/** Layout des pages admin migrées : barre latérale shadcn + barre du haut + contenu. */
export function AdminLayout({ title, breadcrumbs, parent, children }: AdminLayoutProps) {
    const { sidebarOpen, flash, menu } = usePage<SharedProps>().props;
    const niveaux = breadcrumbs ?? defaultBreadcrumbs(menu, title, parent);
    // Fil trop long : premier niveau › … › page courante.
    const masques = niveaux.length > NIVEAUX_VISIBLES ? niveaux.slice(1, -1) : [];
    const crumbs = niveaux.filter((niveau) => !masques.includes(niveau));

    // Messages flash (`->with('success'|'error', …)`) affichés en toast ; `flash` change à chaque réponse serveur.
    useEffect(() => {
        if (flash.success) {
            toast.success(flash.success);
        }
        if (flash.error) {
            toast.error(flash.error);
        }
    }, [flash]);

    return (
        // État replié partagé avec les pages Blade (<x-admin-shell>) via le cookie `sidebar_state`.
        <SidebarProvider defaultOpen={sidebarOpen}>
            <Head title={title} />
            <AppSidebar />
            {/* overflow-x-clip : un contenu trop large ne doit pas faire glisser la barre du haut et la page sous la barre latérale fixe. */}
            <SidebarInset className="min-w-0 overflow-x-clip bg-surface">
                <header className="sticky top-0 z-10 flex h-16 shrink-0 items-center gap-3 border-b bg-white px-4 md:px-6">
                    {/* Bureau : replie/déplie la barre latérale ; mobile : ouvre le tiroir. */}
                    <SidebarTrigger className="-ml-1 text-muted hover:text-primary" />
                    <span className="truncate text-base font-medium text-gray-900 lg:hidden">{title}</span>
                    {/* Écrans larges : fil d'Ariane en texte fin à la place du titre. */}
                    <nav aria-label="Fil d’Ariane" className="hidden min-w-0 lg:block">
                        <ol className="flex items-center gap-1.5 text-sm font-light whitespace-nowrap text-muted">
                            {crumbs.map((crumb, index) => {
                                const last = index === crumbs.length - 1;

                                return (
                                    <Fragment key={`${crumb.label}-${index}`}>
                                        <li className={index === 0 ? 'flex shrink-0 items-center' : 'flex min-w-0 items-center'}>
                                            {crumb.href && !last ? (
                                                <a href={crumb.href} className="truncate hover:text-primary">
                                                    {crumb.label}
                                                </a>
                                            ) : (
                                                <span aria-current={last ? 'page' : undefined} className={last ? 'truncate text-gray-900' : undefined}>
                                                    {crumb.label}
                                                </span>
                                            )}
                                        </li>
                                        {!last && <Separateur />}
                                        {index === 0 && masques.length > 0 && (
                                            <>
                                                <NiveauxMasques niveaux={masques} />
                                                <Separateur />
                                            </>
                                        )}
                                    </Fragment>
                                );
                            })}
                        </ol>
                    </nav>
                    <div className="ml-auto flex items-center gap-3">
                        <CiteSelector />
                        <UserMenu />
                    </div>
                </header>
                <main className="page-enter flex-1 p-4 md:p-6">
                    {children}
                </main>
            </SidebarInset>
        </SidebarProvider>
    );
}

function Separateur() {
    return (
        <li aria-hidden className="flex shrink-0 items-center text-gray-400">
            <ChevronRight size={14} strokeWidth={1.25} />
        </li>
    );
}

/** « … » du fil d'Ariane : ouvre la liste des niveaux intermédiaires, qui restent ainsi accessibles. */
function NiveauxMasques({ niveaux }: { niveaux: Breadcrumb[] }) {
    return (
        <li className="flex shrink-0 items-center">
            <DropdownMenu>
                <DropdownMenuTrigger
                    aria-label="Afficher les niveaux masqués"
                    className="cursor-pointer rounded-sm px-1.5 outline-none hover:bg-soft hover:text-primary focus-visible:ring-2 focus-visible:ring-secondary data-[state=open]:bg-soft data-[state=open]:text-primary"
                >
                    …
                </DropdownMenuTrigger>
                <DropdownMenuContent align="start">
                    {niveaux.map((niveau, index) =>
                        niveau.href ? (
                            <DropdownMenuItem key={`${niveau.label}-${index}`} asChild>
                                <a href={niveau.href}>{niveau.label}</a>
                            </DropdownMenuItem>
                        ) : (
                            <DropdownMenuItem key={`${niveau.label}-${index}`} disabled>
                                {niveau.label}
                            </DropdownMenuItem>
                        ),
                    )}
                </DropdownMenuContent>
            </DropdownMenu>
        </li>
    );
}

/** Même logique que la coque Blade (<x-admin-shell>) pour garder un fil d'Ariane identique. */
function defaultBreadcrumbs(menu: MenuItem[], title: string, parent?: Breadcrumb): Breadcrumb[] {
    const crumbs: Breadcrumb[] = [];
    const accueil = menu[0];
    const rubrique = menu.find((item) => item.active);

    if (accueil && accueil !== rubrique) {
        crumbs.push({ label: 'Accueil', href: accueil.href });
    }
    if (rubrique && rubrique.label !== title) {
        crumbs.push({ label: rubrique.label, href: rubrique.href });
    }
    const module = rubrique?.children?.find((child) => child.active);
    if (module && module.label !== title) {
        crumbs.push({ label: module.label, href: module.href });
    }
    if (parent) {
        crumbs.push(parent);
    }
    crumbs.push({ label: title });

    return crumbs;
}
