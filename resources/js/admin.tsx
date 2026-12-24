import '../css/admin.css';
import { createInertiaApp, router } from '@inertiajs/react';
import { resolvePageComponent } from 'laravel-vite-plugin/inertia-helpers';
import { createRoot } from 'react-dom/client';
import { ApercuPdfHote } from '@/components/pdf/lien-pdf';
import { Toaster } from '@/components/ui/sonner';
import { definirSysteme, systeme, type Systeme } from '@/lib/systeme';

// Nom du CROU et format des montants (Configuration) : prop partagée `systeme`, relue à chaque visite.
router.on('navigate', (event) => definirSysteme(event.detail.page.props.systeme as Systeme | undefined));

// Tous les envois des espaces web sont vérifiés par le jeton de session (`VerifyCsrfToken`) : aucun cookie XSRF-TOKEN n'étant émis, on le joint depuis la balise meta à chaque envoi.
router.on('before', (event) => {
    const visite = event.detail.visit;
    const jeton = document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content;
    if (jeton && visite.method !== 'get') visite.headers = { ...visite.headers, 'X-CSRF-TOKEN': jeton };
});

// Le jeton change quand la session est régénérée (mot de passe modifié…) : la balise meta suit la prop partagée.
router.on('success', (event) => {
    const jeton = event.detail.page.props.csrfToken;
    if (typeof jeton === 'string') document.querySelector('meta[name="csrf-token"]')?.setAttribute('content', jeton);
});

createInertiaApp({
    title: (title) => (title ? `${title} | ${systeme().nom}` : systeme().nom),
    resolve: (name) => resolvePageComponent(`./pages/${name}.tsx`, import.meta.glob('./pages/**/*.tsx')),
    setup({ el, App, props }) {
        definirSysteme(props.initialPage.props.systeme as Systeme | undefined);
        // Toaster avant <App> : il s'abonne aux toasts avant que la page n'émette ceux des messages flash.
        createRoot(el).render(
            <>
                <Toaster />
                <App {...props} />
                <ApercuPdfHote />
            </>,
        );
    },
    progress: { color: '#86BB46' },
});
