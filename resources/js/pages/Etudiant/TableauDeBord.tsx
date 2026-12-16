import { Link } from '@inertiajs/react';
import {
    BedDouble,
    Building2,
    ChartColumn,
    ChevronRight,
    CircleCheck,
    ClipboardCheck,
    Clock,
    Coins,
    CreditCard,
    DoorOpen,
    FilePenLine,
    FilePlus,
    FileText,
    GraduationCap,
    Info,
    ListChecks,
    Mail,
    Phone,
    UserRound,
    Wrench,
    type LucideIcon,
} from 'lucide-react';
import { useEffect, useState } from 'react';
import { IconeLigne, Ligne, Liste, Notice, Panneau, Vide } from '@/components/etudiant/panneau';
import { ApercuPdfDialog } from '@/components/pdf/apercu-pdf-dialog';
import { ReponseProposition, type Proposition } from '@/components/etudiant/reponse-proposition';
import { ICON } from '@/components/layout/app-sidebar';
import { EtudiantLayout } from '@/components/layout/etudiant-layout';
import { Badge } from '@/components/ui/badge';
import { buttonVariants } from '@/components/ui/button';
import { Separator } from '@/components/ui/separator';
import { StatCard, type KpiTone } from '@/components/ui/stat-card';
import { cn } from '@/lib/utils';

type Activite = { date: string; icone: 'credit-card' | 'wrench' | 'file-pen-line' | 'bed-double'; fait: boolean; texte: string; statut: string };

type Resident = {
    chambre: string | null;
    /** « Lit 2 », null pour une attribution sans lit. */
    lit: string | null;
    batiment: string | null;
    loyer: string;
    resteAPayer: string;
    nbImpayes: number;
    /** Note de conduite (paramétrage des sanctions), null sans module de sanctions. */
    conduite: { note: string; retires: string | null; ton: KpiTone } | null;
    prochainPaiement: string | null;
    activites: Activite[];
    infos: {
        residence: string | null;
        adresse: string | null;
        chambre: string | null;
        responsable: string | null;
        telephoneResponsable: string | null;
        emailResponsable: string | null;
        telephones: string[];
        services: string[];
    };
    urls: { paiements: string; maintenance: string; contrat: string; profil: string };
};

/** Séjour clôturé, sans nouvelle demande en cours (EtudiantDashboard::ancienResident). */
type AncienResident = {
    chambre: string | null;
    batiment: string | null;
    residence: string | null;
    sortieLe: string | null;
    motif: string | null;
    resteAPayer: string;
    nbImpayes: number;
    caution: string | null;
    cautionRestitueeLe: string | null;
    cautionARestituer: boolean;
    soldeDebiteur: string | null;
    edlASigner: boolean;
    readmission: { campagnes: { libelle: string; dateLimite: string | null }[]; message: string | null };
    activites: Activite[];
    urls: { readmission: string; etatDesLieux: string | null; decompte: string | null; paiements: string; remboursement: string };
};

type Demande = {
    existe: boolean;
    numero: string | null;
    soumiseLe: string | null;
    echeance: string | null;
    echeanceCourte: string | null;
    echeanceIso: string | null;
    moyenne: string | number | null;
    residenceSouhaitee: string | null;
    /** Dossier en cours sans chambre attribuée (EtudiantDashboard::ETATS_ATTENTE_ATTRIBUTION). */
    enAttenteAttribution: boolean;
    documentsPourcentage: number;
    documentsValides: number;
    documents: { id: string; nom: string; statut: 'valide' | 'rejete' | 'en_attente' }[];
    decision: Proposition | null;
    acceptee: boolean;
};

type TableauDeBordProps = {
    anneeAcademique: string;
    statut: { code: string | null; libelle: string; ton: KpiTone };
    resident: Resident | null;
    ancienResident: AncienResident | null;
    demande: Demande | null;
};

const ICONES_ACTIVITE: Record<Activite['icone'], LucideIcon> = {
    'credit-card': CreditCard,
    wrench: Wrench,
    'file-pen-line': FilePenLine,
    'bed-double': BedDouble,
};

/** Tableau de bord de l'espace étudiant : vue résident (chambre confirmée), ancien résident (séjour clôturé) ou suivi de la demande d'hébergement. */
export default function TableauDeBord(props: TableauDeBordProps) {
    return (
        <EtudiantLayout title="Tableau de bord">
            <div className="flex flex-col gap-5">
                {props.resident ? (
                    <VueResident {...props} resident={props.resident} />
                ) : props.ancienResident ? (
                    <VueAncienResident {...props} ancien={props.ancienResident} />
                ) : (
                    props.demande && <VueDemande {...props} demande={props.demande} />
                )}
            </div>
        </EtudiantLayout>
    );
}

