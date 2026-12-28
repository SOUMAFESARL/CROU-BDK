import { router, usePage } from '@inertiajs/react';
import { ChevronDown, Download, FileSpreadsheet, Printer, Search, X } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import type { VariantProps } from 'class-variance-authority';
import { DataTable, type DataTableColumn } from '@/components/data-table/data-table';
import { FrequentationChart, type Frequentation } from '@/components/reporting/frequentation-chart';
import { AdminLayout } from '@/components/layout/admin-layout';
import { ICON } from '@/components/layout/app-sidebar';
import { LienPdf } from '@/components/pdf/lien-pdf';
import { Badge, type badgeVariants } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { DatePicker } from '@/components/ui/date-picker';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { Input } from '@/components/ui/input';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Separator } from '@/components/ui/separator';
import type { Paginated, SharedProps } from '@/types/global';

type Action = 'login' | 'logout' | 'create' | 'update' | 'delete' | 'import' | 'export' | 'print' | 'action';

type LogRow = {
    id: string;
    date: string | null;
    actor: string;
    /** Administration, Étudiant ou Non connecté. */
    actor_type: string;
    action: string;
    action_label: string;
    /** Opération et élément concerné : « Modification d'une campagne : Admission 2026-2027 ». */
    description: string | null;
    /** Champs modifiés. */
    fields: string[];
    ip: string | null;
    success: boolean | null;
    /** Message d'erreur d'une opération échouée. */
    error: string | null;
};

type Filters = {
    q: string;
    profil: string;
    action: Action | '';
    date_from: string;
    date_to: string;
};

type ActivityLogsIndexProps = {
    logs: Paginated<LogRow>;
    filters: Filters;
    profils: Record<string, string>;
    actions: Record<Action, string>;
    canViewAll: boolean;
    canExport: boolean;
    /** Au-delà, l'impression est refusée : affiner les filtres. */
    limiteImpression: number;
    /** Absent sans droit de consultation globale. */
    frequentation: Frequentation | null;
};

type BadgeVariant = NonNullable<VariantProps<typeof badgeVariants>['variant']>;

const actionVariants: Record<string, BadgeVariant> = {
    login: 'success',
    create: 'success',
    update: 'info',
    delete: 'danger',
    logout: 'danger',
    import: 'info',
    export: 'warning',
    print: 'warning',
};

const initiales = (name: string) =>
    name
        .trim()
        .split(/\s+/)
        .slice(0, 2)
        .map((word) => Array.from(word)[0] ?? '')
        .join('')
        .toUpperCase() || 'A';

