import { ChevronDown, Download, FileSpreadsheet, Printer } from 'lucide-react';
import { ICON } from '@/components/layout/app-sidebar';
import { LienPdf } from '@/components/pdf/lien-pdf';
import { Button } from '@/components/ui/button';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';

/** Liens d'export de la liste affichée (filtres en cours) ; une option absente n'est pas proposée. */
export type ExportsListe = { excel?: string; pdf?: string };

/** Bouton « Exporter » de la barre de filtres : classeur Excel téléchargé, ou PDF affiché dans une fenêtre pour l'imprimer. Absent sans le droit d'exporter (`exports` null). */
export function MenuExport({ exports, vide }: { exports: ExportsListe | null; vide: boolean }) {
    if (!exports) {
        return null;
    }

    return (
        <DropdownMenu modal={false}>
            <DropdownMenuTrigger asChild>
                <Button variant="secondary" size="sm" className="h-10 px-4" disabled={vide} title={vide ? 'Aucun élément à exporter' : undefined}>
                    <Download {...ICON} aria-hidden />
                    Exporter
                    <ChevronDown {...ICON} aria-hidden />
                </Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="end" className="w-48">
                {exports.excel && (
                    <DropdownMenuItem asChild className="cursor-pointer gap-2.5 py-2">
                        <a href={exports.excel}>
                            <FileSpreadsheet {...ICON} className="text-primary" aria-hidden />
                            Excel (.xlsx)
                        </a>
                    </DropdownMenuItem>
                )}
                {exports.pdf && (
                    <DropdownMenuItem asChild className="cursor-pointer gap-2.5 py-2">
                        <LienPdf href={exports.pdf} titre="Liste à imprimer">
                            <Printer {...ICON} className="text-primary" aria-hidden />
                            Imprimer (PDF)
                        </LienPdf>
                    </DropdownMenuItem>
                )}
            </DropdownMenuContent>
        </DropdownMenu>
    );
}