function EnTete({ titre, sousTitre, pastille }: { titre: string; sousTitre?: string; pastille: { libelle: string; icone: LucideIcon; ton: 'vert' | 'orange' | 'neutre' } }) {
    const Icone = pastille.icone;

    return (
        <>
            <header className="flex flex-col gap-3">
                <div className="flex flex-wrap items-start justify-between gap-3">
                    <div className="min-w-0">
                        <h1 className="page-title text-xl font-medium text-gray-900">{titre}</h1>
                        {sousTitre && <p className="mt-2 text-sm text-muted">{sousTitre}</p>}
                    </div>
                    <span
                        className={cn(
                            'inline-flex items-center gap-1.5 rounded-full px-3 py-1 text-sm font-medium',
                            pastille.ton === 'vert' ? 'bg-soft text-primary' : pastille.ton === 'orange' ? 'bg-accent/15 text-amber-800' : 'border bg-white text-muted',
                        )}
                    >
                        <Icone {...ICON} size={16} />
                        {pastille.libelle}
                    </span>
                </div>
            </header>
            <Separator />
        </>
    );
}

function ActiviteRecente({ activites }: { activites: Activite[] }) {
    return (
        <Panneau surtitre="Activité" titre="Activité récente" badge={`${activites.length} ${activites.length > 1 ? 'événements' : 'événement'}`}>
            {activites.length === 0 ? (
                <Vide icone={Clock}>Aucune activité récente.</Vide>
            ) : (
                <Liste>
                    {activites.map((activite, index) => (
                        <Ligne
                            key={`${activite.texte}-${index}`}
                            icone={ICONES_ACTIVITE[activite.icone]}
                            ton={activite.fait ? 'vert' : undefined}
                            titre={activite.texte}
                            detail={activite.date}
                            complement={<Badge variant={activite.fait ? 'success' : 'warning'}>{activite.statut}</Badge>}
                        />
                    ))}
                </Liste>
            )}
        </Panneau>
    );
}