export default function ActivityLogsIndex({ logs, filters, profils, actions, canViewAll, canExport, limiteImpression, frequentation }: ActivityLogsIndexProps) {
    const { errors } = usePage<SharedProps>().props;
    const filtered = Object.values(filters).some((value) => value !== '');
    const [recherche, setRecherche] = useState(filters.q);
    const premierRendu = useRef(true);

    const activeFilters = (values: Filters) => Object.fromEntries(Object.entries(values).filter(([, value]) => value !== ''));

    function applyFilters(changes: Partial<Filters>) {
        router.get(window.location.pathname, activeFilters({ ...filters, q: recherche.trim(), ...changes }), { preserveState: true, preserveScroll: true, replace: true });
    }

    // Recherche lancée 350 ms après la dernière frappe.
    useEffect(() => {
        if (premierRendu.current) {
            premierRendu.current = false;
            return;
        }
        if (recherche.trim() === filters.q) return;
        const minuteur = window.setTimeout(() => applyFilters({}), 350);
        return () => window.clearTimeout(minuteur);
    }, [recherche]);

    /** URL d'export (Excel / impression) reprenant les filtres en cours, sans la page. */
    const exportUrl = (suffix: 'export' | 'impression') => {
        const query = new URLSearchParams(activeFilters(filters)).toString();
        return `${window.location.pathname.replace(/\/$/, '')}/${suffix}${query ? `?${query}` : ''}`;
    };

    const columns: DataTableColumn<LogRow>[] = [
        {
            key: 'date',
            header: 'Date et heure',
            headClassName: 'whitespace-nowrap',
            cell: (log) => <span className="font-medium whitespace-nowrap text-gray-900">{log.date ?? '—'}</span>,
        },
        ...(canViewAll
            ? [
                  {
                      key: 'actor',
                      header: 'Utilisateur',
                      cell: (log: LogRow) => (
                          <div className="flex items-center gap-3">
                              <span
                                  className="flex size-9 shrink-0 items-center justify-center rounded-full bg-soft text-xs font-semibold text-primary"
                                  aria-hidden
                              >
                                  {initiales(log.actor)}
                              </span>
                              <div className="min-w-0">
                                  <p className="truncate font-medium text-gray-900">{log.actor}</p>
                                  <p className="truncate text-xs text-muted">{log.actor_type}</p>
                              </div>
                          </div>
                      ),
                  },
              ]
            : []),
        {
            key: 'action',
            header: 'Action',
            cell: (log) => (
                <div className="flex min-w-64 flex-col gap-1 whitespace-normal">
                    <Badge variant={actionVariants[log.action] ?? 'neutral'}>{log.action_label}</Badge>
                    {log.description && <p className="text-gray-900">{log.description}</p>}
                    {log.fields.length > 0 && <p className="text-xs text-muted">Champs modifiés : {log.fields.join(', ')}</p>}
                </div>
            ),
        },
        { key: 'ip', header: 'Adresse IP', cell: (log) => log.ip ?? <span className="text-muted">—</span> },
        {
            key: 'status',
            header: 'Résultat',
            cell: (log) =>
                log.success === null ? (
                    <span className="text-muted">—</span>
                ) : (
                    <div className="flex max-w-64 flex-col gap-1 whitespace-normal">
                        <Badge variant={log.success ? 'success' : 'danger'}>{log.success ? 'Succès' : 'Échec'}</Badge>
                        {log.error && <p className="text-xs text-muted">{log.error}</p>}
                    </div>
                ),
        },
    ];

    return (
        <AdminLayout title="Journal d'activité">
            <div className="entete-page mb-6 flex flex-col gap-4">
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <h1 className="page-title text-xl font-medium text-gray-900">{canViewAll ? 'Activités de tous les utilisateurs' : 'Mes activités'}</h1>
                    {canExport && (
                        <DropdownMenu>
                            <DropdownMenuTrigger asChild>
                                <Button variant="secondary" size="sm" className="h-10 px-4" disabled={logs.total === 0}>
                                    <Download {...ICON} aria-hidden />
                                    Exporter
                                    <ChevronDown {...ICON} aria-hidden />
                                </Button>
                            </DropdownMenuTrigger>
                            <DropdownMenuContent align="end" className="w-48">
                                {logs.total <= limiteImpression ? (
                                    <DropdownMenuItem asChild className="cursor-pointer">
                                        <LienPdf href={exportUrl('impression')} titre="Journal d'activité">
                                            <Printer aria-hidden />
                                            Imprimer (PDF)
                                        </LienPdf>
                                    </DropdownMenuItem>
                                ) : (
                                    <DropdownMenuItem disabled>
                                        <Printer aria-hidden /> PDF : {limiteImpression} activités au plus
                                    </DropdownMenuItem>
                                )}
                                <DropdownMenuItem asChild className="cursor-pointer">
                                    <a href={exportUrl('export')} download>
                                        <FileSpreadsheet aria-hidden />
                                        Excel (.xlsx)
                                    </a>
                                </DropdownMenuItem>
                            </DropdownMenuContent>
                        </DropdownMenu>
                    )}
                </div>
                <Separator />
            </div>

            {frequentation && (
                <div className="mb-6 flex">
                    <FrequentationChart donnees={frequentation} />
                </div>
            )}

            <DataTable
                columns={columns}
                data={logs}
                rowKey={(log) => log.id}
                emptyMessage={filtered ? 'Aucune activité trouvée pour ces critères.' : 'Aucune activité enregistrée.'}
                toolbar={
                    <div className="flex w-full flex-col gap-3">
                        <div className="flex flex-col gap-3 sm:flex-row sm:flex-wrap sm:items-center">
                            <div className="w-full sm:w-80">
                                <Input
                                    type="search"
                                    aria-label="Rechercher"
                                    placeholder={canViewAll ? 'Nom, opération, élément ou adresse IP' : 'Opération, élément ou adresse IP'}
                                    icon={<Search />}
                                    maxLength={150}
                                    value={recherche}
                                    onChange={(event) => setRecherche(event.target.value)}
                                    className="h-10"
                                />
                            </div>
                            {canViewAll && (
                                <Select value={filters.profil || 'all'} onValueChange={(value) => applyFilters({ profil: value === 'all' ? '' : value })}>
                                    <SelectTrigger aria-label="Filtrer par utilisateur" className="h-10 w-full sm:w-56">
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        <SelectItem value="all">Tous les utilisateurs</SelectItem>
                                        {Object.entries(profils).map(([value, label]) => (
                                            <SelectItem key={value} value={value}>
                                                {label}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                            )}
                            <Select value={filters.action || 'all'} onValueChange={(value) => applyFilters({ action: value === 'all' ? '' : (value as Action) })}>
                                <SelectTrigger aria-label="Filtrer par action" className="h-10 w-full sm:w-44">
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="all">Toutes les actions</SelectItem>
                                    {Object.entries(actions).map(([value, label]) => (
                                        <SelectItem key={value} value={value}>
                                            {label}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                            {/* « Du » et « Au » restent côte à côte, y compris sur petit écran. */}
                            <div className="grid grid-cols-2 gap-3 sm:flex sm:items-center">
                                <div className="flex min-w-0 items-center gap-2 text-sm text-muted">
                                    <span aria-hidden>Du</span>
                                    <DatePicker
                                        aria-label="Date de début"
                                        value={filters.date_from}
                                        max={filters.date_to || undefined}
                                        onChange={(value) => applyFilters({ date_from: value })}
                                        invalid={Boolean(errors.date_from)}
                                        className="h-10 min-w-0 sm:w-40"
                                    />
                                </div>
                                <div className="flex min-w-0 items-center gap-2 text-sm text-muted">
                                    <span aria-hidden>Au</span>
                                    <DatePicker
                                        aria-label="Date de fin"
                                        value={filters.date_to}
                                        min={filters.date_from || undefined}
                                        onChange={(value) => applyFilters({ date_to: value })}
                                        invalid={Boolean(errors.date_to)}
                                        className="h-10 min-w-0 sm:w-40"
                                    />
                                </div>
                            </div>
                            {filtered && (
                                <Button
                                    variant="ghost"
                                    size="sm"
                                    className="h-10"
                                    onClick={() => {
                                        setRecherche('');
                                        router.get(window.location.pathname, {}, { preserveState: true, replace: true });
                                    }}
                                >
                                    <X className="size-4" aria-hidden />
                                    Réinitialiser
                                </Button>
                            )}
                        </div>
                        {(errors.date_from || errors.date_to || errors.export) && (
                            <p role="alert" className="text-sm text-red-600">
                                {errors.date_from ?? errors.date_to ?? errors.export}
                            </p>
                        )}
                    </div>
                }
            />
        </AdminLayout>
    );
}
