import { CircleArrowDown, CircleArrowUp, FileSearch, Loader2, ZoomIn, ZoomOut, type LucideIcon } from 'lucide-react';
import { useEffect, useRef, useState, type Ref } from 'react';
import { ICON } from '@/components/layout/app-sidebar';
import { Button, buttonVariants } from '@/components/ui/button';
import { chargerPdfjs, type Visionneuse } from '@/lib/pdfjs';
import { cn } from '@/lib/utils';

/** `natif` : lecteur du navigateur, quand pdf.js ne peut pas lire le fichier (autre site) ou n'a pas pu être chargé. */
type Etat = { phase: 'chargement' } | { phase: 'pret'; total: number } | { phase: 'natif' } | { phase: 'erreur'; message: string };

type Props = {
    /** PDF à afficher (réponse `inline`, fichier déposé ou adresse `blob:`). */
    url: string;
    titre: string;
    /** Message pendant la génération du PDF. */
    chargement?: string;
    /** Fichier reçu (pour l'impression), `null` quand il n'est plus affiché. */
    onFichier?: (fichier: Blob | null) => void;
    /** Zone des pages, qui défile au clavier une fois le focus reçu. */
    ref?: Ref<HTMLDivElement>;
    className?: string;
};

/** Message destiné à l'utilisateur ; les autres erreurs donnent `ILLISIBLE`. */
class ErreurDocument extends Error {}

const ILLISIBLE = 'Ce document ne peut pas être affiché. Réessayez ou ouvrez-le séparément.';

/** Fichier d'un autre site : sa lecture par script est bloquée par le navigateur. */
export const autreSite = (url: string) => new URL(url, window.location.href).origin !== window.location.origin;

/** Lecteur PDF du navigateur absent (navigateurs mobiles surtout) : ni cadre natif, ni impression. */
export const lecteurNatifAbsent = () => navigator.pdfViewerEnabled === false;

async function recupererPdf(url: string, signal: AbortSignal): Promise<Blob> {
    const reponse = await fetch(url, { signal, headers: { Accept: 'application/pdf' } });
    if (reponse.status === 403) throw new ErreurDocument('Vous n’avez pas l’autorisation de consulter ce document.');
    if (reponse.status === 404 || reponse.status === 410) throw new ErreurDocument('Ce document est introuvable ou n’est plus disponible.');
    if (!reponse.ok) throw new ErreurDocument(ILLISIBLE);

    const fichier = await reponse.blob();
    if (!(await fichier.slice(0, 1024).text()).includes('%PDF-')) {
        // Redirection vers une page (connexion, retour avec message) à la place du document.
        throw new ErreurDocument(reponse.redirected ? 'Ce document n’est pas disponible. Actualisez la page : votre session a peut-être expiré.' : ILLISIBLE);
    }
    return new Blob([fichier], { type: 'application/pdf' });
}

/**
 * Lecteur PDF de la plateforme, sur le modèle du volet d'aperçu de Windows : pages empilées sur fond sombre et barre du
 * bas (page précédente / suivante, zoom, « 1 sur 6 »). Même rendu sur tous les navigateurs, téléphones compris.
 */