/** Séjour clôturé : la réadmission d'abord, puis le rappel du dernier séjour (décompte, état des lieux, caution). */
function VueAncienResident({ ancien }: TableauDeBordProps & { ancien: AncienResident }) {
    const { readmission, urls } = ancien;
    const [apercu, setApercu] = useState(false);

    return (
        <>
            <EnTete
                titre="Mon tableau de bord"
                sousTitre="Votre séjour en résidence est terminé. Votre compte et vos documents restent accessibles."
                pastille={{ libelle: 'Ancien résident', icone: DoorOpen, ton: 'neutre' }}
            />

            {readmission.campagnes.length ? (
                <section className="rounded-brand border bg-white p-4 md:p-5">
                    <div className="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
                        <div className="flex flex-col gap-1 text-sm text-muted">
                            <p>La réadmission est ouverte : déposez votre demande avec votre compte actuel.</p>
                            <ul className="flex flex-col gap-0.5">
                                {readmission.campagnes.map((campagne) => (
                                    <li key={campagne.libelle}>
                                        <span className="text-gray-900">{campagne.libelle}</span>
                                        {campagne.dateLimite && `, jusqu’au ${campagne.dateLimite}`}
                                    </li>
                                ))}
                            </ul>
                        </div>
                        <Link href={urls.readmission} className={cn(buttonVariants(), 'w-full shrink-0 font-medium sm:w-auto')}>
                            <FilePlus {...ICON} aria-hidden />
                            Faire une demande de réadmission
                        </Link>
                    </div>
                </section>
            ) : (
                <Panneau surtitre="Réadmission" titre="Réadmission indisponible">
                    <Notice icone={Info}>{readmission.message}</Notice>
                </Panneau>
            )}

            <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
                <StatCard compact label="Dernière chambre" value={ancien.chambre ?? '—'} tone="blue" extra={ancien.batiment ?? undefined} />
                <StatCard compact label="Date de sortie" value={ancien.sortieLe ?? '—'} tone="green" />
                <StatCard compact
                    label="Loyers restant dus"
                    value={ancien.resteAPayer}
                    tone="amber"
                    extra={ancien.nbImpayes > 0 ? `${ancien.nbImpayes} ${ancien.nbImpayes > 1 ? 'impayés' : 'impayé'}` : 'À jour'}
                    highlight={ancien.nbImpayes > 0}
                />
                <StatCard compact
                    label="Caution à restituer"
                    value={ancien.caution ?? '—'}
                    tone="plum"
                    extra={ancien.cautionRestitueeLe ? `Restituée le ${ancien.cautionRestitueeLe}` : ancien.cautionARestituer ? 'En attente' : undefined}
                />
            </div>

            <div className="grid grid-cols-1 gap-5 lg:grid-cols-[minmax(0,3fr)_minmax(0,2fr)]">
                <ActiviteRecente activites={ancien.activites} />

                <Panneau surtitre="Résidence" titre="Mon dernier séjour">
                    <Liste>
                        <Ligne icone={Building2} libelle="Résidence" titre={ancien.residence ?? 'Non renseignée'} />
                        {ancien.motif && <Ligne icone={DoorOpen} libelle="Motif de la sortie" titre={ancien.motif} />}
                        {ancien.soldeDebiteur && <Ligne icone={Coins} ton="orange" libelle="Somme due au titre de la sortie" titre={ancien.soldeDebiteur} />}
                        {ancien.nbImpayes > 0 && (
                            <Ligne icone={CreditCard} ton="orange" titre="Régler mes loyers" detail={`Reste dû : ${ancien.resteAPayer}`} href={urls.paiements} fin={ChevronRight} />
                        )}
                        {urls.etatDesLieux && (
                            <Ligne
                                icone={ClipboardCheck}
                                ton={ancien.edlASigner ? 'orange' : 'vert'}
                                titre="État des lieux de sortie"
                                detail={ancien.edlASigner ? 'Votre signature est attendue' : 'Signé'}
                                href={urls.etatDesLieux}
                                fin={ChevronRight}
                            />
                        )}
                        {urls.decompte && (
                            <Ligne icone={FileText} titre="Décompte de sortie" detail="Voir puis télécharger le PDF" onClick={() => setApercu(true)} fin={ChevronRight} />
                        )}
                        <Ligne
                            icone={Coins}
                            ton={ancien.cautionARestituer ? 'orange' : undefined}
                            titre="Remboursement de ma caution"
                            detail={ancien.cautionRestitueeLe ? `Remboursée le ${ancien.cautionRestitueeLe}` : 'Demander et suivre le remboursement'}
                            href={urls.remboursement}
                            fin={ChevronRight}
                        />
                    </Liste>
                </Panneau>
            </div>

            <ApercuPdfDialog
                url={apercu ? urls.decompte : null}
                titre="Décompte de sortie"
                description="Retenues et caution à restituer, établies à l’état des lieux de sortie."
                chargement="Préparation du décompte…"
                onClose={() => setApercu(false)}
            />
        </>
    );
}

