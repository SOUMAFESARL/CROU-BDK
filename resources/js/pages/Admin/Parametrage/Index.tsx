import { ModuleHome, type ModuleLink } from '@/components/layout/module-home';

/** Accueil du Paramétrage (remplace `admin/parametrage/index.blade.php`). */
export default function ParametrageIndex({ modules }: { modules: ModuleLink[] }) {
    return (
        <ModuleHome
            title="Gestion Paramétrage"
            modules={modules}
            recherche={{
                titre: 'Choisissez un paramétrage à ouvrir',
                placeholder: 'Rechercher un paramétrage (ex. rôles, filières, villes…)',
            }}
        />
    );
}
