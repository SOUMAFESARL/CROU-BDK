import { ArrowUpRight, DoorOpen, Gavel, GraduationCap, Megaphone, ShieldAlert, Wallet, Wrench, type LucideIcon } from 'lucide-react';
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

/** Pilotage de la vie résidentielle (remplace `vie_residentielle/index.blade.php`). */
export default function VieResidentielleIndex({ kpis, raccourcis, periode, miseAJour }: Props) {
    return (
        <AdminLayout title="Vie résidentielle">
            <PageHeader
                title="Vie résidentielle"
                description={
                    <>
                        Pilotage de la vie dans les cités : occupation, finances, maintenance, discipline, contrats et départs. Année {periode} · mise à jour le {miseAJour}.
                    </>
                }
            />

            {kpis.length > 0 && (
                <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-3 2xl:grid-cols-6">
                    {kpis.map((kpi) => (
                        <StatCard key={kpi.key} tone={kpi.tone} label={kpi.label} value={`${nombre(kpi.value, 1)}${kpi.unit ? ` ${kpi.unit}` : ''}`} extra={kpi.extra} highlight={kpi.highlight} />
                    ))}
                </div>
            )}

            {raccourcis.length > 0 && (
                <section className="mt-6">
                    <h2 className="mb-3 text-base font-medium text-gray-900">Accès rapides</h2>
                    <nav aria-label="Modules de la vie résidentielle" className="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-3">
                        {raccourcis.map((raccourci) => {
                            const Icone = ICONES[raccourci.icon] ?? Wrench;
                            return (
                                <a
                                    key={raccourci.key}
                                    href={raccourci.href}
                                    className="group flex items-center gap-3 rounded-brand border bg-white p-3.5 transition hover:-translate-y-0.5 hover:shadow-[0_10px_25px_rgba(30,45,75,0.09)] focus-visible:ring-2 focus-visible:ring-secondary focus-visible:outline-none"
                                >
                                    <span className="flex size-10 shrink-0 items-center justify-center rounded-brand bg-soft text-primary" aria-hidden>
                                        <Icone {...ICON} />
                                    </span>
                                    <span className="flex min-w-0 flex-1 flex-col gap-0.5">
                                        <strong className="truncate text-sm font-medium text-gray-900">{raccourci.label}</strong>
                                        <small className="truncate text-xs text-muted">{raccourci.description}</small>
                                        {raccourci.badge && (
                                            <span className={cn('mt-1 w-fit rounded px-1.5 py-0.5 text-xs font-medium', raccourci.alerte ? 'bg-accent text-gray-900' : 'bg-surface text-muted')}>
                                                {raccourci.badge}
                                            </span>
                                        )}
                                    </span>
                                    <ArrowUpRight className="size-4.5 shrink-0 text-gray-400 transition-colors group-hover:text-primary" strokeWidth={1.25} aria-hidden />
                                </a>
                            );
                        })}
                    </nav>
                </section>
            )}

            {kpis.length === 0 && raccourcis.length === 0 && (
                <p className="rounded-brand border bg-white p-6 text-sm text-muted">Aucun bloc de cette page n’est autorisé pour votre profil.</p>
            )}
        </AdminLayout>
    );
}
