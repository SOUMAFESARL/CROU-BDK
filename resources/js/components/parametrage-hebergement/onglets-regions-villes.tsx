import { Link } from '@inertiajs/react';
import { Map as MapIcon, MapPin } from 'lucide-react';
import { ICON } from '@/components/layout/app-sidebar';
import { cn } from '@/lib/utils';

type Onglet = 'regions' | 'villes';

const ONGLETS: { cle: Onglet; label: string; icone: typeof MapIcon }[] = [
    { cle: 'regions', label: 'Régions', icone: MapIcon },
    { cle: 'villes', label: 'Villes', icone: MapPin },
];

/**
 * Onglets du menu « Régions & villes » : chaque onglet est une page à part (navigation Inertia) ; un onglet sans lien
 * (droit manquant) est masqué.
 */
export function OngletsRegionsVilles({ actif, urls }: { actif: Onglet; urls: Record<Onglet, string | null> }) {
    return (
        <div className="mb-6 border-b">
            <nav aria-label="Régions et villes" className="flex items-center gap-1">
                {ONGLETS.filter(({ cle }) => cle === actif || urls[cle]).map(({ cle, label, icone: Icone }) => (
                    <Link
                        key={cle}
                        href={urls[cle] ?? '#'}
                        aria-current={cle === actif ? 'page' : undefined}
                        className={cn(
                            '-mb-px inline-flex h-11 shrink-0 items-center gap-2 border-b-2 px-3 text-sm whitespace-nowrap transition-colors duration-300',
                            'focus-visible:ring-2 focus-visible:ring-secondary focus-visible:outline-none focus-visible:ring-inset',
                            cle === actif ? 'border-primary font-medium text-primary' : 'border-transparent text-muted hover:text-primary',
                        )}
                    >
                        <Icone {...ICON} aria-hidden />
                        {label}
                    </Link>
                ))}
            </nav>
        </div>
    );
}
