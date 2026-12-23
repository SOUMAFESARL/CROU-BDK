import { Download, Loader2, Printer } from 'lucide-react';
import { useRef, useState } from 'react';
import { ICON } from '@/components/layout/app-sidebar';
import { Button, buttonVariants } from '@/components/ui/button';
import { Dialog, DialogBody, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { cn } from '@/lib/utils';

type Props = {
    /** PDF affiché dans la fenêtre (réponse `inline`). */
    url: string | null;
    /** Enregistrement du fichier ; par défaut `url` avec `telecharger=1`. */
    telechargement?: string | null;
    titre: string;
    description?: string;
    /** Message pendant la génération du PDF. */
    chargement?: string;
    onClose: () => void;
};

/** Ajoute `telecharger=1` à l'adresse de l'aperçu (convention des PDF affichés puis enregistrés). */
export const urlTelechargement = (url: string) => `${url}${url.includes('?') ? '&' : '?'}telecharger=1`;

/** Lecteur PDF absent (navigateurs mobiles surtout) : le cadre resterait vide. */
const lecteurAbsent = () => navigator.pdfViewerEnabled === false;

/** Fichier d'un autre site : l'attribut `download` y est ignoré, un onglet évite de quitter l'application. */
const autreSite = (url: string) => new URL(url, window.location.href).origin !== window.location.origin;

/** Aperçu d'un PDF dans une fenêtre, avant son téléchargement ou son impression. Ouvert tant que `url` est renseignée. */
export function ApercuPdfDialog({ url, telechargement, titre, description, chargement = 'Préparation du document…', onClose }: Props) {
    const cadre = useRef<HTMLIFrameElement>(null);
    const [charge, setCharge] = useState(false);
    const sansLecteur = lecteurAbsent();
    const adresseFichier = url && (telechargement ?? urlTelechargement(url));

    const changer = (ouvert: boolean) => {
        if (ouvert) return;
        setCharge(false);
        onClose();
    };

    const imprimer = () => {
        try {
            const fenetre = cadre.current?.contentWindow;
            if (!fenetre) throw new Error('Aperçu indisponible');
            fenetre.focus();
            fenetre.print();
        } catch {
            // Lecteur PDF sans impression intégrée : le document s'ouvre dans un onglet, d'où il peut être imprimé.
            if (url) window.open(url, '_blank', 'noopener');
        }
    };

    return (
        <Dialog open={url !== null} onOpenChange={changer}>
            <DialogContent className="h-[calc(100dvh-2rem)] max-w-4xl">
                <DialogHeader>
                    <DialogTitle>{titre}</DialogTitle>
                    {description && <DialogDescription>{description}</DialogDescription>}
                </DialogHeader>
                <DialogBody className="relative bg-surface p-0">
                    {!charge && !sansLecteur && (
                        <p role="status" className="absolute inset-0 flex items-center justify-center gap-2 text-sm text-muted">
                            <Loader2 {...ICON} className="animate-spin" aria-hidden /> {chargement}
                        </p>
                    )}
                    {url && sansLecteur && (
                        <div className="flex h-full flex-col items-center justify-center gap-3 p-6 text-center text-sm text-muted">
                            <p>Votre navigateur ne peut pas afficher les PDF dans la page. Téléchargez le document ou ouvrez-le séparément.</p>
                            <a href={url} target="_blank" rel="noopener noreferrer" className={cn(buttonVariants({ variant: 'outline' }), 'font-medium')}>
                                Ouvrir le document
                            </a>
                        </div>
                    )}
                    {url && !sansLecteur && <iframe ref={cadre} src={url} title={`Aperçu : ${titre}`} onLoad={() => setCharge(true)} className="relative size-full border-0" />}
                </DialogBody>
                <DialogFooter>
                    {adresseFichier && (
                        <a href={adresseFichier} {...(autreSite(adresseFichier) ? { target: '_blank', rel: 'noopener noreferrer' } : { download: '' })} className={cn(buttonVariants({ variant: 'outline' }), 'font-medium')}>
                            <Download {...ICON} aria-hidden /> Télécharger
                        </a>
                    )}
                    {!sansLecteur && (
                        <Button onClick={imprimer} disabled={!charge} className="font-medium">
                            <Printer {...ICON} aria-hidden /> Imprimer
                        </Button>
                    )}
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
