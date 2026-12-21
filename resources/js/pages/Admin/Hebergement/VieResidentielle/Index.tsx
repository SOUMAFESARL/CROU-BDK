import { ArrowUpRight, DoorOpen, Gavel, GraduationCap, Lock, Megaphone, ShieldAlert, Wallet, Wrench, type LucideIcon } from 'lucide-react';
import { ICON } from '@/components/layout/app-sidebar';
import { AdminLayout } from '@/components/layout/admin-layout';
import { PageHeader } from '@/components/ui/page-header';
import { StatCard, type KpiTone } from '@/components/ui/stat-card';
import { nombre } from '@/lib/text';
import { cn } from '@/lib/utils';

type Kpi = { key: string; label: string; value: number; unit: string; extra: string; tone: KpiTone; highlight: boolean };

type Raccourci = { key: string; label: string; description: string; icon: string; href: string; badge: string | null; alerte: boolean };

type Props = {
    kpis: Kpi[];
    raccourcis: Raccourci[];
    periode: string;
    miseAJour: string;
};

const ICONES: Record<string, LucideIcon> = { 'graduation-cap': GraduationCap, wallet: Wallet, wrench: Wrench, megaphone: Megaphone, 'shield-alert': ShieldAlert, gavel: Gavel, 'door-open': DoorOpen };

/**
 * Colonnes selon le nombre de blocs autorisés : la page reste équilibrée quand le profil
 * n'a accès qu'à une partie des indicateurs ou des modules (pas de cartes écrasées ni de trous).
 */
const COLONNES_KPI: Record<number, string> = {
    1: 'sm:grid-cols-2 xl:grid-cols-3',
    2: 'sm:grid-cols-2',
    3: 'sm:grid-cols-3',
    4: 'sm:grid-cols-2 xl:grid-cols-4',
    5: 'sm:grid-cols-2 xl:grid-cols-3 2xl:grid-cols-5',
};
const COLONNES_RACCOURCIS: Record<number, string> = {
    1: 'sm:grid-cols-2 xl:grid-cols-3',
    2: 'sm:grid-cols-2',
    3: 'sm:grid-cols-3',
    4: 'sm:grid-cols-2 2xl:grid-cols-4',
};

/** Pilotage de la vie résidentielle (remplace `vie_residentielle/index.blade.php`). */
export default function VieResidentielleIndex({ kpis, raccourcis }: Props) {
    return (
        <AdminLayout title="Vie résidentielle">
            <PageHeader
                title="Vie résidentielle"
            />

            {kpis.length > 0 && (
                <div className={cn('grid grid-cols-1 gap-3', COLONNES_KPI[kpis.length] ?? 'sm:grid-cols-2 xl:grid-cols-3 2xl:grid-cols-6')}>
                    {kpis.map((kpi) => (
                        <StatCard key={kpi.key} tone={kpi.tone} label={kpi.label} value={`${nombre(kpi.value, 1)}${kpi.unit ? ` ${kpi.unit}` : ''}`} extra={kpi.extra} highlight={kpi.highlight} />
                    ))}
                </div>
            )}

            {raccourcis.length > 0 && (
                <section className="mt-6">
                    <h2 className="mb-3 text-base font-medium text-gray-900">Accès rapides</h2>
                    <nav
                        aria-label="Modules de la vie résidentielle"
                        className={cn('grid grid-cols-1 gap-3', COLONNES_RACCOURCIS[raccourcis.length] ?? 'sm:grid-cols-2 xl:grid-cols-3')}
                    >
                        {raccourcis.map((raccourci) => {
                            const Icone = ICONES[raccourci.icon] ?? Wrench;
                            return (
                                <a
                                    key={raccourci.key}
                                    href={raccourci.href}
                                    className="group flex items-start gap-3 rounded-brand border bg-white p-4 shadow-[0_7px_24px_rgba(30,45,75,0.045)] transition hover:-translate-y-0.5 hover:shadow-[0_10px_25px_rgba(30,45,75,0.09)] focus-visible:ring-2 focus-visible:ring-secondary focus-visible:outline-none"
                                >
                                    <span className="flex size-10 shrink-0 items-center justify-center rounded-brand bg-soft text-primary" aria-hidden>
                                        <Icone {...ICON} />
                                    </span>
                                    <span className="flex min-w-0 flex-1 flex-col gap-0.5">
                                        <strong className="truncate text-sm font-medium text-gray-900">{raccourci.label}</strong>
                                        <small className="text-xs text-muted">{raccourci.description}</small>
                                        {raccourci.badge && (
                                            <span className={cn('mt-1.5 w-fit rounded px-1.5 py-0.5 text-xs font-medium', raccourci.alerte ? 'bg-accent text-gray-900' : 'bg-surface text-muted')}>
                                                {raccourci.badge}
                                            </span>
                                        )}
                                    </span>
                                    <ArrowUpRight className="mt-0.5 size-4.5 shrink-0 text-gray-400 transition-colors group-hover:text-primary" strokeWidth={1.25} aria-hidden />
                                </a>
                            );
                        })}
                    </nav>
                </section>
            )}

            {kpis.length === 0 && raccourcis.length === 0 && (
                <div className="flex flex-col items-center gap-2 rounded-brand border bg-white px-6 py-10 text-center">
                    <span className="flex size-10 items-center justify-center rounded-brand bg-surface text-muted" aria-hidden>
                        <Lock {...ICON} />
                    </span>
                    <p className="text-sm font-medium text-gray-900">Aucun bloc accessible</p>
                    <p className="max-w-md text-sm text-muted">Votre profil n’a accès à aucun indicateur ni module de la vie résidentielle. Contactez un administrateur si vous pensez qu’il s’agit d’une erreur.</p>
                </div>
            )}
        </AdminLayout>
    );
}
