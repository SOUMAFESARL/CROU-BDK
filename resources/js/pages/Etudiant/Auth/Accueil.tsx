import { ChevronRight, FilePlus2, ListChecks, LogIn, MessageSquareWarning, type LucideIcon } from 'lucide-react';
import { AuthLayout } from '@/components/auth/auth-layout';

type AccueilProps = {
    etudiantLoginUrl: string;
    /** null hors période d'admission (ou lien masqué par l'administration). */
    registerUrl: string | null;
    /** null tant qu'aucune campagne publiée n'est consultable. */
    resultatsUrl: string | null;
    /** null hors période de réclamation. */
    reclamationUrl: string | null;
    logoUrl: string;
    backgroundUrl: string;
    year: number;
};

type Acces = {
    href: string;
    icon: LucideIcon;
    label: string;
    description?: string;
};

const ICON = { size: 18, strokeWidth: 1.25 } as const;

/** Ligne d'accès de l'espace étudiant. */
function LigneAcces({ href, icon: Icon, label, description }: Acces) {
    return (
        <a
            href={href}
            className="group flex items-center gap-3 rounded-brand border border-gray-200 bg-white p-3 transition hover:border-secondary hover:bg-soft focus-visible:ring-2 focus-visible:ring-secondary focus-visible:outline-none"
        >
            <span className="flex size-10 shrink-0 items-center justify-center rounded-brand bg-accent/15 text-accent group-hover:bg-white">
                <Icon {...ICON} />
            </span>
            <span className="flex-1 text-left">
                <span className="block text-sm font-semibold text-gray-900">{label}</span>
                {description && <span className="block text-xs text-muted">{description}</span>}
            </span>
            <ChevronRight {...ICON} className="text-muted transition group-hover:translate-x-0.5 group-hover:text-primary" />
        </a>
    );
}

/**
 * Page d'accueil « / » : espace étudiant uniquement (connexion, demande, résultats, réclamation).
 * Demande, résultats et réclamation n'apparaissent que pendant leur période (URL fournie par le serveur).
 * L'administration a son propre point d'entrée (/admin/connexion) et n'apparaît pas ici.
 */
export default function Accueil({ etudiantLoginUrl, registerUrl, resultatsUrl, reclamationUrl, logoUrl, backgroundUrl, year }: AccueilProps) {
    const acces = [
        { href: etudiantLoginUrl, icon: LogIn, label: 'Se connecter' },
        { href: registerUrl, icon: FilePlus2, label: "Faire une demande d'hébergement", description: "Une campagne d'admission est en cours." },
        { href: resultatsUrl, icon: ListChecks, label: 'Consulter les résultats', description: "Listes d'admission publiées." },
        { href: reclamationUrl, icon: MessageSquareWarning, label: 'Faire une réclamation', description: 'Une période de réclamation est ouverte.' },
    ].filter((a): a is Acces => a.href != null);

    return (
        <AuthLayout title="Espace étudiant" subtitle="Que souhaitez-vous faire ?" logoUrl={logoUrl} backgroundUrl={backgroundUrl} year={year}>
            <div className="mt-6 space-y-3">
                {acces.map((a) => (
                    <LigneAcces key={a.label} {...a} />
                ))}
            </div>
        </AuthLayout>
    );
}
