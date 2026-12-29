import urlWorker from 'pdfjs-dist/legacy/build/pdf.worker.min.mjs?url';

// Fichiers annexes de pdf.js : polices « Symbol » et « Dingbats », décodeurs des images JBIG2 et JPEG 2000 (documents numérisés).
const annexes = Object.fromEntries(
    Object.entries(
        import.meta.glob<string>(['/node_modules/pdfjs-dist/standard_fonts/Foxit{Symbol,Dingbats}.pfb', '/node_modules/pdfjs-dist/wasm/{jbig2,openjpeg}.wasm'], {
            query: '?url',
            import: 'default',
            eager: true,
        }),
    ).map(([chemin, url]) => [chemin.split('/').pop(), url]),
);

/** Fournit à pdf.js ses fichiers annexes, renommés par Vite (nom + empreinte). */
class FichiersAnnexes {
    async fetch({ filename }: { filename: string }) {
        const url = annexes[filename];
        const reponse = url ? await fetch(url) : null;
        if (!reponse?.ok) throw new Error(`Fichier pdf.js indisponible : ${filename}`);
        return new Uint8Array(await reponse.arrayBuffer());
    }
}

async function charger() {
    // Version « legacy » : la seule qui fonctionne sur les navigateurs de quelques années (téléphones des étudiants).
    const pdfjs = await import('pdfjs-dist/legacy/build/pdf.mjs');
    // À charger après : ce module lit `globalThis.pdfjsLib`, défini par le précédent.
    const visionneuse = await import('pdfjs-dist/legacy/web/pdf_viewer.mjs');
    pdfjs.GlobalWorkerOptions.workerSrc = urlWorker;

    return {
        ouvrirDocument: (donnees: ArrayBuffer) => pdfjs.getDocument({ data: donnees, BinaryDataFactory: FichiersAnnexes }),

        /** Visionneuse à pages empilées dans `cadre` (position absolue, un seul enfant) ; liens externes dans un nouvel onglet. */
        creerVisionneuse(cadre: HTMLDivElement, abortSignal: AbortSignal) {
            const evenements = new visionneuse.EventBus();
            const liens = new visionneuse.PDFLinkService({
                eventBus: evenements,
                externalLinkTarget: visionneuse.LinkTarget.BLANK,
                externalLinkRel: 'noopener noreferrer',
            });
            const lecteur = new visionneuse.PDFViewer({
                container: cadre,
                eventBus: evenements,
                linkService: liens,
                removePageBorders: true,
                annotationMode: pdfjs.AnnotationMode.ENABLE,
                enableSelectionRendering: false,
                ...({ abortSignal } as object), // Option absente des types de pdf.js.
            });
            liens.setViewer(lecteur);
            return { evenements, liens, lecteur };
        },
    };
}

let modules: ReturnType<typeof charger> | undefined;

/** pdf.js, chargé au premier aperçu seulement ; un échec de chargement n'est pas mémorisé. */
export const chargerPdfjs = () =>
    (modules ??= charger().catch((erreur) => {
        modules = undefined;
        throw erreur;
    }));

export type Visionneuse = ReturnType<Awaited<ReturnType<typeof charger>>['creerVisionneuse']>;
