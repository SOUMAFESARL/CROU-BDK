<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Libellés courts dans « Rôles et permissions » : nom et infobulle seulement, les droits et leurs affectations ne changent pas. */
return new class extends Migration
{
    private const LIBELLES = [
        'activity.view' => 'Consulter le journal',
        'hebergement.absences.view' => 'Consulter les absences',
        'hebergement.absences.traiter_courte' => 'Traiter (2 semaines au plus)',
        'hebergement.absences.traiter_longue' => 'Traiter (plus de 2 semaines)',
        'hebergement.absences.delete' => 'Supprimer une absence',
        'hebergement.absences.export' => 'Exporter les absences',
        'hebergement.admissions.derogations.demande' => 'Saisir une demande',
        'hebergement.admissions.derogations.deroger' => 'Déroger',
        'hebergement.admissions.derogations.lien' => 'Envoyer un lien',
        'hebergement.admissions.documents' => 'Consulter les pièces',
        'hebergement.admissions.history' => 'Consulter l’historique',
        'hebergement.admissions.personal' => 'Consulter les infos personnelles',
        'hebergement.admissions.dossier.decision' => 'Décider',
        'hebergement.admissions.dossier.document' => 'Contrôler les pièces',
        'hebergement.discipline.configure' => 'Paramétrer les sanctions',
        'hebergement.eligibilite.generate' => 'Générer la liste provisoire',
        'hebergement.eligibilite.quotas.view' => 'Consulter les quotas',
        'hebergement.eligibilite.quotas.configure' => 'Configurer les quotas',
        'hebergement.eligibilite.regles.view' => 'Consulter les critères',
        'hebergement.eligibilite.regles.configure' => 'Configurer les critères',
        'hebergement.paiements.remboursements.view' => 'Consulter les remboursements',
        'hebergement.paiements.remboursements.traiter' => 'Traiter un remboursement',
        'hebergement.paiements.remboursements.verser' => 'Verser un remboursement',
        'hebergement.proces_verbaux.delete' => 'Supprimer des lignes',
        'hebergement.reaffectations.view' => 'Consulter les réaffectations',
        'hebergement.reaffectations.create' => 'Réaffecter ou permuter',
        'hebergement.reaffectations.traiter' => 'Traiter une demande',
        'hebergement.reaffectations.export' => 'Exporter les réaffectations',
        'hebergement.reclamations.view' => 'Consulter les réclamations',
        'hebergement.reclamations.configure' => 'Configurer les périodes',
        'hebergement.residents.attribuer' => 'Attribuer une chambre',
        'hebergement.residents.pmr' => 'Vérifier le statut PMR',
        'hebergement.resultats.view' => 'Consulter les résultats',
        'hebergement.resultats.admettre' => 'Valider une demande',
        'hebergement.resultats.publier' => 'Publier les résultats',
        'hebergement.resultats.export' => 'Exporter les résultats',
        'hebergement.vie-residentielle.suspendre' => 'Suspendre/Réactiver un compte',
        'parametrage.legal-documents.manage' => 'Gérer les documents',
        'parametrage.payment-providers.configure' => 'Configurer les API de paiement',
        'utilisateurs.personal' => 'Consulter les infos personnelles',
    ];

    public function up(): void
    {
        foreach (self::LIBELLES as $slug => $libelle) {
            DB::table('permissions')->where('slug', $slug)->update(['name' => $libelle, 'description' => $libelle, 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        // Seuls des libellés changent : rien à rétablir.
    }
};
