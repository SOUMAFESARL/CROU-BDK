import {
    ArrowLeftRight,
    BedDouble,
    CalendarOff,
    ClipboardList,
    DoorOpen,
    FolderOpen,
    Gavel,
    GraduationCap,
    MessageSquareWarning,
    PiggyBank,
    UserRound,
    Wallet,
    Wrench,
    type LucideIcon,
} from 'lucide-react';
import type { Blocs } from '@/components/vie-etudiante/types';
import { sansAccents } from '@/lib/text';

export type CleSection = keyof Blocs;

/** Sections du dossier. Les mots-clés (contenu et synonymes, au pluriel) servent à la recherche et ne sont pas affichés. */
export const SECTIONS: Record<CleSection, { titre: string; icone: LucideIcon; motsCles: string }> = {
    identite: {
        titre: 'Identité et coordonnées',
        icone: UserRound,
        motsCles: 'noms prénoms matricule table bac civilité sexe naissance nationalité pièces cni téléphones contacts numéros emails mails groupe sanguin santé tuteurs région ville adresse distance informations personnelles',
    },
    demandes: { titre: 'Demandes d’admission et de réadmission', icone: ClipboardList, motsCles: 'candidatures campagnes niveaux fiches statuts recevables irrecevables refusées dérogées dérogations' },
    documents: { titre: 'Documents déposés', icone: FolderOpen, motsCles: 'pièces fichiers justificatifs rejets' },
    reclamations: { titre: 'Réclamations', icone: MessageSquareWarning, motsCles: 'contestations réponses' },
    deliberations: { titre: 'Résultats universitaires', icone: GraduationCap, motsCles: 'délibérations procès verbaux pv moyennes notes crédits rangs filières niveaux' },
    sejours: { titre: 'Séjours et chambres', icone: BedDouble, motsCles: 'logements hébergements attributions cités bâtiments lits contrats entrées rendez-vous' },
    loyers: { titre: 'Loyers et paiements', icone: Wallet, motsCles: 'impayés payés avances retards dettes échéances mois montants reçus finances' },
    caution: { titre: 'Caution et remboursements', icone: PiggyBank, motsCles: 'cautions garanties versées détenues remboursées reçus finances' },
    discipline: { titre: 'Discipline et sanctions', icone: Gavel, motsCles: 'incidents disciplinaires notes conduite points avertissements exclusions expulsions' },
    absences: { titre: 'Autorisations d’absence', icone: CalendarOff, motsCles: 'absences congés retours' },
    reaffectations: { titre: 'Réaffectations et permutations', icone: ArrowLeftRight, motsCles: 'changements chambres transferts' },
    maintenance: { titre: 'Signalements de maintenance', icone: Wrench, motsCles: 'pannes problèmes réparations travaux' },
    sorties: { titre: 'États des lieux et départs', icone: DoorOpen, motsCles: 'edl inventaires entrées sorties décomptes retenues restitutions' },
};

/** Ignorés dans la saisie : « la chambre », « état des lieux ». */
const MOTS_VIDES = new Set(['l', 'd', 'le', 'la', 'les', 'de', 'des', 'du', 'et', 'un', 'une']);

const mots = (texte: string) =>
    sansAccents(texte)
        .split(/[^a-z0-9]+/)
        .filter(Boolean);

/** Sections dont le titre ou les mots-clés contiennent chaque mot saisi (début de mot suffisant), sans tenir compte des accents. */
export function sectionsTrouvees(cles: CleSection[], recherche: string): CleSection[] {
    const termes = mots(recherche).filter((mot) => !MOTS_VIDES.has(mot));

    return cles.filter((cle) => {
        const index = mots(`${SECTIONS[cle].titre} ${SECTIONS[cle].motsCles}`);
        return termes.every((terme) => index.some((mot) => mot.startsWith(terme)));
    });
}
