import { Link } from '@inertiajs/react';
import { ArrowLeft } from 'lucide-react';
import { Encadre, Lignes } from '@/components/vie-residentielle/shared';
import { AdminLayout } from '@/components/layout/admin-layout';
import { ICON } from '@/components/layout/app-sidebar';
import { PageHeader } from '@/components/ui/page-header';
import { Formulaire as FormulaireAdmission, type DemandeProps } from '@/pages/Etudiant/Auth/Demande';
import { Formulaire as FormulaireReadmission, type ReadmissionProps } from '@/pages/Etudiant/Readmission';

type Props = {
    volet: 'admission' | 'readmission';
    /** Données du formulaire d'admission (`AdmissionFormulaire::donneesPour`), null pour une réadmission. */
    admission: Omit<DemandeProps, 'ficheUrl' | 'liens' | 'logoUrl' | 'year'> | null;
    /** Données du formulaire de réadmission (une seule campagne, sans date limite), null pour une admission. */
    readmission: Omit<ReadmissionProps, 'liens'> | null;
    contexte: { campagne: string; volet: string; etudiant: string | null; motif: string };
    urls: { envoyer: string; retour: string };
};

/**
 * Saisie d'une demande par dérogation par l'agent (docs/notes/demande-par-derogation.md) : le formulaire de l'étudiant
 * (admission ou réadmission), avec les mêmes pièces, ouvert depuis « Demande par dérogation » de la liste des demandes.
 */
export default function DemandeDerogation({ volet, admission, readmission, contexte, urls }: Props) {
    return (
        <AdminLayout title="Demande par dérogation" parent={{ label: 'Toutes les demandes', href: urls.retour }}>
            <PageHeader
                title="Demande par dérogation"
                description={`${contexte.volet} · ${contexte.campagne}`}
                actions={
                    <Link
                        href={urls.retour}
                        className="inline-flex h-10 items-center gap-2 rounded-brand border border-gray-300 bg-white px-4 text-sm font-medium text-muted hover:bg-surface hover:text-primary"
                    >
                        <ArrowLeft {...ICON} aria-hidden /> Retour aux demandes
                    </Link>
                }
            />

            <div className="mx-auto flex w-full max-w-3xl flex-col gap-5">
                <section className="space-y-3 rounded-brand border bg-white p-4 md:p-5">
                    <Lignes
                        lignes={[
                            ['Campagne', contexte.campagne],
                            ['Type de demande', contexte.volet],
                            ...(contexte.etudiant ? ([['Ancien résident', contexte.etudiant]] as [string, string][]) : []),
                            ['Motif de la dérogation', contexte.motif],
                        ]}
                    />
                </section>

                {volet === 'readmission' && readmission ? (
                    <FormulaireReadmission {...readmission} liens={{ envoyer: urls.envoyer, demandes: urls.retour }} libelleEnvoi="Enregistrer la demande" libelleRetour="Annuler" />
                ) : admission?.campagne ? (
                    <FormulaireAdmission {...admission} campagne={admission.campagne} liens={{ envoyer: urls.envoyer, connexion: urls.retour }} libelleEnvoi="Enregistrer la demande" afficherCampagne={false} />
                ) : (
                    <Encadre ton="warning">Le formulaire de cette campagne n’est pas disponible.</Encadre>
                )}
            </div>
        </AdminLayout>
    );
}
