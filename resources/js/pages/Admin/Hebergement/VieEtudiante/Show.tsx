import { Printer, Search } from 'lucide-react';
import { useState } from 'react';
import { nomComplet, type NomPrenoms } from '@/components/etudiant/colonnes-nom';
import { AdminLayout } from '@/components/layout/admin-layout';
import { ICON } from '@/components/layout/app-sidebar';
import { fcfa } from '@/components/paiements/shared';
import { LienPdf } from '@/components/pdf/lien-pdf';
import { Accordion } from '@/components/ui/accordion';
import { Button, buttonVariants } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { PageHeader } from '@/components/ui/page-header';
import { StatCard } from '@/components/ui/stat-card';
import {
    COLONNES_ABSENCES,
    COLONNES_DELIBERATIONS,
    COLONNES_DEMANDES,
    COLONNES_DOCUMENTS,
    COLONNES_ETATS_DES_LIEUX,
    COLONNES_INCIDENTS,
    COLONNES_LOYERS,
    COLONNES_MAINTENANCE,
    COLONNES_REAFFECTATIONS,
    COLONNES_RECLAMATIONS,
    COLONNES_REMBOURSEMENTS,
    COLONNES_SANCTIONS,
    COLONNES_SEJOURS,
    COLONNES_SORTIES,
} from '@/components/vie-etudiante/colonnes';
import { Bloc, Fiche, SousTitre, TableauBloc } from '@/components/vie-etudiante/elements';
import { sectionsTrouvees, type CleSection } from '@/components/vie-etudiante/sections';
import type { Blocs } from '@/components/vie-etudiante/types';
import { dateFr, nombre } from '@/lib/text';
import { cn } from '@/lib/utils';

type Props = {
    etudiant: NomPrenoms & {
        id: string;
        matricule: string | null;
        num_table_bac: string | null;
    };
    /** Une sanction est en vigueur (le bloc Discipline est signalé en rouge). */
    sanction_active: boolean;
    blocs: Blocs;
    urls: { liste: string; pdf: string | null };
};

/** « 3 demandes », « 1 demande », « Aucune demande ». */
const compte = (total: number, singulier: string, aucun: string, pluriel = `${singulier}s`) => (total === 0 ? aucun : `${nombre(total)} ${total > 1 ? pluriel : singulier}`);

