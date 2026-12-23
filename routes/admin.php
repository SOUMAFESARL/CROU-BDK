<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\admin\auth\AuthController;
use App\Http\Controllers\admin\Dashboard\dashboardController;
use App\Http\Controllers\admin\immobilier\parc_immobilier\ParcImmobilierController;
use App\Http\Controllers\admin\immobilier\parametrage\regimesfinancier\RegimesFinanciersController;
use App\Http\Controllers\admin\immobilier\parametrage\type_cite\TypeCiteController;
use App\Http\Controllers\admin\immobilier\parametrage\type_equipement\TypeEquipementController;
use App\Http\Controllers\admin\immobilier\equipements\EquipementController;
use App\Http\Controllers\admin\immobilier\campagnes_admission\CampagnesAdmissionController;
use App\Http\Controllers\admin\immobilier\campagnes_admission\CriteresCampagneController;
use App\Http\Controllers\admin\immobilier\parametrage\type_chambre\TypeChambreController;
use App\Http\Controllers\admin\immobilier\parametrage\type_paiement\TypePaiementController;
use App\Http\Controllers\admin\immobilier\parametrage\quotas_campagne\QuotasCampagneController;
use App\Http\Controllers\admin\immobilier\parametrage\batiments_campagne\BatimentsCampagneController;
use App\Http\Controllers\admin\immobilier\parametrage\regles_campagne\ReglesCampagnesController;
use App\Http\Controllers\admin\immobilier\parametrage\sanctions\ParametrageSanctionsController;
use App\Http\Controllers\admin\immobilier\depart_etat_des_lieux\DepartEtatDesLieuxController;
use App\Http\Controllers\admin\immobilier\depart_etat_des_lieux\DepartureSettingController;
use App\Http\Controllers\admin\immobilier\parametrage\document\documentController;
use App\Http\Controllers\admin\immobilier\vie_residentielle\VieEtudianteController;
use App\Http\Controllers\admin\immobilier\vie_residentielle\VieResidentielleController;
use App\Http\Controllers\admin\immobilier\vie_residentielle\AnnonceController;
use App\Http\Controllers\admin\immobilier\vie_residentielle\PaiementController;
use App\Http\Controllers\admin\immobilier\vie_residentielle\MaintenanceController;
use App\Http\Controllers\admin\immobilier\vie_residentielle\SanctionController;
use App\Http\Controllers\admin\immobilier\vie_residentielle\DisciplinaryReportController;
use App\Http\Controllers\admin\users\usersController;
use App\Http\Controllers\admin\parametrage\ParametrageController;
use App\Http\Controllers\admin\parametrage\CountrieController;
use App\Http\Controllers\admin\parametrage\RegionController;
use App\Http\Controllers\admin\parametrage\Villecontroller;
use App\Http\Controllers\admin\parametrage\NiveauEtudeController;
use App\Http\Controllers\admin\parametrage\DepartementController;
use App\Http\Controllers\admin\parametrage\FiliereController;
use App\Http\Controllers\admin\parametrage\TypeUtilisateurController;
use App\Http\Controllers\admin\parametrage\configurationController;
use App\Http\Controllers\admin\parametrage\RolePermissionController;
use App\Http\Controllers\admin\parametrage\ModuleController;
use App\Http\Controllers\admin\parametrage\LegalSignatoryController;
use App\Http\Controllers\admin\parametrage\LegalDocumentController;
use App\Http\Controllers\preferenceController;
use App\Http\Controllers\admin\Etudiant\etudiantController;
use App\Http\Controllers\admin\immobilier\residents_contrat\ResidentContratControler;
use App\Http\Controllers\admin\immobilier\residents_contrat\AttributionChambreController;
use App\Http\Controllers\admin\immobilier\ReportingHebergementController;
use App\Http\Controllers\admin\immobilier\reclamations\ReclamationController;
use App\Http\Controllers\admin\immobilier\resultats\ResultatController;
use App\Http\Controllers\admin\immobilier\proces_verbaux\ProcesVerbalController;
use App\Http\Controllers\MapController;
use App\Http\Controllers\admin\ActivityLogController;

// « /admin » seul redirige vers la page de choix de connexion (routes/web.php).
Route::get('/connexion',[AuthController::class,'index'])->name('login');
Route::post('/login',[AuthController::class,'login'])->name('post.login');
Route::get('/verification-2fa',[AuthController::class,'twoFactorForm'])->name('two-factor.form');
Route::post('/verification-2fa',[AuthController::class,'twoFactorVerify'])->name('two-factor.verify');
Route::get('/mot-passe-oublie',[AuthController::class,'forgot'])->name('forgot');



Route::prefix('list')->group(function () {
    Route::controller(preferenceController::class)->group(function () {
        Route::get('/city', 'getVille')->name('getCity');
        Route::get('/cite-campus', 'getCiteOfCampus')->name('cite_campus');
        Route::get('/batiment-cite', 'getBatimentOfCite')->name('batiment_cite');
        Route::get('/chambre-batiment', 'getChambreOfBatiment')->name('chambre_batiment');


    });
});

