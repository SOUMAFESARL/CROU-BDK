import { router, usePage } from '@inertiajs/react';
import { Building2 } from 'lucide-react';
import { useState } from 'react';
import { ICON } from '@/components/layout/app-sidebar';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import type { SharedProps } from '@/types/global';

/** Valeur de l'option « Toutes les cités » (Radix Select n'accepte pas de valeur vide). */
const TOUTES = 'toutes';

/**
 * Choix de la cité affichée, dans la barre du haut : proposé seulement à un utilisateur
 * qui voit au moins deux cités. Le choix est gardé en session (AccesCitesAdministrateur)
 * et filtre les données de toutes les pages admin.
 */
export function CiteSelector() {
    const { selecteurCite } = usePage<SharedProps>().props;
    const [envoi, setEnvoi] = useState(false);

    if (!selecteurCite) {
        return null;
    }

    const choisir = (valeur: string) => {
        router.post(
            selecteurCite.url,
            { cite_id: valeur === TOUTES ? null : valeur },
            { preserveScroll: true, onStart: () => setEnvoi(true), onFinish: () => setEnvoi(false) },
        );
    };

    return (
        <Select value={selecteurCite.active ?? TOUTES} onValueChange={choisir} disabled={envoi}>
            <SelectTrigger aria-label="Cité affichée" className="h-10 w-44 sm:w-60">
                <span className="flex min-w-0 items-center gap-2">
                    <Building2 {...ICON} className="shrink-0 text-primary" />
                    <span className="truncate">
                        <SelectValue />
                    </span>
                </span>
            </SelectTrigger>
            <SelectContent align="end">
                <SelectItem value={TOUTES}>Toutes les cités</SelectItem>
                {selecteurCite.cites.map((cite) => (
                    <SelectItem key={cite.id} value={cite.id}>
                        {cite.nom}
                    </SelectItem>
                ))}
            </SelectContent>
        </Select>
    );
}