function VueResident({ resident }: TableauDeBordProps & { resident: Resident }) {
    const actions: { href: string; icone: LucideIcon; titre: string; detail: string; urgent?: boolean; nouvelOnglet?: boolean }[] = [
        {
            href: resident.urls.paiements,
            icone: CreditCard,
            titre: 'Payer mon loyer',
            detail: resident.prochainPaiement ? `Prochaine échéance : ${resident.prochainPaiement}` : 'Paiement en ligne',
            urgent: resident.nbImpayes > 0,
        },
        { href: resident.urls.maintenance, icone: Wrench, titre: 'Maintenance', detail: 'Signaler un problème technique' },
        { href: resident.urls.contrat, icone: FileText, titre: 'Mon contrat', detail: 'Consulter et télécharger', nouvelOnglet: true },
        { href: resident.urls.profil, icone: UserRound, titre: 'Mon profil', detail: 'Coordonnées et mot de passe' },
    ];
    const infos = resident.infos;

    return (
        <>
            <EnTete titre="Mon tableau de bord" pastille={{ libelle: 'Résident actif', icone: CircleCheck, ton: 'vert' }} />

            <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
                <StatCard
                    compact
                    label="Chambre attribuée"
                    value={[resident.chambre ?? '—', resident.lit].filter(Boolean).join(' · ')}
                    tone="blue"
                    extra={resident.batiment ?? undefined}
                />
                <StatCard compact label="Loyer mensuel" value={resident.loyer} tone="green" />
                <StatCard compact
                    label="Reste à payer"
                    value={resident.resteAPayer}
                    tone="amber"
                    extra={resident.nbImpayes > 0 ? `${resident.nbImpayes} ${resident.nbImpayes > 1 ? 'impayés' : 'impayé'}` : 'À jour'}
                    highlight={resident.nbImpayes > 0}
                />
                {resident.conduite && (
                    <StatCard compact
                        label="Conduite"
                        value={resident.conduite.note}
                        tone={resident.conduite.ton}
                        extra={resident.conduite.retires ?? 'Aucun retrait'}
                        highlight={resident.conduite.ton === 'red'}
                    />
                )}
            </div>

            <div className="grid grid-cols-1 gap-5 lg:grid-cols-[minmax(0,3fr)_minmax(0,2fr)]">
                <ActiviteRecente activites={resident.activites} />


                <Panneau surtitre="Résidence" titre="Informations pratiques">
                    <Liste>
                        <Ligne
                            icone={Building2}
                            libelle="Résidence"
                            titre={infos.residence ?? 'Non attribuée'}
                            detail={infos.adresse && <span className="whitespace-normal">{infos.adresse}</span>}
                        />
                        <Ligne icone={DoorOpen} libelle="Chambre actuelle" titre={infos.chambre ?? 'Non attribuée'} />
                        <Ligne
                            icone={ListChecks}
                            libelle="Services disponibles"
                            titre={<span className="whitespace-normal">{infos.services.join(' · ') || 'Aucun service renseigné'}</span>}
                        />
                        <Ligne icone={UserRound} libelle="Responsable de la cité" titre={infos.responsable ?? 'Non renseigné'} />
                        {infos.telephoneResponsable && (
                            <Ligne
                                icone={Phone}
                                libelle="Téléphone du responsable"
                                titre={infos.telephoneResponsable}
                                href={`tel:${infos.telephoneResponsable.replace(/[^0-9+]/g, '')}`}
                            />
                        )}
                        {infos.emailResponsable && (
                            <Ligne icone={Mail} libelle="E-mail du responsable" titre={infos.emailResponsable} href={`mailto:${infos.emailResponsable}`} />
                        )}
                        <Ligne
                            icone={Phone}
                            libelle="Numéros de la cité"
                            titre={infos.telephones.length ? (
                                <span className="flex flex-wrap gap-x-4 gap-y-1">
                                    {infos.telephones.map((telephone) => (
                                        <a key={telephone} href={`tel:${telephone.replace(/[^0-9+]/g, '')}`} className="text-primary underline">
                                            {telephone}
                                        </a>
                                    ))}
                                </span>
                            ) : 'Non renseignés'}
                        />
                    </Liste>
                </Panneau>
            </div>

            <Panneau surtitre="Raccourcis" titre="Actions rapides">
                <ul className="-mx-2 grid gap-1 sm:grid-cols-2 xl:grid-cols-4">
                    {actions.map((action) => (
                        <li key={action.titre}>
                            <a
                                href={action.href}
                                {...(action.nouvelOnglet ? { target: '_blank', rel: 'noopener noreferrer' } : {})}
                                className="group flex min-h-14 items-start gap-3 rounded-brand px-2 py-2.5 hover:bg-surface focus-visible:ring-2 focus-visible:ring-secondary focus-visible:outline-none"
                            >
                                <IconeLigne icone={action.icone} ton={action.urgent ? 'orange' : undefined} />
                                <span className="min-w-0 flex-1">
                                    <strong className="block text-sm font-medium text-gray-900 group-hover:text-primary">{action.titre}</strong>
                                    <small className="block text-xs text-muted">{action.detail}</small>
                                </span>
                                <ChevronRight {...ICON} className="mt-2.5 shrink-0 text-muted group-hover:text-primary" />
                            </a>
                        </li>
                    ))}
                </ul>
            </Panneau>
        </>
    );
}

/** Ordre du traitement : la vérification est franchie à l'admission (liste définitive publiée). */

/** Jours restants avant l'échéance (fin de journée), recalculés chaque minute. */
function useJoursRestants(echeanceIso: string | null): number | null {
    const [maintenant, setMaintenant] = useState(() => Date.now());

    useEffect(() => {
        const minuteur = window.setInterval(() => setMaintenant(Date.now()), 60_000);

        return () => window.clearInterval(minuteur);
    }, []);

    if (!echeanceIso) return null;
    const reste = new Date(echeanceIso).getTime() - maintenant;

    return reste <= 0 ? 0 : Math.ceil(reste / 86_400_000);
}

