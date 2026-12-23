import { libelleLogement } from '@/components/paiements/shared';

/** Colonne « Logement » des listes de reporting : « Chambre CH-02 > Lit 1 » seulement, comme sur la page Paiements. */
export function CelluleLogement({ ligne }: { ligne: { chambre: string | null; lit?: number | null } }) {
    const logement = libelleLogement({ chambre: ligne.chambre, lit: ligne.lit });
    return logement ? <p className="[&>span]:whitespace-nowrap">{logement}</p> : <span className="text-muted">—</span>;
}
