import { useEffect, useSyncExternalStore, type ComponentProps, type MouseEvent } from 'react';
import { ApercuPdfDialog } from '@/components/pdf/apercu-pdf-dialog';

type DocumentPdf = {
    url: string;
    titre: string;
    description?: string;
    /** Adresse d'enregistrement ; par défaut `url` avec `telecharger=1`. */
    telechargement?: string;
};

type Etat = { document: DocumentPdf | null; ouvert: boolean };

let etat: Etat = { document: null, ouvert: false };
const abonnes = new Set<() => void>();

const definir = (suivant: Etat) => {
    etat = suivant;
    abonnes.forEach((prevenir) => prevenir());
};

/** Affiche un PDF dans la fenêtre d'aperçu commune, sans quitter la page. */
export const ouvrirPdf = (document: DocumentPdf) => definir({ document, ouvert: true });

// Le document reste connu après la fermeture : le titre ne disparaît pas pendant l'animation.
const fermerPdf = () => definir({ ...etat, ouvert: false });

const sAbonner = (prevenir: () => void) => {
    abonnes.add(prevenir);
    return () => {
        abonnes.delete(prevenir);
    };
};

/**
 * Fenêtre d'aperçu commune, montée une seule fois (admin.tsx) hors de la page : elle survit à la fermeture du menu
 * ou du panneau d'où le PDF a été ouvert.
 */
export function ApercuPdfHote() {
    const { document, ouvert } = useSyncExternalStore(sAbonner, () => etat);

    // Retour arrière du navigateur : la page change, l'aperçu se ferme.
    useEffect(() => {
        window.addEventListener('popstate', fermerPdf);
        return () => window.removeEventListener('popstate', fermerPdf);
    }, []);

    return (
        <ApercuPdfDialog
            url={ouvert && document ? document.url : null}
            titre={document?.titre ?? 'Document'}
            description={document?.description}
            telechargement={document?.telechargement}
            onClose={fermerPdf}
        />
    );
}

type LienPdfProps = Omit<ComponentProps<'a'>, 'href' | 'target' | 'rel'> & {
    href: string;
    /** Titre de la fenêtre d'aperçu. */
    titre: string;
    description?: string;
    /** Fichier déposé, de format variable : seul un `.pdf` s'ouvre dans la fenêtre, les autres gardent un nouvel onglet. */
    fichierDepose?: boolean;
};

const estPdf = (url: string) => /\.pdf($|[?#])/i.test(url);

/** Lien vers un PDF : ouvert dans la fenêtre d'aperçu. Ctrl/Cmd + clic garde le comportement normal d'un lien. */
export function LienPdf({ href, titre, description, fichierDepose = false, onClick, children, ...props }: LienPdfProps) {
    const enFenetre = !fichierDepose || estPdf(href);

    const ouvrir = (event: MouseEvent<HTMLAnchorElement>) => {
        onClick?.(event);
        if (!enFenetre || event.defaultPrevented || event.ctrlKey || event.metaKey || event.shiftKey) return;
        event.preventDefault();
        ouvrirPdf({ url: href, titre, description, telechargement: fichierDepose ? href : undefined });
    };

    return (
        <a {...props} href={href} onClick={ouvrir} {...(!enFenetre && { target: '_blank', rel: 'noopener noreferrer' })}>
            {children}
        </a>
    );
}

type LienOuPdfProps = ComponentProps<'a'> & {
    href: string;
    /** Le lien est un PDF : ouvert dans la fenêtre d'aperçu, sous ce titre. */
    apercuPdf?: string;
};

/** Lien d'une liste mêlant pages et PDF : lien ordinaire, ou `LienPdf` si `apercuPdf` est renseigné. */
export function LienOuPdf({ apercuPdf, target, rel, ...props }: LienOuPdfProps) {
    return apercuPdf ? <LienPdf titre={apercuPdf} {...props} /> : <a target={target} rel={rel} {...props} />;
}