function VueDemande({ demande, statut, anneeAcademique }: TableauDeBordProps & { demande: Demande }) {
    const jours = useJoursRestants(demande.echeanceIso);
    const nbDocuments = demande.documents.length;
    const enAttente = statut.code === 'En_attente';
    const sousTitre = demande.acceptee
        ? 'Votre demande est acceptée : l’attribution de votre chambre est en cours.'
        : demande.existe
          ? 'Votre demande est en cours de traitement par le CROU.'
          : 'Vous n’avez pas encore de demande d’hébergement pour cette année.';

    return (
        <>
            <EnTete
                titre="Ma demande d’hébergement"
                sousTitre={sousTitre}
                pastille={{ libelle: statut.libelle, icone: enAttente ? Clock : Info, ton: enAttente ? 'orange' : 'vert' }}
            />

            <div className={cn('grid grid-cols-2 gap-3', demande.decision ? 'lg:grid-cols-4' : 'lg:grid-cols-3')}>
                <StatCard compact label="Numéro de demande" value={demande.numero ?? '—'} tone="blue" />
                <StatCard compact label="Soumise le" value={demande.soumiseLe ?? '—'} tone="green" />
                {demande.decision && (
                    <StatCard compact
                        label="Délai de validation"
                        value={demande.echeance ?? '—'}
                        tone="amber"
                        extra={jours === null ? undefined : jours === 0 ? 'Délai expiré' : `${jours} ${jours > 1 ? 'jours restants' : 'jour restant'}`}
                        highlight={jours !== null && jours <= 7}
                    />
                )}
                <StatCard compact label="Documents validés" value={`${demande.documentsPourcentage} %`} tone="plum" extra={`${demande.documentsValides}/${nbDocuments}`} />
            </div>

            {/* Décision attendue de l'étudiant : placée avant le détail pour être vue en premier. */}
            {demande.decision && (
                <section className="flex flex-col gap-3 rounded-brand border bg-white p-4 md:p-5">
                    <p className="text-sm text-gray-900">
                        {`Une chambre vous est proposée${demande.decision.chambre ? ` : ${demande.decision.chambre}` : ''}.`}
                    </p>
                    <ReponseProposition proposition={demande.decision} />
                    <Notice icone={Info}>
                        <strong className="font-medium">Important :</strong> vous devez accepter ou refuser cette demande avant le{' '}
                        <strong className="font-medium">{demande.echeanceCourte ?? 'une date à préciser'}</strong>. Passé ce délai, votre demande sera
                        traitée automatiquement.
                    </Notice>
                </section>
            )}

            <div className="grid grid-cols-1 gap-5 lg:grid-cols-[minmax(0,3fr)_minmax(0,2fr)]">
                <Panneau surtitre="Admission" titre="Détail de la demande">
                    <Liste>
                        <Ligne icone={GraduationCap} libelle="Année académique" titre={anneeAcademique || 'Non renseignée'} />
                        <Ligne icone={FilePenLine} libelle="Type de demande" titre="Première demande" />
                        {demande.moyenne !== null && demande.moyenne !== '' && <Ligne icone={ChartColumn} libelle="Moyenne" titre={`${demande.moyenne}/20`} />}
                        <Ligne icone={Building2} libelle="Résidence souhaitée" titre={demande.residenceSouhaitee ?? 'Non spécifiée'} />
                    </Liste>

                    {demande.enAttenteAttribution && (
                        <div className="mt-4 border-t pt-4">
                            <Notice icone={Clock}>
                                <strong className="font-medium">En attente d’attribution de chambre.</strong> Votre demande est en cours de traitement : vous
                                serez informé(e) dès qu’une chambre vous sera attribuée.
                            </Notice>
                        </div>
                    )}
                </Panneau>

                <Panneau surtitre="Pièces" titre="Documents fournis" badge={`${demande.documentsValides}/${nbDocuments} validés`}>
                    {nbDocuments === 0 ? (
                        <Vide icone={FileText}>Aucun document fourni pour le moment.</Vide>
                    ) : (
                        <Liste>
                            {demande.documents.map((document) => (
                                <Ligne
                                    key={document.id}
                                    icone={FileText}
                                    ton={document.statut === 'valide' ? 'vert' : undefined}
                                    titre={document.nom}
                                    complement={
                                        <Badge variant={document.statut === 'valide' ? 'success' : document.statut === 'rejete' ? 'danger' : 'warning'}>
                                            {document.statut === 'valide' ? 'Validé' : document.statut === 'rejete' ? 'Rejeté' : 'En attente'}
                                        </Badge>
                                    }
                                />
                            ))}
                        </Liste>
                    )}
                </Panneau>
            </div>
        </>
    );
}
