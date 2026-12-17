import { CalendarOff, X } from 'lucide-react';
import type { ReactNode } from 'react';
import type { AbsenceLigne } from '@/components/absences/traiter-dialog';
import { ICON } from '@/components/layout/app-sidebar';
import { Badge } from '@/components/ui/badge';
import { Sheet, SheetClose, SheetContent, SheetDescription, SheetTitle } from '@/components/ui/sheet';
import { dateFr } from '@/lib/text';
import { cn } from '@/lib/utils';
import type { TypeAbsence } from '@/schemas/absence';

type Statut = AbsenceLigne['statut'];

/** Panneau latéral : détails d'une demande d'absence et décision prise. */
export function AbsenceDetailsSheet({ ligne, types, onClose }: { ligne: AbsenceLigne | null; types: Record<TypeAbsence, string>; onClose: () => void }) {
    return (
        <AbsencePanneau ouvert={ligne !== null} onClose={onClose}>
            {ligne && <Contenu ligne={ligne} types={types} />}
        </AbsencePanneau>
    );
}

/** Cadre du panneau de détails, commun à l'administration et à l'espace étudiant. */
export function AbsencePanneau({ ouvert, onClose, children }: { ouvert: boolean; onClose: () => void; children: ReactNode }) {
    return (
        <Sheet open={ouvert} onOpenChange={(valeur) => !valeur && onClose()}>
            <SheetContent side="right" showCloseButton={false} className="w-full gap-0 p-0 sm:max-w-md">
                {children}
            </SheetContent>
        </Sheet>
    );
}

export function AbsenceEntete({ titre, detail, statut, avecIcone = false }: { titre: string; detail: string; statut: Statut; avecIcone?: boolean }) {
    return (
        <header className="flex items-start gap-3 border-b px-5 py-4">
            {avecIcone && (
                <span className="flex size-11 shrink-0 items-center justify-center rounded-brand bg-soft text-primary" aria-hidden>
                    <CalendarOff {...ICON} />
                </span>
            )}
            <div className="min-w-0 flex-1">
                <SheetDescription className="text-xs text-muted">{detail}</SheetDescription>
                <SheetTitle className="text-lg font-medium break-words text-gray-900">{titre}</SheetTitle>
                <Badge variant={statut.ton} className="mt-2">
                    {statut.libelle}
                </Badge>
            </div>
            <SheetClose className="inline-flex size-8 cursor-pointer items-center justify-center rounded-brand text-muted transition-colors hover:bg-soft hover:text-primary focus-visible:ring-2 focus-visible:ring-secondary focus-visible:outline-none">
                <X {...ICON} aria-hidden />
                <span className="sr-only">Fermer</span>
            </SheetClose>
        </header>
    );
}

function Contenu({ ligne, types }: { ligne: AbsenceLigne; types: Record<TypeAbsence, string> }) {
    const rejetee = ligne.statut.code === 'rejetee';

    return (
        <>
            <AbsenceEntete titre={ligne.etudiant ?? 'Étudiant supprimé'} detail={`Demande ${ligne.numero} · ${dateFr(ligne.date)}`} statut={ligne.statut} avecIcone />

            <div className="min-h-0 flex-1 space-y-6 overflow-y-auto px-5 py-5">
                <Section titre="Absence demandée">
                    <Liste
                        lignes={[
                            ['Départ', ligne.depart],
                            ['Retour', ligne.retour],
                            ['Durée', ligne.duree],
                            ['Type', types[ligne.type]],
                        ]}
                    />
                </Section>
                <Section titre="Motif">
                    <Texte>{ligne.motif}</Texte>
                </Section>
                <Section titre="Étudiant">
                    <Liste
                        lignes={[
                            ligne.numero_table ? ['N° de table au bac', ligne.numero_table] : ['Matricule', ligne.matricule],
                            ['Téléphone', ligne.telephone],
                            ['Chambre', ligne.chambre],
                            ['Lit', ligne.lit],
                            ['Bâtiment', ligne.batiment],
                            ['Cité', ligne.cite],
                        ]}
                    />
                </Section>
                {ligne.decidee_le && (
                    <Section titre="Décision">
                        <Liste
                            lignes={[
                                [rejetee ? 'Rejetée par' : 'Accordée par', ligne.decideur],
                                ['Date', dateFr(ligne.decidee_le)],
                            ]}
                        />
                        {ligne.commentaire && (
                            <div className="mt-3">
                                <p className="mb-1 text-xs text-muted">{rejetee ? 'Motif du rejet' : 'Observation'}</p>
                                <Texte className={rejetee ? 'bg-red-50' : 'bg-soft'}>{ligne.commentaire}</Texte>
                            </div>
                        )}
                    </Section>
                )}
            </div>
        </>
    );
}

export function Section({ titre, children }: { titre: string; children: ReactNode }) {
    return (
        <section>
            <h3 className="mb-2 text-sm font-medium text-gray-900">{titre}</h3>
            {children}
        </section>
    );
}

export function Liste({ lignes, className }: { lignes: [string, string | number | null][]; className?: string }) {
    return (
        <dl className={cn('divide-y rounded-brand border', className)}>
            {lignes.map(([libelle, valeur]) => (
                <div key={libelle} className="flex justify-between gap-4 px-3.5 py-2.5 text-sm">
                    <dt className="shrink-0 text-muted">{libelle}</dt>
                    <dd className="min-w-0 text-right break-words text-gray-900 tabular-nums">{valeur || <span className="text-muted">Non renseigné</span>}</dd>
                </div>
            ))}
        </dl>
    );
}

export function Texte({ children, className }: { children: ReactNode; className?: string }) {
    return <p className={cn('rounded-brand bg-surface px-3.5 py-2.5 text-sm break-words whitespace-pre-line text-gray-900', className)}>{children}</p>;
}
