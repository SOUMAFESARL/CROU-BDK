import type { ReactNode } from 'react';
import type { DataTableColumn } from '@/components/data-table/data-table';
import { initiales } from '@/lib/text';

/** Nom et prénoms d'un étudiant, envoyés séparément par le serveur (`App\Support\NomEtudiant`). */
export type NomPrenoms = { nom: string | null; prenoms: string | null };

type Options<T> = {
    /** Ligne sous le nom (n° de demande, matricule…). */
    sous?: (ligne: T) => ReactNode;
    /** Pastille à côté du nom (dérogation…). */
    apres?: (ligne: T) => ReactNode;
    /** Avatar aux initiales devant le nom. */
    avatar?: boolean;
    /** Texte affiché quand l'étudiant n'existe plus. */
    absent?: string;
    /** Nom et prénoms sans retour à la ligne (chacun reste sur une seule ligne). */
    uneLigne?: boolean;
};

/** « Nom Prénoms » en une ligne (confirmations, libellés accessibles). */
export const nomComplet = (etudiant: Partial<NomPrenoms> | null | undefined, absent = 'Étudiant') =>
    [etudiant?.nom, etudiant?.prenoms].filter(Boolean).join(' ') || absent;

/** Colonnes « Nom » et « Prénoms » d'un tableau de la liste d'étudiants (nom et prénoms toujours séparés). */
export function colonnesNomPrenoms<T>(acces: (ligne: T) => Partial<NomPrenoms> | null, options: Options<T> = {}): DataTableColumn<T>[] {
    const { sous, apres, avatar = false, absent = 'Étudiant supprimé', uneLigne = false } = options;

    return [
        {
            key: 'nom',
            header: 'Nom',
            className: uneLigne ? 'whitespace-nowrap' : undefined,
            cell: (ligne) => {
                const etudiant = acces(ligne);
                const detail = sous?.(ligne);
                return (
                    <div className="flex min-w-32 items-center gap-3">
                        {avatar && (
                            <span className="flex size-9 shrink-0 items-center justify-center rounded-full bg-soft text-xs font-medium text-primary" aria-hidden>
                                {initiales(nomComplet(etudiant, '?'))}
                            </span>
                        )}
                        <div className="min-w-0">
                            <p className={`flex items-center gap-2 font-medium text-gray-900 ${uneLigne ? 'flex-nowrap' : 'flex-wrap'}`}>
                                {etudiant?.nom || (etudiant?.prenoms ? '—' : absent)}
                                {apres?.(ligne)}
                            </p>
                            {detail && <p className="text-xs text-muted">{detail}</p>}
                        </div>
                    </div>
                );
            },
        },
        {
            key: 'prenoms',
            header: 'Prénoms',
            className: uneLigne ? 'whitespace-nowrap' : undefined,
            cell: (ligne) => <span className="text-gray-900">{acces(ligne)?.prenoms || '—'}</span>,
        },
    ];
}
