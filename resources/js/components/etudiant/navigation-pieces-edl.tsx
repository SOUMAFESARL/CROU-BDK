import { CircleCheck } from "lucide-react";
import { ICON } from "@/components/layout/app-sidebar";
import { cn } from "@/lib/utils";
import type { EntreeSaisie } from "@/schemas/etat-des-lieux";

/**
 * Étape « Pièces » : rang de la catégorie affichée et accès direct à chacune ; coche verte quand tous ses éléments
 * ont un état, pastille rouge quand elle contient une erreur. Partagée par les états des lieux d'entrée et de sortie.
 */
export function NavigationPieces({
    pieces,
    erreurs,
    courante,
    onChoisir,
}: {
    pieces: EntreeSaisie["pieces"];
    /** Erreurs de saisie par pièce (`errors.pieces` de React Hook Form). */
    erreurs?: { [index: number]: unknown };
    courante: number;
    onChoisir: (index: number) => void;
}) {
    return (
        <div className="flex flex-col gap-2">
            <p className="text-xs text-muted">
                Catégorie <span className="font-medium text-gray-900 tabular-nums">{courante + 1}</span> sur <span className="tabular-nums">{pieces.length}</span>
            </p>
            <nav aria-label="Catégories de l’état des lieux" className="-mx-1 flex gap-2 overflow-x-auto px-1 pb-1 [scrollbar-width:none]! [&::-webkit-scrollbar]:hidden!">
                {pieces.map((piece, index) => {
                    const complete = piece.elements.length > 0 && piece.elements.every((e) => !!e.etat);
                    const enErreur = !!erreurs?.[index];
                    const active = index === courante;
                    return (
                        <button
                            key={index}
                            type="button"
                            onClick={() => onChoisir(index)}
                            aria-current={active ? "step" : undefined}
                            className={cn(
                                "inline-flex h-9 shrink-0 items-center gap-1.5 rounded-brand border px-3.5 text-sm whitespace-nowrap transition-colors focus-visible:ring-2 focus-visible:ring-secondary focus-visible:outline-none",
                                active ? "border-primary bg-primary text-white" : enErreur ? "border-red-400 bg-white text-red-700 hover:bg-red-50" : "border-gray-300 bg-white text-muted hover:bg-surface",
                            )}
                        >
                            {complete && !enErreur && <CircleCheck {...ICON} size={16} className={active ? "text-white" : "text-secondary"} aria-hidden />}
                            {piece.nom.trim() || `Pièce ${index + 1}`}
                            {complete && !enErreur && <span className="sr-only">(complète)</span>}
                            {enErreur && <span className="sr-only">(à corriger)</span>}
                        </button>
                    );
                })}
            </nav>
        </div>
    );
}
