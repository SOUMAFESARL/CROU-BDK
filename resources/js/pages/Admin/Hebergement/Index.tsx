import { ModuleHome, type ModuleLink } from '@/components/layout/module-home';

/** Accueil de la Gestion Hébergement (remplace `admin/hebergement/index.blade.php`). */
export default function HebergementIndex({ modules }: { modules: ModuleLink[] }) {
    return (
        <ModuleHome
            title="Gestion Hébergement"
            modules={modules}
            recherche={{ placeholder: 'Rechercher un module (parc immobilier, campagnes, paiements…)' }}
        />
    );
}
