import { zodResolver } from '@hookform/resolvers/zod';
import { Head, usePage } from '@inertiajs/react';
import { AlertCircle, ArrowRight, CheckCircle2, Clock, Download, FileText, Hash, Info, Loader2, LogIn } from 'lucide-react';
import { useState, type ReactNode } from 'react';
import { useForm } from 'react-hook-form';
import { z } from 'zod';
import { Notice } from '@/components/etudiant/panneau';
import { ICON } from '@/components/layout/app-sidebar';
import { Button, buttonVariants } from '@/components/ui/button';
import { Field } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { envoyer } from '@/lib/inertia-form';
import { cn } from '@/lib/utils';
import { AvantDeCommencer, Carte, Formulaire as FormulaireAdmission, type DemandeProps } from '@/pages/Etudiant/Auth/Demande';
import { Formulaire as FormulaireReadmission, type ReadmissionProps } from '@/pages/Etudiant/Readmission';
import type { SharedProps } from '@/types/global';

type Props = {
    /**
     * `identification` : lien valable, matricule ou numéro de table à donner ; `formulaire` : numéro reconnu ;
     * `invalide` : lien expiré, annulé, déjà utilisé ou inconnu ; `enregistree` : demande envoyée.
     */
    etat: 'identification' | 'formulaire' | 'invalide' | 'enregistree';
    volet?: 'admission' | 'readmission';
    admission?: Omit<DemandeProps, 'ficheUrl' | 'liens' | 'logoUrl' | 'year'> | null;
    readmission?: Omit<ReadmissionProps, 'liens'> | null;
    destinataire?: string | null;
    /** Matricule ou numéro de table reconnu (formulaire). */
    identifiant?: string;
    expire?: string;
    /** Adresse de l'identification (matricule ou numéro de table). */
    identifier?: string;
    envoyer?: string;
    erreur?: string;
    ficheUrl?: string | null;
    connexion: string;
    logoUrl: string;
    year: number;
};

/**
 * Lien temporaire de demande par dérogation (`/demande-par-derogation/{jeton}`, docs/notes/demande-par-derogation.md) :
 * l'étudiant donne son matricule ou son numéro de table, puis remplit, sans connexion et une seule fois, le formulaire
 * d'admission ou de réadmission de la campagne.
 */
export default function DemandeDerogation(props: Props) {
    const { flash, systeme } = usePage<SharedProps>().props;
    const [demarre, setDemarre] = useState(false);
    const titre = props.volet === 'readmission' ? 'Demande de réadmission' : 'Demande d’hébergement étudiant';

    let contenu: ReactNode;
    if (props.etat === 'enregistree') {
        contenu = (
            <Carte surtitre="Demande par dérogation" titre="Demande enregistrée">
                <Notice icone={CheckCircle2}>{flash.success ?? 'Votre demande a bien été enregistrée.'}</Notice>
                {props.ficheUrl && (
                    <div className="mt-4 flex flex-col gap-3 rounded-brand border p-4 sm:flex-row sm:items-center">
                        <span className="grid size-10 shrink-0 place-items-center rounded-brand bg-soft text-primary">
                            <FileText {...ICON} />
                        </span>
                        <div className="min-w-0 flex-1">
                            <p className="text-sm font-medium text-gray-900">Votre fiche de demande</p>
                            <p className="text-xs text-muted">Téléchargez-la maintenant et conservez-la : elle récapitule votre demande et porte son numéro.</p>
                        </div>
                        <a href={props.ficheUrl} className={cn(buttonVariants(), 'shrink-0 font-medium')}>
                            <Download {...ICON} />
                            Télécharger la fiche
                        </a>
                    </div>
                )}
                <LienConnexion href={props.connexion} />
            </Carte>
        );
    } else if (props.etat === 'identification' && props.identifier) {
        contenu = <Identification url={props.identifier} erreur={flash.error} />;
    } else if (props.etat === 'invalide' || !props.envoyer) {
        contenu = (
            <Carte surtitre="Demande par dérogation" titre="Lien indisponible">
                <Notice icone={Info}>{props.erreur ?? 'Ce lien n’est pas valide.'} Contactez le service Logement du CROU si vous devez encore déposer votre demande.</Notice>
                <LienConnexion href={props.connexion} />
            </Carte>
        );
    } else if (props.volet === 'readmission' && props.readmission) {
        contenu = <FormulaireReadmission {...props.readmission} liens={{ envoyer: props.envoyer, demandes: props.connexion }} libelleRetour="Annuler" />;
    } else if (props.admission?.campagne) {
        contenu = demarre ? (
            <FormulaireAdmission {...props.admission} campagne={props.admission.campagne} liens={{ envoyer: props.envoyer, connexion: props.connexion }} afficherCampagne={false} />
        ) : (
            <AvantDeCommencer documents={props.admission.documents} onCommencer={() => setDemarre(true)} />
        );
    } else {
        contenu = (
            <Carte surtitre="Demande par dérogation" titre="Formulaire indisponible">
                <Notice icone={Info}>Le formulaire de cette campagne n’est pas disponible. Contactez le service Logement du CROU.</Notice>
            </Carte>
        );
    }

    return (
        <>
            <Head title="Demande par dérogation" />
            <div className="min-h-dvh bg-surface">
                <header className="sticky top-0 z-30 border-b bg-white/95 backdrop-blur">
                    <div className="mx-auto flex max-w-3xl items-center gap-3 px-4 py-3">
                        <img src={props.logoUrl} alt={`Logo ${systeme.nom}`} className="size-10 shrink-0 rounded-brand object-contain ring-1 ring-soft" />
                        <div className="min-w-0">
                            <p className="truncate text-sm font-medium text-gray-900">{systeme.nom}</p>
                            <p className="truncate text-xs text-muted">Hébergement universitaire</p>
                        </div>
                    </div>
                </header>

                <main className="mx-auto flex w-full max-w-3xl flex-col gap-5 px-4 py-6 md:py-8">
                    <div>
                        <h1 className="text-xl font-medium text-gray-900">{titre}</h1>
                        <p className="mt-1 text-sm text-muted">
                            Demande par dérogation{props.destinataire ? ` pour ${props.destinataire}` : ''}
                            {props.etat === 'formulaire' && props.identifiant ? ` · N° ${props.identifiant}` : ''}
                            {(props.etat === 'formulaire' || props.etat === 'identification') && props.expire && (
                                <span className="ml-1 inline-flex items-center gap-1">
                                    · <Clock {...ICON} className="size-3.5" /> lien valable jusqu’au {props.expire}
                                </span>
                            )}
                        </p>
                    </div>
                    {contenu}
                </main>

                <footer className="pb-6 text-center text-xs text-muted">© {props.year} {systeme.nom}</footer>
            </div>
        </>
    );
}

