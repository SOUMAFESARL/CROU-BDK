import { router } from '@inertiajs/react';
import { useEffect, useSyncExternalStore, type ComponentProps, type MouseEvent } from 'react';
import { VoletApercu } from '@/components/pdf/volet-apercu';

type DocumentPdf = {
    url: string;
    titre: string;
    description?: string;
    /** Adresse d'enregistrement ; par défaut `url` avec `telecharger=1`. */
    telechargement?: string;
    /** Message pendant la génération du PDF. */
    chargement?: string;
};

type Etat = {
    document: DocumentPdf | null;
    ouvert: boolean;
    /** Volet ancré à côté de la page, qui reste utilisable ; sinon au-dessus d'elle. */
    ancre: boolean;
    /** Élément qui a ouvert le volet, pour lui rendre le focus. */
    origine: HTMLElement | null;
};

let etat: Etat = { document: null, ouvert: false, ancre: false, origine: null };
const abonnes = new Set<() => void>();

const definir = (suivant: Etat) => {
    etat = suivant;
    abonnes.forEach((prevenir) => prevenir());
};

/** Place suffisante pour la page et le volet côte à côte ; même seuil dans admin.css. */
const ECRAN_LARGE = '(min-width: 90rem)';

/** Fenêtre ou panneau modal ouvert : la page est déjà bloquée, le volet doit passer au-dessus. */
const fenetreOuverte = () => document.querySelector('[data-slot$="dialog-content"][data-state="open"], [data-slot="sheet-content"][data-state="open"]') !== null;

/** Élément à qui rendre le focus : le bouton du menu d'où l'aperçu est demandé (son entrée disparaît), sinon l'élément cliqué. */
const elementOuvreur = () => {
    const element = document.querySelector('[data-slot="dropdown-menu-trigger"][data-state="open"]') ?? document.activeElement;
    return element instanceof HTMLElement ? element : null;
};

/** Affiche un PDF dans le volet d'aperçu commun, sans quitter la page ; il remplace le document déjà affiché. */
export const ouvrirPdf = (pdf: DocumentPdf) =>
    definir({
        document: pdf,
        ouvert: true,
        ancre: window.matchMedia(ECRAN_LARGE).matches && !fenetreOuverte(),
        origine: elementOuvreur(),
    });

// Le document reste connu après la fermeture : le titre ne disparaît pas pendant l'animation.
const fermerPdf = () => definir({ ...etat, ouvert: false });

/** Le focus revient à l'élément d'origine, sauf si l'utilisateur est déjà ailleurs dans la page. */
const rendreFocus = () => {
    if (document.activeElement === document.body && etat.origine?.isConnected) etat.origine.focus();
};

const sAbonner = (prevenir: () => void) => {
    abonnes.add(prevenir);
    return () => {
        abonnes.delete(prevenir);
    };
};

/**
 * Volet d'aperçu commun, monté une seule fois (admin.tsx) hors de la page : il survit à la fermeture du menu ou du
 * panneau d'où le PDF a été ouvert, et aux rechargements de la liste (filtres, pagination).
 */
export function ApercuPdfHote() {
    const { document: pdf, ouvert, ancre } = useSyncExternalStore(sAbonner, () => etat);

    // Autre page, ou retour arrière du navigateur : l'aperçu se ferme.
    useEffect(() => {
        let page = window.location.pathname;
        const arreter = router.on('navigate', () => {
            if (window.location.pathname !== page) fermerPdf();
            page = window.location.pathname;
        });
        window.addEventListener('popstate', fermerPdf);
        return () => {
            arreter();
            window.removeEventListener('popstate', fermerPdf);
        };
    }, []);

    if (!pdf) return null;

    // `key` : recréé en changeant de mode, pour passer au-dessus d'une fenêtre ouverte entre-temps.
    return <VoletApercu key={ancre ? 'ancre' : 'dessus'} {...pdf} ouvert={ouvert} ancre={ancre} onClose={fermerPdf} onFerme={rendreFocus} />;
}

type LienPdfProps = Omit<ComponentProps<'a'>, 'href' | 'target' | 'rel'> & {
    href: string;
    /** Titre du volet d'aperçu. */
    titre: string;
    description?: string;
    /** Fichier déposé, de format variable : seul un `.pdf` s'ouvre dans le volet, les autres gardent un nouvel onglet. */
    fichierDepose?: boolean;
};

const estPdf = (url: string) => /\.pdf($|[?#])/i.test(url);

/** Lien vers un PDF : ouvert dans le volet d'aperçu. Ctrl/Cmd + clic garde le comportement normal d'un lien. */
export function LienPdf({ href, titre, description, fichierDepose = false, onClick, children, ...props }: LienPdfProps) {
    const enVolet = !fichierDepose || estPdf(href);

    const ouvrir = (event: MouseEvent<HTMLAnchorElement>) => {
        onClick?.(event);
        if (!enVolet || event.defaultPrevented || event.ctrlKey || event.metaKey || event.shiftKey) return;
        event.preventDefault();
        ouvrirPdf({ url: href, titre, description, telechargement: fichierDepose ? href : undefined });
    };

    return (
        <a {...props} href={href} onClick={ouvrir} {...(!enVolet && { target: '_blank', rel: 'noopener noreferrer' })}>
            {children}
        </a>
    );
}

type LienOuPdfProps = ComponentProps<'a'> & {
    href: string;
    /** Le lien est un PDF : ouvert dans le volet d'aperçu, sous ce titre. */
    apercuPdf?: string;
};

/** Lien d'une liste mêlant pages et PDF : lien ordinaire, ou `LienPdf` si `apercuPdf` est renseigné. */
export function LienOuPdf({ apercuPdf, target, rel, ...props }: LienOuPdfProps) {
    return apercuPdf ? <LienPdf titre={apercuPdf} {...props} /> : <a target={target} rel={rel} {...props} />;
}