Route::middleware(['admin'])->group(function () {
    Route::get('/mon-profil', [\App\Http\Controllers\admin\users\ProfileController::class, 'show'])->name('profile.show');
    Route::put('/mon-profil/mot-de-passe', [\App\Http\Controllers\admin\users\ProfileController::class, 'updatePassword'])->middleware('throttle:6,1')->name('profile.password');
    // Photo de l'utilisateur connecté (fichier privé, servi par le contrôleur).
    Route::get('/mon-profil/photo', [\App\Http\Controllers\admin\users\ProfileController::class, 'photo'])->name('profile.photo');
    Route::post('/mon-profil/photo', [\App\Http\Controllers\admin\users\ProfileController::class, 'updatePhoto'])->middleware('throttle:20,1')->name('profile.photo.update');
    Route::delete('/mon-profil/photo', [\App\Http\Controllers\admin\users\ProfileController::class, 'destroyPhoto'])->name('profile.photo.destroy');
    // Cité affichée dans la barre du haut (utilisateur qui voit au moins deux cités).
    Route::post('/cite-active', [\App\Http\Controllers\admin\CiteActiveController::class, 'update'])->name('cite-active.update');

    Route::get('/journal-activite', [ActivityLogController::class, 'index'])->name('activity-logs.index');
    Route::get('/journal-activite/export', [ActivityLogController::class, 'export'])->name('activity-logs.export');
    Route::get('/journal-activite/impression', [ActivityLogController::class, 'print'])->name('activity-logs.print');

    Route::post('logout', [AuthController::class, 'logout'])->name('logout');


// Routes dans un groupe "admin" si vous le souhaitez


    Route::name('dashboard.')
        ->controller(dashboardController::class)
        ->group(function () {
            Route::get('/dashboard', 'index')->name('index');
            Route::get('/dashboard/hebergement', 'index')->name('hebergement');
            Route::get('/dashboard/restauration', 'restauration')->name('restauration');
            Route::get('/dashboard/bourses', 'bourses')->name('bourses');
            Route::get('/dashboard/vie-etudiante', 'vieEtudiante')->name('vie_etudiante');
            Route::get('/dashboard/finances', 'finances')->name('finances');
        });


//    Route::get('/documentation-api', function () {
//        return view('admin/documentation/doc');
//    })->name('welcome');

    Route::get('/documentation-api', [App\Http\Controllers\DocumentationController::class, 'index'])
        ->name('welcome');



//    Route::get('/gestion-hebergement', function () {
//        return view('admin.hebergement.index');
//    })->name('hebergement.index');;

//    Route::prefix('gestion-hebergement/parc-immobilier')
//        ->name('hebergement.parc-immobilier.')
//        ->controller(ParcImmobilierController::class)
//        ->group(function () {
//
//            Route::get('/', 'index')->name('index');
//            Route::get('/create', 'create')->name('create');
//            Route::post('/storeCampus', 'storeCampus')->name('storeCampus');
//            Route::post('/storeCite', 'storeCite')->name('storeCite');
//            Route::post('/storeBatiment', 'storeBatiment')->name('storeBatiment');
//            Route::post('/storeChambre', 'storeChambre')->name('storeChambre');
//
//
//            Route::put('/updateCampus', 'updateCampus')->name('updateCampus');
//            Route::put('/updateCite', 'storeCite')->name('updateCite');
//            Route::put('/updateBatiment', 'storeBatiment')->name('updateBatiment');
//
//
//            Route::delete('/destroy/{type}/{code}', 'destroy')
//                ->name('destroy')
//                ->where('type', 'campus|cite|batiment|chambre');
//
//
//            Route::get('/chambres/batiment', 'getChambresByBatiment')->name('getChambresByBatiment');
//
//            Route::put('/update-chambre', 'updateChambre')->name('updateChambre');
//
//            Route::put('/update-multiple-chambres', 'updateMultipleChambres')->name('updateMultipleChambres');
//
//            Route::get('/chambres-by-niveau', 'getChambresByNiveau')->name('getChambresByNiveau');
//
//            Route::post('/quick-create-chambre', 'quickCreateChambre')->name('quickCreateChambre');
//        });

    Route::prefix('gestion-hebergement/parc-immobilier')
        ->name('hebergement.parc-immobilier.')
        ->controller(ParcImmobilierController::class)
        ->group(function () {

            // ─────────────────────────────────────────────
            // VUE PRINCIPALE
            // ─────────────────────────────────────────────
            Route::get('/', 'index')->name('index');
            Route::get('/create', 'create')->name('create');

            // ─────────────────────────────────────────────
            // CAMPUS
            // ─────────────────────────────────────────────
            Route::get('/cites/pdf', 'citesPdf')->name('cites.pdf');
            Route::get('/cites/excel', 'citesExcel')->name('cites.excel');
            Route::get('/cites/{cite}/batiments/pdf', 'batimentsPdf')->name('batiments.pdf');
            Route::get('/cites/{cite}/batiments/excel', 'batimentsExcel')->name('batiments.excel');
            Route::get('/batiments/{batiment}/chambres/pdf', 'chambresPdf')->name('chambres.pdf');
            Route::get('/batiments/{batiment}/chambres/excel', 'chambresExcel')->name('chambres.excel');
            Route::post('/storeCampus', 'storeCampus')->name('storeCampus');
            Route::put('/updateCampus', 'updateCampus')->name('updateCampus');

            // ─────────────────────────────────────────────
            // CITÉ
            // ─────────────────────────────────────────────
            Route::post('/storeCite', 'storeCite')->name('storeCite');
            Route::put('/updateCite', 'updateCite')->name('updateCite');

            // ─────────────────────────────────────────────
            // BÂTIMENT
            // ─────────────────────────────────────────────
            Route::post('/storeBatiment', 'storeBatiment')->name('storeBatiment');
            Route::put('/updateBatiment', 'updateBatiment')->name('updateBatiment');

            // ─────────────────────────────────────────────
            // CHAMBRE
            // ─────────────────────────────────────────────
            Route::post('/storeChambre', 'storeChambre')->name('storeChambre');
            Route::put('/update-chambre', 'updateChambre')->name('updateChambre');
            Route::put('/massCreateChambres', 'massCreateChambres')->name('massCreateChambres');
            Route::put('/update-multiple-chambres', 'updateMultipleChambres')->name('updateMultipleChambres');
            Route::post('/quick-create-chambre', 'quickCreateChambre')->name('quickCreateChambre');
            Route::post('/quick-create-all-chambre', 'quickCreateAllChambre')->name('quickCreateAllChambre');

            // ─────────────────────────────────────────────
            // SUPPRESSION
            // ─────────────────────────────────────────────
            Route::delete('/destroy/{type}/{code}', 'destroy')
                ->name('destroy')
                ->where('type', 'campus|cite|batiment|chambre');
            // Bâtiments cochés d'une cité, chambres cochées d'un bâtiment.
            Route::delete('/cites/{cite}/batiments', 'destroyBatiments')->name('destroyBatiments');
            Route::delete('/batiments/{batiment}/chambres', 'destroyChambres')->name('destroyChambres');
            Route::post('/toggle-status/{type}/{code}', 'toggleStatus')
                ->name('toggle-status')
                ->where('type', 'cite|batiment|chambre');

            // ─────────────────────────────────────────────
            // AJAX — Données pour les formulaires
            // ─────────────────────────────────────────────
            Route::get('/chambres/batiment', 'getChambresByBatiment')->name('getChambresByBatiment');
            Route::get('/chambres-by-niveau', 'getChambresByNiveau')->name('getChambresByNiveau');

            // ─────────────────────────────────────────────
            // NOUVELLES ROUTES — Types d'occupation autorisés
            // ─────────────────────────────────────────────

            // Retourne les types d'occupation autorisés pour les bâtiments d'une cité
            // GET /gestion-hebergement/parc-immobilier/ajax/allowed-batiment-types?cite_code=XXX
            Route::get('/ajax/allowed-batiment-types', 'getAllowedBatimentTypes')
                ->name('getAllowedBatimentTypes');

            // Retourne les types d'occupation autorisés pour les chambres d'un bâtiment
            // GET /gestion-hebergement/parc-immobilier/ajax/allowed-chambre-types?batiment_code=XXX
            Route::get('/ajax/allowed-chambre-types', 'getAllowedChambreTypes')
                ->name('getAllowedChambreTypes');
        });

    Route::prefix('gestion-hebergement/equipements/affectations')->name('hebergement.equipements.affectations.')
        ->controller(\App\Http\Controllers\admin\immobilier\equipements\EquipmentAllocationController::class)->group(function () {
            Route::get('/', 'index')->middleware('permission:hebergement.equipements.view')->name('index');
            Route::get('/pdf', 'pdf')->middleware('permission:hebergement.equipements.view')->name('pdf');
            Route::get('/excel', 'excel')->middleware('permission:hebergement.equipements.view')->name('excel');
            Route::post('/', 'store')->middleware('permission:hebergement.equipements.update')->name('store');
            Route::patch('/{affectation}', 'update')->middleware('permission:hebergement.equipements.update')->name('update');
            Route::post('/{affectation}/retour', 'retour')->middleware('permission:hebergement.equipements.update')->name('retour');
        });

        Route::prefix('gestion-hebergement/equipements')
        ->name('hebergement.equipements.')
        ->controller(EquipementController::class)
        ->group(function () {

            Route::get('/', 'index')->name('index');
            Route::get('/pdf', 'pdf')->name('pdf');
            Route::get('/excel', 'excel')->name('excel');
            Route::post('/store', 'store')->name('store');
            Route::put('/update', 'update')->name('update');
            Route::post('/store-mouvement', 'storeMouvement')->name('store_mouvement');
            Route::get('/{materiel}/mouvement', 'mouvements')->name('mouvements');
            Route::delete('/{materiel}/delete', 'destroy')->name('destroy');

        });


    Route::prefix('gestion-hebergement/campagnes_admissions')
        ->name('hebergement.campagnes_admission.')
        ->controller(CampagnesAdmissionController::class)
        ->group(function () {

            Route::get('/liste/{etat?}', 'liste')->name('admission');
            Route::get('/commission/pv/{pv}/pdf', 'pdfPvCommission')->whereNumber('pv')->name('commission_pv_pdf');
            Route::post('/demandes/{demande}/decision-liste', 'deciderDansListe')->name('decision_liste');
            Route::get('/liste-provisoire/{volet}/{format}', 'exportListeProvisoire')
                ->whereIn('volet', ['admission', 'readmission'])->whereIn('format', ['excel', 'pdf'])
                ->name('liste_provisoire_export');
            // « Tout valider » : partage de la liste provisoire entre les demandes validées (places libres) et la file d'attente.
            Route::post('/liste-provisoire/{volet}/valider', 'validerListeProvisoire')
                ->whereIn('volet', ['admission'])
                ->name('liste_provisoire_valider');
            // Téléchargement d'une liste définitive (demandes validées ou file d'attente approuvées ; les deux volets, ou un type de demande).
            Route::get('/liste-definitive/{liste}/{volet}/{format}', 'exportListeDefinitive')
                ->whereIn('liste', ['validees', 'attente'])->whereIn('volet', ['toutes', 'admission', 'readmission'])->whereIn('format', ['excel', 'pdf'])
                ->name('liste_definitive_export');
            // Publication des listes définitives (demandes validées et file d'attente ; les deux volets, ou un type de demande) : elles peuvent alors être téléchargées.
            Route::post('/liste-definitive/{volet}/publier', 'publierListeDefinitive')
                ->whereIn('volet', ['toutes', 'admission', 'readmission'])
                ->name('liste_definitive_publier');
            // Mise en attente par la commission d'une demande d'une liste provisoire (elle passe dans la décision de la commission).
            Route::post('/demandes/{demande}/attente', 'mettreEnAttente')->name('mettre_en_attente');
            // Approbation en commission des demandes validées et de la file d'attente (les deux volets, ou un type de demande) : elles passent dans les listes définitives.
            Route::post('/liste-validee/{volet}/approuver', 'approuverListeValidee')
                ->whereIn('volet', ['toutes', 'admission', 'readmission'])
                ->name('liste_validee_approuver');
            Route::get('/campagnes/nouvelle', 'createCampagne')->name('create_campagne');
            Route::get('/campagnes/{etat?}', 'campagnes')->name('campagnes');
            Route::post('/campagnes', 'storeCampagne')->name('post_campagnes');
            Route::get('/campagnes/{id}/modifier', 'editCampagne')->name('edit_campagne');
            Route::put('/campagnes/{id}', 'updateCampagne')->name('update_campagne');
            Route::delete('/campagnes/{id}', 'destroyCampagne')->name('destroy_campagne');
            // Affiche ou masque le lien « Faire une demande d'hébergement » de la page de connexion, sans changer les dates.
            Route::patch('/campagnes/{id}/lien-demande', 'lienDemandeCampagne')->name('lien_demande_campagne');
            // Suspension d'une campagne (motif, date de clôture avancée au plus tard à aujourd'hui) et reprise : le lien de la page de connexion est désactivé pendant la suspension.
            Route::patch('/campagnes/{id}/suspendre', 'suspendreCampagne')->name('suspendre_campagne');
            Route::patch('/campagnes/{id}/reprendre', 'reprendreCampagne')->name('reprendre_campagne');
            // Clôture : fin des séjours de la campagne (libération des chambres), motif obligatoire.
            Route::patch('/campagnes/{id}/cloturer', 'cloturerCampagne')->name('cloturer_campagne');
            Route::get('/validateDocument/{documentId}/{statut}/{message?}', 'valideDocument')->name('validate_document');
            Route::put('/etudiants/{etudiant}', 'updateEtudiant')->name('update_etudiant');
            // Fiche de demande (PDF), la même que celle proposée à l'étudiant.
            Route::get('/demandes/{demande}/fiche', 'ficheDemande')->name('fiche_demande');
            // Demande par dérogation (étudiant sans demande, dépôts clos) : saisie par l'agent ou lien envoyé à l'étudiant.
            Route::controller(\App\Http\Controllers\admin\immobilier\campagnes_admission\DemandeDerogationController::class)
                ->prefix('/demandes-derogation')->name('demandes_derogation.')->group(function () {
                    Route::get('/etudiants', 'etudiants')->name('etudiants');
                    Route::post('/preparer', 'preparer')->name('preparer');
                    Route::get('/saisie/{cle}', 'create')->whereUuid('cle')->name('create');
                    Route::post('/saisie/{cle}', 'store')->whereUuid('cle')->name('store');
                    Route::post('/liens', 'storeLien')->name('liens.store');
                    Route::delete('/liens/{lien}', 'destroyLien')->name('liens.destroy');
                });
            Route::get('/{id}',  'show')->name('show');
            Route::post('/traiter-demande/{id}',  'submitTraitement')->name('submit-traitement');
            Route::post('/refus-automatiques/eligibles', 'leverRefusAutomatiques')->name('lever_refus_automatiques');
            Route::post('/derogations/etudiant/{student}', [\App\Http\Controllers\admin\immobilier\campagnes_admission\AdmissionDerogationController::class, 'store'])->name('derogations.store');
            Route::post('/derogations/{derogation}/decision', [\App\Http\Controllers\admin\immobilier\campagnes_admission\AdmissionDerogationController::class, 'decide'])->name('derogations.decide');

        });



    // Procès-verbaux de délibération importés depuis Excel (docs/notes/proces-verbaux.md).
    Route::prefix('gestion-hebergement/proces-verbaux')
        ->name('hebergement.proces_verbaux.')
        ->controller(ProcesVerbalController::class)
        ->group(function () {
            Route::get('/', 'index')->name('index');
            Route::get('/modele', 'modele')->name('modele');
            Route::get('/export/{format}', 'export')->whereIn('format', ['excel', 'pdf'])->name('export');
            Route::post('/import', 'import')->name('import');
            // Historique : retrait d'une liste importée et de toutes ses lignes.
            Route::delete('/imports/{import}', 'destroyImport')->name('destroy_import');
            Route::delete('/{procesVerbal}', 'destroy')->name('destroy');
        });

    // Résultats d'admission publiés, par statut, et visibilité de la page publique (docs/notes/resultats-admission.md).
    Route::prefix('gestion-hebergement/resultats')
        ->name('hebergement.resultats.')
        ->controller(ResultatController::class)
        ->group(function () {
            Route::get('/', 'index')->name('index');
            Route::put('/visibilite', 'visibilite')->name('visibilite');
            Route::post('/{resultat}/admettre', 'admettre')->name('admettre');
            Route::get('/export/{statut}/{format}', 'export')
                ->whereIn('statut', ['validees', 'attente', 'non_recevables'])->whereIn('format', ['excel', 'pdf'])
                ->name('export');
        });

    // Réclamations des étudiants sur leur demande : liste par statut, traitement, configuration des périodes.
    Route::prefix('gestion-hebergement/reclamations')
        ->name('hebergement.reclamations.')
        ->controller(ReclamationController::class)
        ->group(function () {
            Route::get('/', 'index')->name('index');
            Route::get('/liste', 'liste')->name('liste');
            Route::get('/configuration', 'configuration')->name('configuration');
            Route::post('/configuration/periodes', 'storePeriode')->name('periodes.store');
            Route::put('/configuration/periodes/{periode}', 'updatePeriode')->name('periodes.update');
            Route::delete('/configuration/periodes/{periode}', 'destroyPeriode')->name('periodes.destroy');
            Route::put('/{reclamation}/traitement', 'traiter')->name('traiter');
        });

    // Actions sur un jeu de critères d'une campagne (paramétrage général, admission, réadmission) : définis dans la page « Critères de la campagne ».
    Route::prefix('gestion-hebergement/campagnes/{campagne}/criteres/{volet}')
        ->name('hebergement.eligibilite.criteres.')
        ->controller(CriteresCampagneController::class)
        ->whereIn('volet', ['general', 'admission', 'readmission'])
        ->group(function () {
            Route::put('/', 'update')->name('update');
            Route::post('/appliquer', 'appliquer')->name('appliquer');
            Route::delete('/brouillon', 'abandonner')->name('abandonner');
        });

    Route::prefix('gestion-hebergement/depart-etat-des-lieux')
        ->name('hebergement.depart_etat_des_lieux.')
        ->controller(DepartEtatDesLieuxController::class)
        ->group(function () {

            Route::get('/', 'depart')->name('depart');
            Route::post('/demande-sortie', 'storeDepartureRequest')->name('store_departure_request');
            Route::put('/demande-sortie/{id}/decision', 'decide')->name('departure_request.decision');
            Route::post('/decompte/{id}/restitution-caution', 'restituerCaution')->name('settlement.refund');
            Route::get('/demande-sortie/{id}/decompte.pdf', 'settlementPdf')->name('settlement.pdf');
            Route::get('/etat-des-lieux', 'etatDesLieux')->name('etatDesLieux');
            Route::post('/etat-des-lieux', 'storeEdl')->name('store_edl');
            Route::put('/etat-des-lieux/entree/{id}', 'updateEdl')->name('update_eld');
            Route::get('/etat-des-lieux/{id}/pdf', 'edlPdf')->name('edl.pdf');


        });

    // Réaffectations dans une nouvelle chambre et permutations entre résidents (docs/notes/reaffectations.md).
    Route::prefix('gestion-hebergement/reaffectations')
        ->name('hebergement.reaffectations.')
        ->controller(\App\Http\Controllers\admin\immobilier\reaffectations\ReaffectationController::class)
        ->group(function () {
            Route::get('/', 'index')->name('index');
            Route::get('/export', 'export')->name('export');
            Route::post('/', 'store')->name('store');
            Route::get('/{reaffectation}/comparaison', 'comparaison')->name('comparaison');
            Route::put('/{reaffectation}/traitement', 'traiter')->name('traiter');
        });

    // Demandes d'autorisation d'absence hors de Bondoukou des résidents (docs/notes/absences-etudiants.md).
    Route::prefix('gestion-hebergement/absences')
        ->name('hebergement.absences.')
        ->controller(\App\Http\Controllers\admin\immobilier\absences\AbsenceController::class)
        ->group(function () {
            Route::get('/', 'index')->name('index');
            Route::get('/export', 'export')->name('export');
            Route::get('/{absence}/fiche', 'fiche')->name('fiche');
            Route::put('/{absence}/traitement', 'traiter')->name('traiter');
            Route::delete('/{absence}', 'destroy')->name('destroy');
        });

    Route::prefix('gestion-hebergement/depart-etat-des-lieux/parametres')
        ->name('hebergement.depart_etat_des_lieux.settings.')
        ->controller(DepartureSettingController::class)
        ->group(function () {
            Route::get('/', 'edit')->name('edit');
            Route::put('/', 'update')->name('update');
            // Motifs de clôture proposés dans « Libérer chambre ».
            Route::post('/motifs', 'storeMotif')->name('motifs.store');
            Route::put('/motifs/{motif}', 'updateMotif')->name('motifs.update');
            Route::delete('/motifs/{motif}', 'destroyMotif')->name('motifs.destroy');
        });

    Route::prefix('gestion-hebergement/vie-residentielle')
        ->name('hebergement.vie_residentielle.')
        ->controller(VieResidentielleController::class)
        ->group(function () {

            Route::get('/', 'index')->name('index');
        });

    // Vie étudiante : recherche d'un étudiant et son dossier complet depuis sa première demande (docs/notes/vie-etudiante.md).
    Route::prefix('gestion-hebergement/vie-residentielle/vie-etudiante')
        ->name('hebergement.vie_residentielle.etudiants.')
        ->controller(VieEtudianteController::class)
        ->group(function () {
            Route::get('/', 'index')->name('index');
            // Avant `/{etudiant}/pdf`, qui prendrait « export » pour un étudiant.
            Route::get('/export/{format}', 'export')->whereIn('format', ['excel', 'pdf'])->name('export');
            Route::get('/{etudiant}', 'show')->name('show');
            Route::get('/{etudiant}/pdf', 'pdf')->name('pdf');
            // Suspension ou réactivation du compte de connexion de l'étudiant.
            Route::patch('/{etudiant}/compte', 'compte')->middleware('throttle:30,1')->name('compte');
        });

    Route::prefix('gestion-hebergement/vie-residentielle/annonce')
        ->name('hebergement.annonce.')
        ->controller(AnnonceController::class)
        ->group(function () {


            Route::get('/', 'index')->name('index');
            Route::post('/store', 'store')->name('store');
            Route::get('{id}',  'show')->name('show');
            Route::get('{id}/edit',  'edit')->name('edit');
            Route::get('{id}/piece-jointe/{index}', 'pieceJointe')->whereNumber('index')->name('piece-jointe');
            // PUT : l'écran envoie la modification avec `_method=PUT` (l'ancienne route GET la rendait impossible).
            Route::put('{id}', 'update')->name('update');
            Route::post('{id}/publish', 'publish')->name('publish');
            Route::delete('{id}','destroy')->name('destroy');



        });

    Route::prefix('gestion-hebergement/vie-residentielle/sanctions')
        ->name('hebergement.vie_residentielle.sanctions.')
        ->controller(SanctionController::class)
        ->group(function () {
            Route::get('/', 'index')->name('index');
            Route::post('/', 'store')->name('store');
            Route::patch('/{sanction}/statut', 'changeStatus')->name('status');
        });

    Route::prefix('gestion-hebergement/vie-residentielle/incidents-disciplinaires')
        ->name('hebergement.vie_residentielle.incidents.')
        ->controller(DisciplinaryReportController::class)
        ->group(function () {
            Route::get('/', 'index')->name('index');
            Route::post('/', 'store')->name('store');
            Route::patch('/{report}/transition', 'transition')->name('transition');
        });

    // Paiements › « Remboursement de caution » : de l'état des lieux de sortie au versement (docs/notes/remboursement-caution.md).
    Route::prefix('gestion-hebergement/paiements/remboursements-caution')
        ->name('hebergement.paiements.remboursements.')
        ->controller(\App\Http\Controllers\admin\immobilier\vie_residentielle\RemboursementCautionController::class)
        ->group(function () {
            Route::get('/', 'index')->name('index');
            Route::get('/export/{format}', 'export')->whereIn('format', ['excel', 'pdf'])->name('export');
            Route::post('/{id}/valider', 'valider')->name('valider');
            Route::post('/{id}/rejeter', 'rejeter')->name('rejeter');
            Route::post('/{id}/versement', 'verser')->name('verser');
            Route::get('/{id}/recu', 'recu')->name('recu');
        });

    Route::prefix('gestion-hebergement/paiements')
        ->name('hebergement.paiements.')
        ->controller(PaiementController::class)
        ->group(function () {

         Route::get('/rapport-financier', 'rapportFinancier')->name('rapport_financier');
            Route::get('/', 'index')->name('index');

            Route::post('/',  'store')->name('store');
            Route::post('/{id}/valider',  'valider')->name('valider');
            Route::post('/{id}/annuler',  'annuler')->name('annuler');
            Route::post('relance',  'envoyerRelances')->name('relances.envoyer');
            Route::get('/export',  'export')->name('export');
            Route::get('/recherche-residents', 'rechercheResidents')->name('recherche');
            // Loyers impayés par résident (clic sur l'indicateur « Impayés »).
            Route::get('/impayes', 'impayes')->name('impayes');
            // « Nouveau paiement » : n° de quittance encore libre ?
            Route::get('/verifier-quittance', 'verifierQuittance')->name('quittance');
            Route::get('/detail/{id}',  'show')->name('show');
            // Reçu PDF d'un paiement (document dédié, une page A4).
            Route::get('/recu/{id}', 'recu')->name('recu');
            // Onglet « Calendrier des loyers » : 10 mois de loyer de la campagne et leur échéance.
            Route::put('/calendrier/{campagne}', 'enregistrerCalendrier')->name('calendrier.update');



        });

    Route::prefix('gestion-hebergement/maintenance')
        ->name('hebergement.maintenance.')
        ->controller(MaintenanceController::class)
        ->group(function () {

            Route::get('/', 'index')->name('index');
            Route::get('/{id}', 'show')->name('show');
            Route::post('/', 'store')->name('store_ot');

            Route::get('/{id}/edit', 'edit')->name('edit');
            Route::post('/intervention',  'storeIntervention')->name('intervention.store');
            Route::post('/{id}/statut','changerStatut')->name('statut');
            Route::post('/{id}/annuler', 'annuler')->name('annuler');
            Route::post('/satisfaction',  'storeSatisfaction')->name('satisfaction');
            Route::post('/{id}/assigner',  'assigner')->name('assigner');
            Route::put('/{id}/update',  'update')->name('update');



            Route::post('/store-maintenancier', 'storeMaintenancier')->name('store_maintenancier');

        });



    Route::prefix('gestion-hebergement/residents_contrat')
        ->name('hebergement.residents_contrat.')
        ->controller(ResidentContratControler::class)
        ->group(function () {

            Route::get('/liste/{etat?}', 'liste')->name('admission');
            Route::get('/commission/pv/{pv}/pdf', [CampagnesAdmissionController::class, 'pdfPvCommission'])
                ->whereNumber('pv')->name('commission_pv_pdf');
            Route::put('/etudiants/{etudiant}', 'updateEtudiant')->name('update_etudiant');

            // Attribution d'une chambre à un étudiant admis à loger.
            Route::controller(AttributionChambreController::class)->prefix('attribution/{campagneId}')->group(function () {
                Route::get('/', 'allocateForm')->name('attribution');
                Route::post('/', 'allocate')->name('attribution.store');
                Route::post('/pmr', 'confirmerPmr')
                    ->middleware(['admin', \Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class])->name('attribution.pmr');
            });

        });



    // Accueil du module : modules du sous-menu « Gestion Hébergement » (config/admin_menu.php), filtrés par droits.
    Route::get('/gestion-hebergement', function (\Illuminate\Http\Request $request) {
        return \Inertia\Inertia::render('Admin/Hebergement/Index', [
            'modules' => app(\App\Services\AdminMenu::class)->childrenOf($request->user('admin'), 'admin.hebergement.index', $request),
        ]);
    })->name('hebergement.index');

    Route::get('/gestion-hebergement/reporting', [ReportingHebergementController::class, 'index'])
        ->name('hebergement.reporting.index');
    // Exports de l'onglet « Chambres » du parc immobilier (déclarés avant `{module}`).
    Route::get('/gestion-hebergement/reporting/equipements/export/{format}', [ReportingHebergementController::class, 'exporterEquipements'])
        ->whereIn('format', ['excel', 'pdf'])->name('hebergement.reporting.equipements.export');
    Route::get('/gestion-hebergement/reporting/parc-immobilier/chambres/excel', [ReportingHebergementController::class, 'chambresExcel'])
        ->name('hebergement.reporting.chambres.excel');
    Route::get('/gestion-hebergement/reporting/parc-immobilier/chambres/pdf', [ReportingHebergementController::class, 'chambresPdf'])
        ->name('hebergement.reporting.chambres.pdf');
    Route::get('/gestion-hebergement/reporting/campagnes/demandes/excel', [ReportingHebergementController::class, 'demandesExcel'])
        ->name('hebergement.reporting.demandes.excel');
    Route::get('/gestion-hebergement/reporting/campagnes/demandes/pdf', [ReportingHebergementController::class, 'demandesPdf'])
        ->name('hebergement.reporting.demandes.pdf');
    Route::get('/gestion-hebergement/reporting/residents/liste/excel', [ReportingHebergementController::class, 'residentsExcel'])
        ->name('hebergement.reporting.residents.excel');
    Route::get('/gestion-hebergement/reporting/residents/liste/pdf', [ReportingHebergementController::class, 'residentsPdf'])
        ->name('hebergement.reporting.residents.pdf');
    Route::get('/gestion-hebergement/reporting/finances/paiements/excel', [ReportingHebergementController::class, 'paiementsExcel'])
        ->name('hebergement.reporting.paiements.excel');
    Route::get('/gestion-hebergement/reporting/finances/paiements/pdf', [ReportingHebergementController::class, 'paiementsPdf'])
        ->name('hebergement.reporting.paiements.pdf');
    Route::get('/gestion-hebergement/reporting/finances/remboursements/excel', [ReportingHebergementController::class, 'remboursementsExcel'])
        ->name('hebergement.reporting.remboursements.excel');
    Route::get('/gestion-hebergement/reporting/finances/remboursements/pdf', [ReportingHebergementController::class, 'remboursementsPdf'])
        ->name('hebergement.reporting.remboursements.pdf');
    Route::get('/gestion-hebergement/reporting/vie-cite/{onglet}/{format}', [ReportingHebergementController::class, 'exporterVieCite'])
        ->whereIn('onglet', ['maintenance', 'departs', 'etats-lieux', 'discipline'])->whereIn('format', ['excel', 'pdf'])
        ->name('hebergement.reporting.vie-cite.export');
    Route::get('/gestion-hebergement/reporting/{module}', [ReportingHebergementController::class, 'index'])
        ->name('hebergement.reporting.module');

    Route::prefix('gestion-hebergement/parametrage-herb')
        ->name('hebergement.parametrage-herb.')
        ->group(function () {

            // Accueil du paramétrage : rubriques et modules accessibles (App\Services\ParametrageHebergement).
            Route::get('/', function (\Illuminate\Http\Request $request) {
                return \Inertia\Inertia::render('Admin/Hebergement/Parametrage/Index', [
                    'sections' => app(\App\Services\ParametrageHebergement::class)->accueil($request->user('admin')),
                ]);
            })->name('index');

            // ROUTE TYPE CITE
            Route::prefix('type-cite')->name('type-cite.')
                ->controller(TypeCiteController::class)
                ->group(function () {
                    Route::get('/', 'index')->name('index');
                    Route::get('/create', 'create')->name('create');
                    Route::post('/', 'store')->name('store');
                    Route::get('/{id}/edit', 'edit')->name('edit');
                    Route::put('/{id}', 'update')->name('update');
                    Route::delete('/{id}', 'destroy')->name('destroy');
                    Route::patch('/{id}/toggle-status', 'toggleStatus')->name('toggle-status');
                });
            // ROUTE TYPE EQUIPEMENT
            Route::prefix('type-equipement')->name('type-equipement.')
                ->controller(TypeEquipementController::class)
                ->group(function () {
                    Route::get('/', 'index')->name('index');
                    Route::get('/create', 'create')->name('create');
                    Route::post('/', 'store')->name('store');
                    Route::get('/{id}/edit', 'edit')->name('edit');
                    Route::put('/{id}', 'update')->name('update');
                    Route::delete('/{id}', 'destroy')->name('destroy');
                    Route::patch('/{id}/toggle-status', 'toggleStatus')->name('toggle-status');
                });
            // ROUTE TYPE CHAMBRE
            Route::prefix('type-chambre')->name('type-chambre.')
                ->controller(TypeChambreController::class)
                ->group(function () {
                    Route::get('/', 'index')->name('index');
                    // Équipements de base proposés dans le formulaire (onglet « Équipements de base »).
                    Route::post('/equipements-base', 'storeEquipement')->name('equipements.store');
                    Route::put('/equipements-base/{equipement}', 'updateEquipement')->name('equipements.update');
                    Route::delete('/equipements-base/{equipement}', 'destroyEquipement')->name('equipements.destroy');
                    // Catégories des équipements de base (facultatives).
                    Route::post('/categories-equipements', 'storeCategorie')->name('categories.store');
                    Route::put('/categories-equipements/{categorie}', 'updateCategorie')->name('categories.update');
                    Route::delete('/categories-equipements/{categorie}', 'destroyCategorie')->name('categories.destroy');
                    Route::get('/create', 'create')->name('create');
                    Route::post('/', 'store')->name('store');
                    Route::get('/{id}/edit', 'edit')->name('edit');
                    Route::put('/{id}', 'update')->name('update');
                    Route::delete('/{id}', 'destroy')->name('destroy');
                    Route::patch('/{id}/toggle-status', 'toggleStatus')->name('toggle-status');
                });
            // ROUTE TYPE PAIEMENT (types proposés dans « Nouveau paiement »)
            Route::prefix('type-paiement')->name('type-paiement.')
                ->controller(TypePaiementController::class)
                ->group(function () {
                    Route::get('/', 'index')->name('index');
                    Route::post('/', 'store')->name('store');
                    Route::put('/{id}', 'update')->name('update');
                    Route::delete('/{id}', 'destroy')->name('destroy');
                });


            Route::prefix('quotas-campagne')->name('quotas-campagne.')
                ->controller(QuotasCampagneController::class)
                ->group(function () {
                    Route::get('/', 'index')->name('index');

                });


            Route::prefix('document')->name('document.')
                ->controller(documentController::class)
                ->group(function () {
                    Route::get('/', 'index')->name('index');
                    Route::post('/store', 'store')->name('store');
                    Route::put('/update/{document}', 'update')->name('update');

                });

            Route::prefix('batiments-campagne')->name('batiments-campagne.')
                ->controller(BatimentsCampagneController::class)
                ->group(function () {
                    Route::get('/', 'index')->name('index');

                });

            // Paramétrage des sanctions : note de conduite initiale et types de sanction (points retirés, effet).
            Route::prefix('sanctions')->name('sanctions.')
                ->controller(ParametrageSanctionsController::class)
                ->group(function () {
                    Route::get('/', 'index')->name('index');
                    Route::put('/note-conduite', 'noteConduite')->name('note');
                    Route::post('/types', 'store')->name('store');
                    Route::put('/types/{type}', 'update')->name('update');
                    Route::delete('/types/{type}', 'destroy')->name('destroy');
                });

            // Critères d'une campagne : une seule page, un niveau par volet ouvert (admission, réadmission).
            Route::get('criteres-campagne', [ReglesCampagnesController::class, 'index'])->name('criteres-campagne.index');

        });


    Route::prefix('utilisateur')->name('users.')->controller(usersController::class)->group(function () {
        Route::get('/liste',           'index')  ->name('index');
        Route::get('/export',          'export') ->name('export');
        Route::get('/create',          'create') ->name('create');
        Route::post('/store',          'store')  ->name('store');
        Route::get('/{id_user}',       'show')   ->name('show');
        Route::get('/edit/{id_user}',  'edit')   ->name('edit');
        Route::put('/update/{id_user}','update') ->name('update');
        Route::put('/status/{id_user}', 'status')->name('status');
        Route::put('/status/{id_user}', 'status')->name('status');
        Route::delete('/delete/{id_user}', 'destroy')->name('delete');
    });


//    Route::prefix('utilisateur')->name('users.')->controller(usersController::class)->group(function () {
//        Route::get('/liste', 'index')->name('index');
//        Route::get('/create', 'create')->name('create');
//        Route::get('/edit/{id_user}', 'edit')->name('edit');
//        Route::post('/store', 'store')->name('store');
//        Route::put('/update/{id_user}', 'update')->name('update');
//        Route::delete('/delete/{id_user}', 'destroy')->name('delete');
//    });


    Route::prefix('parametrage')->name('parametrage.')
        ->group(function () {

            Route::controller(ParametrageController::class)->group(function () {
                Route::get('/', 'index')->name('index');
            });


            Route::controller(\App\Http\Controllers\admin\parametrage\AdmissionSmsController::class)
                ->prefix('configuration-messages')->name('configuration-messages.')->group(function () {
                    Route::get('/', 'index')->name('index');
                    Route::put('/', 'update')->name('update');
                });

            Route::prefix('legal-documents')->name('legal-documents.')->controller(LegalDocumentController::class)->middleware('permission:parametrage.legal-documents.manage')->group(function () {
                Route::get('/', 'index')->name('index');
                Route::get('/create', 'create')->name('create');
                Route::post('/', 'store')->name('store');
                Route::get('/{document}/edit', 'edit')->name('edit');
                Route::put('/{document}', 'update')->name('update');
                Route::post('/{document}/publish', 'publish')->name('publish');
                Route::delete('/{document}', 'destroy')->name('destroy');
                Route::get('/{document}/preview', 'preview')->name('preview');
                Route::get('/{document}/pdf', 'pdf')->name('pdf');
                Route::get('/{document}/versions/{version}/pdf', 'versionPdf')->name('versions.pdf');
            });

            Route::prefix('api-paiement')->name('payment-providers.')->controller(\App\Http\Controllers\admin\parametrage\PaymentProviderController::class)->middleware('permission:parametrage.payment-providers.configure')->group(function () {
                Route::get('/', 'index')->name('index');
                Route::put('/{provider}', 'update')->name('update');
            });

            Route::prefix('roles-permissions')->name('roles-permissions.')->controller(RolePermissionController::class)->group(function () {
                Route::get('/', 'index')->name('index');
                Route::post('/roles', 'storeRole')->name('roles.store');
                Route::put('/roles/{role}', 'updateRole')->name('roles.update');
                Route::delete('/roles/{role}', 'destroyRole')->name('roles.destroy');
                Route::put('/utilisateurs/{user}/role', 'assignRole')->name('users.assign-role');
            });

            Route::prefix('modules')->name('modules.')->controller(ModuleController::class)->group(function () {
                Route::get('/', 'index')->name('index');
                Route::post('/', 'store')->name('store');
                Route::put('/{module}', 'update')->name('update');
                Route::patch('/{module}/toggle', 'toggle')->name('toggle');
                Route::delete('/{module}', 'destroy')->name('destroy');
            });

            Route::prefix('countrie')->name('countrie.')->controller(CountrieController::class)->group(function () {
                Route::get('/', 'index')->name('index');
                Route::post('/store', 'store')->name('store');
                Route::put('/update/{id}', 'update')->name('update');
                Route::delete('/delete/{id}', 'delete')->name('delete');
            });

            Route::prefix('region')->name('region.')->controller(RegionController::class)->group(function () {
                Route::get('/', 'index')->name('index');
                Route::post('/store', 'store')->name('store');
                Route::put('/update/{id}', 'update')->name('update');
                Route::delete('/delete/{id}', 'delete')->name('delete');
            });

            Route::prefix('ville')->name('ville.')->controller(Villecontroller::class)->group(function () {
                Route::get('/', 'index')->name('index');
                Route::post('/store', 'store')->name('store');
                Route::put('/update/{id}', 'update')->name('update');
                Route::delete('/delete/{id}', 'delete')->name('delete');
            });

            Route::prefix('niveau-etude')->name('niveau-etude.')->controller(NiveauEtudeController::class)->group(function () {
                Route::get('/', 'index')->name('index');
                Route::post('/store', 'store')->name('store');
                Route::put('/update/{id}', 'update')->name('update');
                Route::post('/deplacer/{id}', 'deplacer')->name('deplacer');
                Route::delete('/delete/{id}', 'delete')->name('delete');
            });
            Route::prefix('departement')->name('departement.')->controller(DepartementController::class)->group(function () {
                Route::get('/', 'index')->name('index');
                Route::post('/store', 'store')->name('store');
                Route::get('/modele', 'modele')->name('modele');
                Route::post('/import', 'import')->name('import');
                Route::put('/update/{id}', 'update')->name('update');
                Route::delete('/delete/{id}', 'delete')->name('delete');
            });

            Route::prefix('filiere')->name('filiere.')->controller(FiliereController::class)->group(function () {
                Route::get('/', 'index')->name('index');
                Route::post('/store', 'store')->name('store');
                Route::get('/modele', 'modele')->name('modele');
                Route::post('/import', 'import')->name('import');
                Route::put('/update/{id}', 'update')->name('update');
                Route::delete('/delete/{id}', 'delete')->name('delete');
            });

            Route::prefix('type-utilisateur')->name('type-utilisateur.')->controller(TypeUtilisateurController::class)->group(function () {
                Route::get('/', 'index')->name('index');
                Route::post('/store', 'store')->name('store');
                Route::put('/update/{id}', 'update')->name('update');
                Route::delete('/delete/{id}', 'delete')->name('delete');
            });

            Route::controller(configurationController::class)->name('configuration.')->prefix('configuration')->group(function () {
                Route::get('/{menus?}', 'index')->name('index');
                Route::put('/update/{menus?}', 'update')->name('update');

            });

        });


    Route::get('/etudiant/{etudiant}/contrat', [\App\Http\Controllers\admin\Etudiant\StudentContractController::class, '__invoke'])
        ->name('etudiant.contrat');

    Route::prefix('etudiant')
        ->name('etudiant.')
        ->controller(etudiantController::class)
        ->group(function () {

            Route::get('/', 'index')->name('index');

            Route::get('/nouvelle-demande', 'nouvelleDemande')->name('nouvelle_demande');
            Route::get('/admission-directe', 'admissionDirecte')->name('admission_directe');
            Route::post('/admission-directe', 'storeAdmissionDirecte')->name('admission_directe.store');
            Route::get('/admission-directe/modele', 'downloadAdmissionImportTemplate')->name('admission_directe.template');
            Route::post('/admission-directe/import', 'importAdmissionDirecte')->name('admission_directe.import');


        });


    // Routes pour la carte interactive
    Route::controller(MapController::class)->group(function () {
        Route::get('map',  'index')->name('map');
        Route::get('map/api/campuses', 'getCampuses')->name('map.api.campuses');
        Route::get('map/api/cites',  'getCites')->name('map.api.cites');
        Route::get('map/api/batiments', 'getBatiments')->name('map.api.batiments');
        Route::get('map/api/stats', 'getStats')->name('map.api.stats');
        Route::get('map/api/nearby', 'searchNearby')->name('map.api.nearby');
        Route::get('map/api/export', 'exportData')->name('map.api.export');
    });

});

// Validation refusée pour une demande d'une liste provisoire clôturée (liste des demandes validées approuvée en commission).
Route::post('/dossiers/{demande}/transition', [\App\Http\Controllers\DossierWorkflowController::class,'admin'])
    ->middleware(['admin', \Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class, \App\Http\Middleware\RefuserValidationListeCloturee::class])
    ->name('dossiers.transition');

Route::middleware(['admin', \Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class])->group(function () {
    Route::get('/parametrage-entrees', [\App\Http\Controllers\HousingEntryController::class,'settings'])->name('housing-entry.settings');
    Route::post('/parametrage-entrees', [\App\Http\Controllers\HousingEntryController::class,'update'])->name('housing-entry.update');
    Route::post('/parametrage-entrees/reprendre-envois', [\App\Http\Controllers\HousingEntryController::class,'retry'])->name('housing-entry.retry');
});
