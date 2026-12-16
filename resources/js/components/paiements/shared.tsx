import { CirclePlay } from 'lucide-react';
import { Fragment, type ReactNode } from 'react';
import { Badge } from '@/components/ui/badge';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { montant } from '@/lib/systeme';
import { nombre } from '@/lib/text';
import { cn } from '@/lib/utils';

/** Montant au format de Configuration › Devises (« 12 500 FCFA » par défaut). */
export const fcfa = (valeur: number | string | null | undefined) => montant(valeur);

/** Montant abrégé pour les axes des graphiques (« 1,2 M », « 350 k »). */
export const fcfaCourt = (valeur: number) => {
    if (valeur >= 1_000_000) return `${nombre(valeur / 1_000_000, 1)} M`;
    if (valeur >= 1_000) return `${nombre(valeur / 1_000, 1)} k`;
    return nombre(valeur);
};

/**
 * Logement : « Cité > Bâtiment > Chambre CH-02 > Lit 1 », séparateurs en orange ; les informations manquantes sont
 * omises (null si aucune n'est connue). Passe à la ligne plutôt que d'être coupé.
 */
export const libelleLogement = (logement: { residence?: string | null; batiment?: string | null; chambre?: string | null; lit?: number | null } | null | undefined): ReactNode => {
    const parties = [logement?.residence, logement?.batiment, logement?.chambre && `Chambre ${logement.chambre}`, logement?.lit && `Lit ${logement.lit}`].filter(Boolean);
    if (parties.length === 0) return null;
    return (
        <span className="whitespace-normal">
            {parties.map((partie, index) => (
                <Fragment key={index}>
                    {index > 0 && <span className="font-semibold text-[#FAAB04]">{' > '}</span>}
                    {partie}
                </Fragment>
            ))}
        </span>
    );
};

type Variante = 'success' | 'warning' | 'danger' | 'neutral' | 'info';

/** Couleur du badge selon `statut_paiement` (même correspondance que `Paiement::getStatutBadgeAttribute`). */
const VARIANTES: Record<string, Variante> = {
    valide: 'success',
    en_attente: 'warning',
    echoue: 'danger',
    annule: 'neutral',
    rembourse: 'info',
};

/** Variante à partir de la classe Bootstrap renvoyée par le modèle (`success`, `warning`, `secondary`…). */
export const varianteBadge = (classe: string | null | undefined): Variante =>
    classe === 'secondary' ? 'neutral' : (['success', 'warning', 'danger', 'info'].includes(classe ?? '') ? (classe as Variante) : 'neutral');

export function StatutPaiementBadge({ statut, label }: { statut: string; label: string }) {
    return <Badge variant={VARIANTES[statut] ?? 'neutral'}>{label}</Badge>;
}

/**
 * Couleurs des types de paiement (`paiements.type_paiement`), bien contrastées pour se repérer d'un coup d'œil
 * dans les listes. Types système : couleur fixe ; types ajoutés au paramétrage : couleur stable déduite du code.
 */
const COULEURS_TYPE: Record<string, string> = {
    loyer: 'border-[#006400] bg-[#006400] text-white',
    avance: 'border-sky-700 bg-sky-600 text-white',
    caution: 'border-violet-300 bg-violet-100 text-violet-800',
    penalite: 'border-red-700 bg-red-600 text-white',
    autre: 'border-gray-500 bg-gray-500 text-white',
};

const COULEURS_TYPE_AJOUTE = [
    'border-[#FAAB04] bg-[#FAAB04] text-gray-900',
    'border-teal-700 bg-teal-600 text-white',
    'border-pink-700 bg-pink-600 text-white',
    'border-indigo-700 bg-indigo-600 text-white',
    'border-orange-700 bg-orange-600 text-white',
    'border-cyan-800 bg-cyan-700 text-white',
];

export const couleurTypePaiement = (code: string | null | undefined) => {
    const cle = (code ?? '').toLowerCase();
    if (COULEURS_TYPE[cle]) return COULEURS_TYPE[cle];
    const somme = [...cle].reduce((total, caractere) => total + caractere.charCodeAt(0), 0);
    return COULEURS_TYPE_AJOUTE[somme % COULEURS_TYPE_AJOUTE.length];
};

export function TypePaiementBadge({ code, label, className }: { code: string | null | undefined; label: string; className?: string }) {
    return <Badge className={cn('border font-semibold', couleurTypePaiement(code), className)}>{label || '—'}</Badge>;
}

/** Campagne proposée dans le choix « Campagne affichée » des pages de paiements. */
export type CampagneOption = { id: string; libelle: string; annee: string | null; active: boolean };

/** Valeur du paramètre `campagne` pour afficher toutes les campagnes. */
export const TOUTES_CAMPAGNES = 'toutes';

export const libelleCampagne = (campagne: CampagneOption) =>
    `${campagne.libelle}${campagne.annee && campagne.annee !== campagne.libelle ? ` (${campagne.annee})` : ''}${campagne.active ? ' · en cours' : ''}`;

/** Choix de la campagne affichée, en haut à gauche des indicateurs. */
export function ChoixCampagne({ campagnes, valeur, onChange }: { campagnes: CampagneOption[]; valeur: string; onChange: (valeur: string) => void }) {
    return (
        <Select value={valeur || TOUTES_CAMPAGNES} onValueChange={onChange}>
            <SelectTrigger aria-label="Campagne affichée" className="h-10 w-full border-[#C6E3A6] bg-soft text-[#004D00] sm:mr-auto sm:w-80">
                <span className="flex min-w-0 items-center gap-1.5">
                    <CirclePlay className="size-4 shrink-0" aria-hidden />
                    <SelectValue />
                </span>
            </SelectTrigger>
            <SelectContent align="start">
                {campagnes.map((item) => (
                    <SelectItem key={item.id} value={item.id}>
                        {libelleCampagne(item)}
                    </SelectItem>
                ))}
                <SelectItem value={TOUTES_CAMPAGNES}>Toutes les campagnes</SelectItem>
            </SelectContent>
        </Select>
    );
}

/** Taux de recouvrement : vert à partir de 90 %, orange en dessous (seuil des anciens écrans). */
export const toneTaux = (taux: number) => (taux >= 90 ? 'primary' : 'accent');

export const MOIS = [
    { value: '01', label: 'Janvier' },
    { value: '02', label: 'Février' },
    { value: '03', label: 'Mars' },
    { value: '04', label: 'Avril' },
    { value: '05', label: 'Mai' },
    { value: '06', label: 'Juin' },
    { value: '07', label: 'Juillet' },
    { value: '08', label: 'Août' },
    { value: '09', label: 'Septembre' },
    { value: '10', label: 'Octobre' },
    { value: '11', label: 'Novembre' },
    { value: '12', label: 'Décembre' },
];