/** Vie étudiante › dossier complet de l'étudiant depuis sa première demande, un accordéon par domaine. */
export default function VieEtudianteShow({ etudiant, sanction_active, blocs, urls }: Props) {
    const { identite, demandes, documents, reclamations, deliberations, sejours, loyers, caution, discipline, absences, reaffectations, maintenance, sorties } = blocs;
    const cles = (Object.keys(blocs) as CleSection[]).filter((cle) => blocs[cle] !== null);
    const [ouverts, setOuverts] = useState<string[]>(() => ['identite', 'demandes'].filter((cle) => cles.includes(cle as CleSection)));
    const [recherche, setRecherche] = useState('');
    const trouvees = sectionsTrouvees(cles, recherche);
    const toutDeplie = trouvees.every((cle) => ouverts.includes(cle));

    const rechercher = (texte: string) => {
        setRecherche(texte);
        // Une seule section trouvée parmi plusieurs : elle s'ouvre directement.
        const resultat = sectionsTrouvees(cles, texte);
        if (resultat.length === 1 && cles.length > 1) setOuverts((precedents) => [...new Set([...precedents, resultat[0]])]);
    };
    // Les sections masquées par la recherche gardent leur état.
    const toutBasculer = () => setOuverts(toutDeplie ? ouverts.filter((cle) => !trouvees.includes(cle as CleSection)) : [...new Set([...ouverts, ...trouvees])]);

    return (
        <AdminLayout
            title={nomComplet(etudiant)}
            parent={{ label: 'Vie étudiante', href: urls.liste }}
        >
            <PageHeader
                title="Dossier de l’étudiant"
                aside={
                    urls.pdf && (
                        <LienPdf href={urls.pdf} titre="Dossier de l’étudiant" className={cn(buttonVariants({ variant: 'outline', size: 'sm' }), 'h-10 px-4')}>
                            <Printer {...ICON} aria-hidden /> Imprimer / PDF
                        </LienPdf>
                    )
                }
            />

            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-4">
                {demandes && <StatCard tone="blue" label="Demandes déposées" value={nombre(demandes.length)} />}
                {sejours && <StatCard tone="green" label="Séjours" value={nombre(sejours.filter((sejour) => ['En cours', 'Terminé', 'Expulsion'].includes(sejour.statut.libelle)).length)} />}
                {loyers && (
                    <StatCard tone={loyers.reste > 0 ? 'red' : 'amber'} label="Loyers restant à payer" value={fcfa(loyers.reste)} extra={loyers.en_retard > 0 ? `${nombre(loyers.en_retard)} en retard` : undefined} />
                )}
                {discipline && <StatCard tone="plum" label="Note de conduite" value={`${nombre(discipline.note, 2)}/${nombre(discipline.initiale, 2)}`} />}
            </div>

            <section className="mt-6">
                <div className="mb-3 flex flex-wrap items-center justify-between gap-2">
                    <h2 className="text-base font-medium text-gray-900">Dossier complet</h2>
                    {cles.length > 0 && (
                        <div className="flex w-full items-center gap-2 sm:w-auto">
                            <div className="min-w-0 flex-1 sm:w-80">
                                <Input
                                    type="search"
                                    value={recherche}
                                    onChange={(event) => rechercher(event.target.value)}
                                    placeholder="Rechercher une section…"
                                    aria-label="Rechercher une section du dossier"
                                    icon={<Search />}
                                    className="h-10"
                                />
                            </div>
                            <Button variant="ghost" size="sm" className="shrink-0" disabled={trouvees.length === 0} onClick={toutBasculer}>
                                {toutDeplie && trouvees.length > 0 ? 'Tout replier' : 'Tout déplier'}
                            </Button>
                        </div>
                    )}
                </div>

                {cles.length === 0 && <p className="rounded-brand border bg-white p-6 text-center text-sm text-muted">Votre rôle ne donne accès à aucune partie de ce dossier.</p>}

                <p className="sr-only" aria-live="polite">
                    {recherche.trim() && compte(trouvees.length, 'section trouvée', 'Aucune section trouvée', 'sections trouvées')}
                </p>
                {cles.length > 0 && trouvees.length === 0 && (
                    <p className="rounded-brand border bg-white p-6 text-center text-sm text-muted">Aucune section ne correspond à « {recherche.trim()} ».</p>
                )}

                <Accordion type="multiple" value={ouverts} onValueChange={setOuverts}>
                    {identite && trouvees.includes('identite') && (
                        <Bloc cle="identite">
                            <div className="p-4">
                                <Fiche
                                    lignes={[
                                        ['Nom', etudiant.nom],
                                        ['Prénoms', etudiant.prenoms],
                                        // Nouveau bachelier sans matricule : numéro de table au bac.
                                        !etudiant.matricule && etudiant.num_table_bac ? ['N° de table au bac', etudiant.num_table_bac] : ['Matricule', etudiant.matricule],
                                        ['Civilité', identite.civilite],
                                        ['Naissance', [identite.date_naissance && dateFr(identite.date_naissance), identite.lieu_naissance].filter(Boolean).join(' · ')],
                                        ['Nationalité', identite.nationalite],
                                        ['Pièce d’identité', [identite.piece, identite.expiration_piece && `expire le ${dateFr(identite.expiration_piece)}`].filter(Boolean).join(' · ')],
                                        ['Téléphone', identite.telephones],
                                        ['E-mail', identite.emails],
                                        ['Groupe sanguin', identite.groupe_sanguin],
                                        ['Région', identite.region],
                                        ['Ville', identite.ville],
                                        ['Adresse', [identite.adresse, identite.distance !== null && `${nombre(identite.distance, 1)} km`].filter(Boolean).join(' · ')],
                                        // Rarement renseignés : affichés seulement s'ils existent.
                                        ...(identite.sante ? ([['Santé', identite.sante]] as [string, string][]) : []),
                                        ...(identite.tuteur ? ([['Tuteur', identite.tuteur]] as [string, string][]) : []),
                                    ]}
                                />
                            </div>
                        </Bloc>
                    )}

                    {demandes && trouvees.includes('demandes') && (
                        <Bloc cle="demandes" resume={compte(demandes.length, 'demande', 'Aucune demande')}>
                            <TableauBloc colonnes={COLONNES_DEMANDES} lignes={demandes} vide="Aucune demande enregistrée." />
                        </Bloc>
                    )}

                    {documents && trouvees.includes('documents') && (
                        <Bloc cle="documents" resume={compte(documents.length, 'document', 'Aucun document')}>
                            <TableauBloc colonnes={COLONNES_DOCUMENTS} lignes={documents} vide="Aucun document déposé." />
                        </Bloc>
                    )}

                    {reclamations && trouvees.includes('reclamations') && (
                        <Bloc cle="reclamations" resume={compte(reclamations.length, 'réclamation', 'Aucune réclamation')}>
                            <TableauBloc colonnes={COLONNES_RECLAMATIONS} lignes={reclamations} vide="Aucune réclamation sur ses résultats." />
                        </Bloc>
                    )}

                    {deliberations && trouvees.includes('deliberations') && (
                        <Bloc cle="deliberations" resume={compte(deliberations.length, 'délibération', 'Aucun résultat')}>
                            <TableauBloc
                                colonnes={COLONNES_DELIBERATIONS}
                                lignes={deliberations}
                                vide={etudiant.matricule ? 'Aucun procès-verbal importé ne contient ce matricule.' : 'Sans matricule, aucun procès-verbal ne peut être rapproché.'}
                            />
                        </Bloc>
                    )}

                    {sejours && trouvees.includes('sejours') && (
                        <Bloc cle="sejours" resume={compte(sejours.length, 'attribution', 'Jamais logé')}>
                            <TableauBloc colonnes={COLONNES_SEJOURS} lignes={sejours} vide="Aucune chambre ne lui a été attribuée." />
                        </Bloc>
                    )}

                    {loyers && trouvees.includes('loyers') && (
                        <Bloc
                            cle="loyers"
                            alerte={loyers.en_retard > 0}
                            resume={loyers.reste > 0 ? `Reste à payer : ${fcfa(loyers.reste)}` : compte(loyers.lignes.filter((ligne) => ligne.paye).length, 'paiement', 'Aucun paiement')}
                        >
                            <SousTitre>Total payé, tous types : {fcfa(loyers.encaisse)}</SousTitre>
                            <TableauBloc colonnes={COLONNES_LOYERS} lignes={loyers.lignes} vide="Aucun loyer ni paiement." />
                        </Bloc>
                    )}

                    {caution && trouvees.includes('caution') && (
                        <Bloc cle="caution" resume={caution.detenue > 0 ? `Détenue : ${fcfa(caution.detenue)}` : 'Aucune caution détenue'}>
                            <div className="p-4">
                                <Fiche
                                    lignes={[
                                        ['Caution versée', fcfa(caution.versee)],
                                        ['Caution détenue par le CROU', fcfa(caution.detenue)],
                                        ['Caution remboursée', fcfa(caution.remboursee)],
                                    ]}
                                />
                            </div>
                            {caution.remboursements && (
                                <div className="border-t">
                                    <SousTitre>Dossiers de remboursement</SousTitre>
                                    <TableauBloc colonnes={COLONNES_REMBOURSEMENTS} lignes={caution.remboursements} vide="Aucun dossier de remboursement." />
                                </div>
                            )}
                        </Bloc>
                    )}

                    {discipline && trouvees.includes('discipline') && (
                        <Bloc
                            cle="discipline"
                            alerte={sanction_active}
                            resume={`${compte(discipline.sanctions.length, 'sanction', 'Aucune sanction')} · ${compte(discipline.incidents.length, 'incident', 'aucun incident')}`}
                        >
                            <SousTitre>Sanctions</SousTitre>
                            <TableauBloc colonnes={COLONNES_SANCTIONS} lignes={discipline.sanctions} vide="Aucune sanction." />
                            <div className="border-t">
                                <SousTitre>Incidents disciplinaires</SousTitre>
                                <TableauBloc colonnes={COLONNES_INCIDENTS} lignes={discipline.incidents} vide="Aucun incident signalé." />
                            </div>
                        </Bloc>
                    )}

                    {absences && trouvees.includes('absences') && (
                        <Bloc cle="absences" resume={compte(absences.length, 'absence', 'Aucune absence')}>
                            <TableauBloc colonnes={COLONNES_ABSENCES} lignes={absences} vide="Aucune demande d’absence." />
                        </Bloc>
                    )}

                    {reaffectations && trouvees.includes('reaffectations') && (
                        <Bloc cle="reaffectations" resume={compte(reaffectations.length, 'demande', 'Aucune demande')}>
                            <TableauBloc colonnes={COLONNES_REAFFECTATIONS} lignes={reaffectations} vide="Aucun changement de chambre demandé." />
                        </Bloc>
                    )}

                    {maintenance && trouvees.includes('maintenance') && (
                        <Bloc cle="maintenance" resume={compte(maintenance.length, 'signalement', 'Aucun signalement')}>
                            <TableauBloc colonnes={COLONNES_MAINTENANCE} lignes={maintenance} vide="Aucun problème signalé." />
                        </Bloc>
                    )}

                    {sorties && trouvees.includes('sorties') && (
                        <Bloc
                            cle="sorties"
                            resume={`${compte(sorties.etats.length, 'état des lieux', 'Aucun état des lieux', 'états des lieux')} · ${compte(sorties.demandes.length, 'demande de sortie', 'aucune demande de sortie', 'demandes de sortie')}`}
                        >
                            <SousTitre>États des lieux</SousTitre>
                            <TableauBloc colonnes={COLONNES_ETATS_DES_LIEUX} lignes={sorties.etats} vide="Aucun état des lieux." />
                            <div className="border-t">
                                <SousTitre>Demandes de sortie</SousTitre>
                                <TableauBloc colonnes={COLONNES_SORTIES} lignes={sorties.demandes} vide="Aucune demande de sortie." />
                            </div>
                        </Bloc>
                    )}
                </Accordion>
            </section>
        </AdminLayout>
    );
}
