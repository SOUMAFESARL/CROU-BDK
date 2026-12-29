import { Download, Printer, X } from 'lucide-react';
import { Dialog as DialogPrimitive } from 'radix-ui';
import { useEffect, useRef, useState } from 'react';
import { ICON } from '@/components/layout/app-sidebar';
import { autreSite, LecteurPdf, lecteurNatifAbsent } from '@/components/pdf/lecteur-pdf';
import { buttonVariants } from '@/components/ui/button';
import { cn } from '@/lib/utils';

type Props = {
    ouvert: boolean;
    /**
     * Ancré : la page reste utilisable et se resserre à gauche du volet (admin.css), comme la liste de l'Explorateur
     * Windows. Sinon, volet au-dessus de la page assombrie (petit écran, ou ouverture depuis une fenêtre).
     */
    ancre: boolean;
    /** PDF affiché (réponse `inline`). */
    url: string;
    /** Enregistrement du fichier ; par défaut `url` avec `telecharger=1`. */
    telechargement?: string;
    titre: string;
    description?: string;
    /** Message pendant la génération du PDF. */
    chargement?: string;
    onClose: () => void;
    /** Volet refermé : rend le focus à l'élément qui l'a ouvert. */
    onFerme: () => void;
};

/** Ajoute `telecharger=1` à l'adresse de l'aperçu (convention des PDF affichés puis enregistrés). */
const urlTelechargement = (url: string) => `${url}${url.includes('?') ? '&' : '?'}telecharger=1`;

const BOUTON = cn(buttonVariants({ variant: 'ghost', size: 'icon' }), 'shrink-0');

/** Volet d'aperçu d'un PDF, à droite de l'écran sur toute la hauteur, avec téléchargement et impression. */
export function VoletApercu({ ouvert, ancre, url, telechargement, titre, description, chargement, onClose, onFerme }: Props) {
    const pages = useRef<HTMLDivElement>(null);
    const [fichier, setFichier] = useState<Blob | null>(null);
    const imprimer = useImpression(fichier, url);
    const adresseFichier = telechargement ?? urlTelechargement(url);

    return (
        <DialogPrimitive.Root open={ouvert} onOpenChange={(etat) => !etat && onClose()} modal={!ancre}>
            <DialogPrimitive.Portal>
                {!ancre && (
                    <DialogPrimitive.Overlay className="fixed inset-0 z-50 bg-black/40 data-[state=closed]:animate-out data-[state=closed]:fade-out-0 data-[state=open]:animate-in data-[state=open]:fade-in-0 print:hidden" />
                )}
                <DialogPrimitive.Content
                    data-slot="volet-apercu"
                    data-ancre={ancre || undefined}
                    {...(!description && { 'aria-describedby': undefined })}
                    onOpenAutoFocus={(event) => {
                        event.preventDefault();
                        // `focusVisible: false` : pas de contour à l'ouverture, il reste réservé à la touche Tab.
                        const focaliser = () => pages.current?.focus({ preventScroll: true, focusVisible: false } as FocusOptions);
                        focaliser();
                        // Ouvert depuis un menu : celui-ci retient le focus jusqu'à la fin de sa fermeture.
                        window.setTimeout(() => document.activeElement === document.body && focaliser(), 250);
                    }}
                    onCloseAutoFocus={(event) => {
                        event.preventDefault();
                        onFerme();
                    }}
                    // Ancré : cliquer dans la page ne ferme pas le volet, un autre document y remplace le premier.
                    onInteractOutside={(event) => ancre && event.preventDefault()}
                    className={cn(
                        'fixed inset-y-0 right-0 flex w-full flex-col border-l bg-white shadow-lg duration-200 focus:outline-none print:hidden',
                        'data-[state=closed]:animate-out data-[state=closed]:slide-out-to-right data-[state=open]:animate-in data-[state=open]:slide-in-from-right motion-reduce:animate-none',
                        ancre ? 'z-40 max-w-(--largeur-volet-apercu)' : 'z-50 sm:max-w-[min(46rem,92vw)]',
                    )}
                >
                    <header className="flex h-16 shrink-0 items-center gap-1 border-b pr-3 pl-4">
                        <div className="min-w-0 flex-1">
                            <DialogPrimitive.Title title={titre} className="truncate text-base font-medium text-gray-900">
                                {titre}
                            </DialogPrimitive.Title>
                            {description && (
                                <DialogPrimitive.Description title={description} className="truncate text-xs text-muted">
                                    {description}
                                </DialogPrimitive.Description>
                            )}
                        </div>
                        <a
                            href={adresseFichier}
                            {...(autreSite(adresseFichier) ? { target: '_blank', rel: 'noopener noreferrer' } : { download: '' })}
                            title="Télécharger"
                            aria-label="Télécharger"
                            className={BOUTON}
                        >
                            <Download {...ICON} aria-hidden />
                        </a>
                        {!lecteurNatifAbsent() && (
                            <button type="button" title="Imprimer" aria-label="Imprimer" disabled={!fichier} onClick={imprimer} className={BOUTON}>
                                <Printer {...ICON} aria-hidden />
                            </button>
                        )}
                        <DialogPrimitive.Close title="Fermer" aria-label="Fermer" className={BOUTON}>
                            <X {...ICON} aria-hidden />
                        </DialogPrimitive.Close>
                    </header>
                    <LecteurPdf ref={pages} url={url} titre={titre} chargement={chargement} onFichier={setFichier} className="flex-1" />
                </DialogPrimitive.Content>
            </DialogPrimitive.Portal>
        </DialogPrimitive.Root>
    );
}

/** Impression du fichier affiché : le lecteur du navigateur l'ouvre dans un cadre invisible, sans quitter la page. */
function useImpression(fichier: Blob | null, url: string) {
    const retirer = useRef(() => {});
    // Le cadre reste en place tant que le document est affiché : le retirer plus tôt annulerait l'impression en cours.
    useEffect(() => () => retirer.current(), [fichier]);

    return () => {
        if (!fichier) return;
        retirer.current();
        const adresse = URL.createObjectURL(fichier);
        const cadre = document.createElement('iframe');
        cadre.style.cssText = 'position:fixed;width:0;height:0;border:0;visibility:hidden';
        cadre.onload = () => {
            try {
                cadre.contentWindow!.focus();
                cadre.contentWindow!.print();
            } catch {
                // Lecteur sans impression intégrée : le document s'ouvre dans un onglet, d'où il peut être imprimé.
                window.open(url, '_blank', 'noopener');
            }
        };
        cadre.src = adresse;
        document.body.append(cadre);
        retirer.current = () => {
            cadre.remove();
            URL.revokeObjectURL(adresse);
            retirer.current = () => {};
        };
    };
}
