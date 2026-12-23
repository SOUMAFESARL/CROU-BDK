import type { LucideIcon } from 'lucide-react';
import type { ReactNode } from 'react';

/** Information d'un compte (fiche utilisateur, « Mon profil ») : icône, libellé, valeur. */
export function DetailItem({ icon: Icon, label, children }: { icon: LucideIcon; label: string; children: ReactNode }) {
    return (
        <div className="flex items-start gap-3 rounded-brand border bg-gray-50/60 p-4">
            <span className="flex size-9 shrink-0 items-center justify-center rounded-brand bg-white text-primary ring-1 ring-gray-200" aria-hidden>
                <Icon className="size-[18px]" strokeWidth={1.25} />
            </span>
            <div className="min-w-0">
                <dt className="text-xs text-muted">{label}</dt>
                <dd className="mt-0.5 text-sm font-medium break-words text-gray-900">{children}</dd>
            </div>
        </div>
    );
}