export function LecteurPdf({ url, titre, chargement = 'Préparation du document…', onFichier, ref, className }: Props) {
    const cadre = useRef<HTMLDivElement>(null);
    const visionneuse = useRef<Visionneuse['lecteur'] | null>(null);
    const [etat, setEtat] = useState<Etat>({ phase: 'chargement' });
    const [page, setPage] = useState(1);
    const [enLargeur, setEnLargeur] = useState(true);
    const [essai, setEssai] = useState(0);

    useEffect(() => {
        const zone = cadre.current;
        if (!zone) return;
        setPage(1);
        if (autreSite(url)) {
            setEtat({ phase: 'natif' });
            return;
        }
        setEtat({ phase: 'chargement' });

        const abandon = new AbortController();
        const { signal } = abandon;
        let liberer = () => {};

        const ouvrir = async () => {
            const [fichier, pdfjs] = await Promise.all([recupererPdf(url, signal), chargerPdfjs().catch(() => null)]);
            const donnees = await fichier.arrayBuffer();
            if (signal.aborted) return;
            if (!pdfjs) {
                onFichier?.(fichier);
                setEtat({ phase: 'natif' });
                return;
            }

            const tache = pdfjs.ouvrirDocument(donnees);
            liberer = () => void tache.destroy();
            const pdf = await tache.promise;
            if (signal.aborted) return;

            const { evenements, liens, lecteur } = pdfjs.creerVisionneuse(zone, signal);
            visionneuse.current = lecteur;
            evenements.on('pagesinit', () => {
                lecteur.currentScaleValue = 'page-width';
            });
            evenements.on('pagechanging', ({ pageNumber }: { pageNumber: number }) => setPage(pageNumber));
            evenements.on('scalechanging', ({ presetValue }: { presetValue?: string }) => setEnLargeur(presetValue === 'page-width'));
            lecteur.setDocument(pdf);
            liens.setDocument(pdf);

            // Volet ou fenêtre redimensionnés : le zoom « largeur » ou « page entière » suit la place disponible.
            const observateur = new ResizeObserver(() => {
                if (Number.isNaN(Number(lecteur.currentScaleValue))) lecteur.currentScaleValue = `${lecteur.currentScaleValue}`;
                lecteur.update();
            });
            observateur.observe(zone);
            liberer = () => {
                observateur.disconnect();
                lecteur.setDocument(null);
                void tache.destroy();
            };

            onFichier?.(fichier);
            setEtat({ phase: 'pret', total: pdf.numPages });
        };

        ouvrir().catch((erreur: unknown) => {
            if (!signal.aborted) setEtat({ phase: 'erreur', message: erreur instanceof ErreurDocument ? erreur.message : ILLISIBLE });
        });

        return () => {
            abandon.abort();
            visionneuse.current = null;
            liberer();
            onFichier?.(null);
        };
    }, [url, essai, onFichier]);

    const pret = etat.phase === 'pret';
    const total = pret ? etat.total : 0;

    return (
        <div className={cn('flex min-h-0 flex-col overflow-hidden bg-muted text-white', className)}>
            <div className="relative min-h-0 flex-1">
                <div
                    ref={(zone) => {
                        cadre.current = zone;
                        if (typeof ref === 'function') ref(zone);
                        else if (ref) ref.current = zone;
                    }}
                    tabIndex={0}
                    role="region"
                    aria-label={`Aperçu : ${titre}`}
                    className="lecteur-pdf-pages"
                >
                    <div className="pdfViewer" />
                </div>

                {etat.phase === 'chargement' && (
                    <p role="status" className="absolute inset-0 flex items-center justify-center gap-2 p-6 text-sm">
                        <Loader2 {...ICON} className="animate-spin" aria-hidden /> {chargement}
                    </p>
                )}
                {etat.phase === 'natif' && !lecteurNatifAbsent() && <iframe src={url} title={`Aperçu : ${titre}`} className="absolute inset-0 size-full border-0 bg-white" />}
                {(etat.phase === 'erreur' || (etat.phase === 'natif' && lecteurNatifAbsent())) && (
                    <div role="alert" className="absolute inset-0 flex flex-col items-center justify-center gap-4 p-6 text-center text-sm">
                        <p className="max-w-sm">{etat.phase === 'erreur' ? etat.message : 'Votre navigateur ne peut pas afficher ce document dans la page. Ouvrez-le séparément.'}</p>
                        <div className="flex flex-wrap justify-center gap-2">
                            {etat.phase === 'erreur' && (
                                <Button variant="outline" size="sm" className="font-medium" onClick={() => setEssai((n) => n + 1)}>
                                    Réessayer
                                </Button>
                            )}
                            <a href={url} target="_blank" rel="noopener noreferrer" className={cn(buttonVariants({ variant: 'outline', size: 'sm' }), 'font-medium')}>
                                Ouvrir le document
                            </a>
                        </div>
                    </div>
                )}
            </div>

            {pret && (
                <div role="toolbar" aria-label="Navigation dans le document" className="flex h-11 shrink-0 items-center gap-1 bg-black/30 px-2">
                    <BoutonBarre icone={CircleArrowUp} libelle="Page précédente" disabled={page <= 1} onClick={() => visionneuse.current?.previousPage()} />
                    <BoutonBarre icone={CircleArrowDown} libelle="Page suivante" disabled={page >= total} onClick={() => visionneuse.current?.nextPage()} />
                    <span aria-hidden className="mx-1 h-5 w-px bg-white/25" />
                    <BoutonBarre icone={ZoomOut} libelle="Réduire" onClick={() => visionneuse.current?.decreaseScale()} />
                    <BoutonBarre icone={ZoomIn} libelle="Agrandir" onClick={() => visionneuse.current?.increaseScale()} />
                    <BoutonBarre
                        icone={FileSearch}
                        libelle={enLargeur ? 'Afficher la page entière' : 'Ajuster à la largeur'}
                        onClick={() => {
                            if (visionneuse.current) visionneuse.current.currentScaleValue = enLargeur ? 'page-fit' : 'page-width';
                        }}
                    />
                    <p aria-live="polite" className="ml-auto pr-2 text-sm whitespace-nowrap tabular-nums">
                        <span className="sr-only">Page </span>
                        {page} sur {total}
                    </p>
                </div>
            )}
        </div>
    );
}

function BoutonBarre({ icone: Icone, libelle, disabled, onClick }: { icone: LucideIcon; libelle: string; disabled?: boolean; onClick: () => void }) {
    return (
        <button
            type="button"
            title={libelle}
            aria-label={libelle}
            // Pas `disabled` : le bouton perdrait le focus clavier en arrivant à la dernière page.
            aria-disabled={disabled}
            onClick={disabled ? undefined : onClick}
            className="inline-flex size-9 cursor-pointer items-center justify-center rounded-brand text-white transition-colors hover:bg-white/15 focus-visible:ring-2 focus-visible:ring-secondary focus-visible:outline-none aria-disabled:cursor-default aria-disabled:opacity-40 aria-disabled:hover:bg-transparent"
        >
            <Icone {...ICON} size={20} aria-hidden />
        </button>
    );
}
