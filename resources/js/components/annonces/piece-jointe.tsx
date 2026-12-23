import { Paperclip } from 'lucide-react';
import { useState } from 'react';
import { ICON } from '@/components/layout/app-sidebar';
import { LienPdf } from '@/components/pdf/lien-pdf';
import { cn } from '@/lib/utils';

/** Pièce jointe d'une annonce (App\Services\AnnoncePiecesJointes). */
export type PieceJointe = {
    url: string;
    nom: string;
    /** Image affichée dans le panneau ; sinon simple lien (PDF, Word). */
    image: boolean;
};

/** Pièces jointes d'une annonce, dans le panneau de lecture (admin et espace étudiant). */
export function PiecesJointes({ pieces }: { pieces: PieceJointe[] }) {
    if (pieces.length === 0) return null;

    return (
        <section>
            <h3 className="mb-1.5 text-sm font-medium text-gray-900">Pièces jointes</h3>
            <ul className="flex flex-col gap-2">
                {pieces.map((piece, index) => (
                    <li key={piece.url}>
                        <Piece piece={piece} numero={index + 1} />
                    </li>
                ))}
            </ul>
        </section>
    );
}

const FOCUS = 'focus-visible:ring-2 focus-visible:ring-secondary focus-visible:outline-none';
const LIEN = 'inline-flex max-w-full items-center gap-1.5 text-sm text-primary hover:underline';

const NomFichier = ({ nom }: { nom: string }) => (
    <>
        <Paperclip {...ICON} size={16} className="shrink-0" />
        <span className="truncate">{nom}</span>
    </>
);

/** Image affichée sur place (clic : taille réelle dans un nouvel onglet), lien si elle est illisible ; PDF : fenêtre d'aperçu ; autre fichier : nouvel onglet. */
function Piece({ piece, numero }: { piece: PieceJointe; numero: number }) {
    const [illisible, setIllisible] = useState(false);
    const image = !illisible;

    if (!piece.image) {
        return (
            <LienPdf href={piece.url} titre={piece.nom} fichierDepose className={cn(FOCUS, LIEN)}>
                <NomFichier nom={piece.nom} />
            </LienPdf>
        );
    }

    return (
        <a
            href={piece.url}
            target="_blank"
            rel="noopener noreferrer"
            title={image ? 'Ouvrir l’image en taille réelle' : undefined}
            className={cn(
                FOCUS,
                image ? 'block overflow-hidden rounded-brand border bg-surface' : LIEN,
            )}
        >
            {image ? (
                <img
                    src={piece.url}
                    alt={`Image jointe ${numero}`}
                    onError={() => setIllisible(true)}
                    className="mx-auto max-h-[60vh] w-auto max-w-full object-contain"
                />
            ) : (
                <NomFichier nom={piece.nom} />
            )}
        </a>
    );
}
