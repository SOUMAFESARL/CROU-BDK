import { ApercuPdfDialog } from '@/components/pdf/apercu-pdf-dialog';

type Props = {
    /** PDF affiché dans la page ; `?telecharger=1` l'enregistre. */
    url: string;
    description: string;
    open: boolean;
    onOpenChange: (open: boolean) => void;
};

/** Aperçu de la fiche de demande (PDF) : impression directe, ou téléchargement. */
export function FicheDemandeDialog({ url, description, open, onOpenChange }: Props) {
    return (
        <ApercuPdfDialog
            url={open ? url : null}
            titre="Fiche de demande"
            description={description}
            chargement="Préparation de la fiche…"
            onClose={() => onOpenChange(false)}
        />
    );
}