const schemaIdentification = z.object({
    identifiant: z
        .string()
        .trim()
        .min(1, 'Saisissez votre matricule ou votre numéro de table.')
        .max(50, '50 caractères au maximum.'),
});

/** Matricule ou numéro de table demandé avant d'ouvrir le formulaire : il doit être l'un de ceux donnés au service Logement. */
function Identification({ url, erreur }: { url: string; erreur?: string | null }) {
    const {
        register,
        handleSubmit,
        setError,
        formState: { errors, isSubmitting },
    } = useForm<z.infer<typeof schemaIdentification>>({ resolver: zodResolver(schemaIdentification), mode: 'onTouched', defaultValues: { identifiant: '' } });

    const soumettre = handleSubmit((v) => envoyer(url, { identifiant: v.identifiant.trim() }, { setError, champs: ['identifiant'] }));

    return (
        <Carte surtitre="Demande par dérogation" titre="Identifiez-vous">
            <form onSubmit={soumettre} noValidate className="flex flex-col gap-4">
                {erreur && (
                    <div role="alert" className="flex gap-2 rounded-brand border border-red-200 bg-red-50 p-3 text-sm text-red-700">
                        <AlertCircle {...ICON} className="mt-0.5 shrink-0" />
                        <span>{erreur}</span>
                    </div>
                )}
                <p className="text-sm text-muted">Saisissez le numéro communiqué au service Logement du CROU pour ouvrir le formulaire de demande.</p>
                <Field id="dd-identifiant" label="Matricule ou numéro de table" required error={errors.identifiant?.message}>
                    <Input id="dd-identifiant" autoComplete="off" autoFocus placeholder="Ex. : 22ETU0145 ou 245678A" icon={<Hash />} invalid={!!errors.identifiant} {...register('identifiant')} />
                </Field>
                <Button type="submit" disabled={isSubmitting} className="w-full font-medium sm:w-fit sm:self-end">
                    {isSubmitting ? <Loader2 {...ICON} className="animate-spin" /> : <ArrowRight {...ICON} />}
                    Continuer
                </Button>
            </form>
        </Carte>
    );
}

function LienConnexion({ href }: { href: string }) {
    return (
        <a href={href} className={cn(buttonVariants({ variant: 'accent' }), 'mt-4 w-full font-medium sm:w-fit')}>
            <LogIn {...ICON} />
            Accéder à mon espace
        </a>
    );
}
