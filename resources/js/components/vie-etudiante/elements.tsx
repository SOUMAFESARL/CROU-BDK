import { ChevronLeft, ChevronRight, FileText } from 'lucide-react';
import { useState, type ReactNode } from 'react';
import type { DataTableColumn } from '@/components/data-table/data-table';
import { SimpleTable } from '@/components/data-table/simple-table';
import { ICON } from '@/components/layout/app-sidebar';
import { LienPdf } from '@/components/pdf/lien-pdf';
import { AccordionContent, AccordionItem, AccordionTrigger } from '@/components/ui/accordion';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { SECTIONS, type CleSection } from '@/components/vie-etudiante/sections';
import type { Statut } from '@/components/vie-etudiante/types';
import { cn } from '@/lib/utils';

const PAR_PAGE = 10;

/** Bloc du dossier : section d'accordéon avec icône, titre et résumé visible même repliée. */
export function Bloc({ cle, resume, alerte = false, children }: { cle: CleSection; resume?: ReactNode; alerte?: boolean; children: ReactNode }) {
    const { titre, icone: Icone } = SECTIONS[cle];

    return (
        <AccordionItem value={cle}>
            <AccordionTrigger>
                <span className="flex size-9 shrink-0 items-center justify-center rounded-brand bg-soft text-primary" aria-hidden>
                    <Icone {...ICON} />
                </span>
                <span className="flex min-w-0 flex-1 flex-col gap-0.5 sm:flex-row sm:items-center sm:justify-between sm:gap-3">
                    <span>{titre}</span>
                    {resume && <span className={cn('text-xs font-normal', alerte ? 'text-red-700' : 'text-muted')}>{resume}</span>}
                </span>
            </AccordionTrigger>
            <AccordionContent>{children}</AccordionContent>
        </AccordionItem>
    );
}

/** Message d'un bloc sans donnée. */
export const Vide = ({ children }: { children: ReactNode }) => <p className="px-4 py-6 text-center text-sm text-muted">{children}</p>;

/** Intertitre à l'intérieur d'un bloc. */
export const SousTitre = ({ children }: { children: ReactNode }) => <h3 className="border-b bg-surface/60 px-4 py-2 text-xs font-medium text-gray-900">{children}</h3>;

/** Tableau d'un bloc : 10 lignes par page, pagination dans la page (toutes les lignes sont déjà chargées). */
export function TableauBloc<T extends { id: string }>({ colonnes, lignes, vide }: { colonnes: DataTableColumn<T>[]; lignes: T[]; vide: string }) {
    const [page, setPage] = useState(1);
    const pages = Math.max(1, Math.ceil(lignes.length / PAR_PAGE));
    const courante = Math.min(page, pages);

    if (lignes.length === 0) return <Vide>{vide}</Vide>;

    return (
        <>
            <SimpleTable columns={colonnes} rows={lignes.slice((courante - 1) * PAR_PAGE, courante * PAR_PAGE)} rowKey={(ligne) => ligne.id} />
            {pages > 1 && (
                <div className="flex items-center justify-between gap-3 border-t px-4 py-2 text-sm text-muted">
                    <span>
                        Page {courante} sur {pages} · {lignes.length} lignes
                    </span>
                    <span className="flex gap-2">
                        <Button variant="secondary" size="sm" aria-label="Page précédente" disabled={courante === 1} onClick={() => setPage(courante - 1)}>
                            <ChevronLeft {...ICON} aria-hidden />
                        </Button>
                        <Button variant="secondary" size="sm" aria-label="Page suivante" disabled={courante === pages} onClick={() => setPage(courante + 1)}>
                            <ChevronRight {...ICON} aria-hidden />
                        </Button>
                    </span>
                </div>
            )}
        </>
    );
}

export const BadgeStatut = ({ statut }: { statut: Statut }) => <Badge variant={statut.ton}>{statut.libelle}</Badge>;

/** PDF ouvert dans le volet d'aperçu (reçu, fiche, décompte…) ; rien si l'agent n'y a pas accès. */
export function LienDocument({ href, titre, fichierDepose, children }: { href: string | null; titre: string; fichierDepose?: boolean; children: ReactNode }) {
    if (!href) return null;
    return (
        <LienPdf
            href={href}
            titre={titre}
            fichierDepose={fichierDepose}
            className="inline-flex items-center gap-1.5 rounded-brand text-sm font-medium whitespace-nowrap text-primary hover:underline focus-visible:ring-2 focus-visible:ring-secondary focus-visible:outline-none"
        >
            <FileText {...ICON} aria-hidden /> {children}
        </LienPdf>
    );
}

/** Informations « terme : valeur » sur plusieurs colonnes ; une valeur absente est signalée. */
export function Fiche({ lignes }: { lignes: [terme: string, valeur: ReactNode][] }) {
    return (
        <dl className="grid grid-cols-1 gap-x-6 gap-y-3 text-sm sm:grid-cols-2 xl:grid-cols-3">
            {lignes.map(([terme, valeur]) => (
                <div key={terme} className="min-w-0">
                    <dt className="text-xs text-muted">{terme}</dt>
                    <dd className="break-words text-gray-900">{valeur === null || valeur === undefined || valeur === '' ? <span className="text-muted">Non renseigné</span> : valeur}</dd>
                </div>
            ))}
        </dl>
    );
}

/** Texte principal d'une cellule et précision en dessous. */
export function Cellule({ children, sous }: { children: ReactNode; sous?: ReactNode }) {
    return (
        <div className="min-w-32">
            <div className="text-gray-900">{children || '—'}</div>
            {sous && <div className="text-xs whitespace-normal text-muted">{sous}</div>}
        </div>
    );
}
