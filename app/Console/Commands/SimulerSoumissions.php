<?php

namespace App\Console\Commands;

use App\Models\Campagne;
use App\Repositories\Interfaces\DemandeRepositoryInterface;
use App\Repositories\Interfaces\EtudiantRepositoryInterface;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Simule un afflux de candidatures sur la campagne active, pour une démonstration ou un test de charge
 * côté administration. Les dossiers passent par les mêmes dépôts que le formulaire public (étudiant,
 * dossier, historique des transitions, pièces) et sont reconnaissables à leur e-mail @simulation.crou.test.
 */
class SimulerSoumissions extends Command
{
    protected $signature = 'crou:simuler-soumissions
                            {nombre=300 : Nombre de dossiers à déposer}
                            {--campagne= : ID de la campagne (campagne active par défaut)}
                            {--en-direct=0 : Secondes entre deux dépôts, horodatés à l’instant (arrivée en temps réel)}
                            {--purger : Supprime les dossiers simulés au lieu d’en créer}';

    protected $description = 'Dépose des candidatures fictives en masse pour simuler une campagne (démonstration admin)';

    public const DOMAINE = 'simulation.crou.test';
    public const MOT_DE_PASSE = 'Simulation2026!';
    private const REGION_LOCALE = 13; // Gontougou (Bondoukou)
    private const DOSSIER_PIECES = 'admin/assets/images/etudiant-document/simulation';

    private const PRENOMS = [
        1 => ['Kouadio', 'Konan', 'Yao', 'Kouassi', 'Koffi', 'Kouakou', 'Ange', 'Jean-Marc', 'Serge', 'Ibrahim', 'Moussa',
            'Souleymane', 'Adama', 'Drissa', 'Mamadou', 'Arnaud', 'Christian', 'Franck', 'Hervé', 'Jonathan', 'Olivier',
            'Wilfried', 'Yannick', 'Salif', 'Lassina', 'Ousmane', 'Abdoulaye', 'Fabrice', 'Kader', 'Rodrigue', 'Junior', 'Éric'],
        2 => ['Aya', 'Affoué', 'Akissi', 'Adjoua', 'Amenan', 'Ahou', 'Mariam', 'Fatoumata', 'Awa', 'Aminata', 'Kadiatou',
            'Salimata', 'Grâce', 'Christelle', 'Esther', 'Prisca', 'Nadège', 'Larissa', 'Murielle', 'Sandrine', 'Estelle',
            'Bintou', 'Rokia', 'Assita', 'Marie-Laure', 'Ruth', 'Sarah', 'Emmanuella', 'Inès', 'Danielle', 'Yasmine', 'Clarisse'],
    ];
    private const NOMS = ['Kouamé', 'Koffi', 'Kouadio', 'N’Guessan', 'Yao', 'Konan', 'Kouassi', 'Bamba', 'Coulibaly', 'Traoré',
        'Ouattara', 'Koné', 'Diabaté', 'Touré', 'Cissé', 'Diomandé', 'Fofana', 'Doumbia', 'Sangaré', 'Kamagaté', 'Dosso',
        'Yéo', 'Soro', 'Silué', 'Tuo', 'Aka', 'Brou', 'Ehui', 'Assi', 'Amani', 'Adou', 'Tanoh', 'Boni', 'Kra', 'Zadi',
        'Tapé', 'Digbeu', 'Yeboua', 'Ahoussou', 'Abo', 'Kouakou', 'Agnimel', 'Djédjé', 'Gnahoré', 'Loukou'];
    private const QUARTIERS = ['Quartier Résidentiel', 'Quartier Commerce', 'Cité Universitaire', 'Quartier Administratif',
        'Quartier Habitat', 'Quartier Dioulabougou', 'Lotissement Nord', 'Quartier Belle-Ville', 'Quartier Zone 4', 'Château d’eau'];
    private const NATIONALITES = ['BURKINABÈ' => 3, 'MALIENNE' => 2, 'GHANÉENNE' => 2, 'GUINÉENNE' => 1, 'NIGÉRIENNE' => 1];
    private const CAS_SOCIAUX = ['Orphelin de père, mère sans revenu fixe.', 'Famille nombreuse (8 enfants), parents cultivateurs.',
        'Parents résidant hors du pays, aucun hébergement à proximité.', 'Étudiant(e) handicapé(e) moteur, besoin d’une chambre accessible.',
        'Tuteur décédé en cours d’année, hébergement actuel perdu.', 'Mère seule, revenus irréguliers.'];
    // Poids des heures de dépôt : creux la nuit, pics en fin de matinée et en soirée.
    private const HEURES = [0 => 1, 6 => 1, 7 => 2, 8 => 4, 9 => 6, 10 => 8, 11 => 8, 12 => 6, 13 => 5, 14 => 6, 15 => 7,
        16 => 7, 17 => 6, 18 => 6, 19 => 7, 20 => 8, 21 => 7, 22 => 5, 23 => 3];

    private array $pris = ['telephone1' => [], 'numero_piece' => [], 'matricule' => [], 'email1' => []];

    public function handle(EtudiantRepositoryInterface $etudiants, DemandeRepositoryInterface $demandes): int
    {
        if ($this->option('purger')) {
            return $this->purger();
        }
        if (app()->isProduction()) {
            $this->error('Simulation refusée en production : elle créerait de faux dossiers visibles par l’administration.');
            return self::FAILURE;
        }

        $campagne = $this->option('campagne')
            ? Campagne::find($this->option('campagne'))
            : Campagne::where('statut', 'active')->orderByDesc('annee_debut')->first();
        if (!$campagne) {
            $this->error('Aucune campagne active : créez-en une ou passez --campagne=<id>.');
            return self::FAILURE;
        }

        $nombre = max(1, (int) $this->argument('nombre'));
        $pause = max(0, (float) $this->option('en-direct'));
        $referentiel = $this->referentiel();
        foreach (array_keys($this->pris) as $colonne) {
            $this->pris[$colonne] = array_flip(DB::table('etudiants')->whereNotNull($colonne)->pluck($colonne)->all());
        }
        $piece = $this->pieceJointe();
        $motDePasse = Hash::make(self::MOT_DE_PASSE);
        [$debut, $fin] = $this->fenetre($campagne);

        $this->info("Campagne {$campagne->annee_campagne} : dépôt de {$nombre} dossier(s) "
            . ($pause > 0 ? "en direct, un toutes les {$pause} s environ (Ctrl+C pour arrêter)." : "étalés du {$debut->format('d/m/Y')} au {$fin->format('d/m/Y H:i')}."));
        $barre = $pause > 0 ? null : $this->output->createProgressBar($nombre);

        $bilan = ['soumis' => 0, 'brouillon' => 0, 'echecs' => 0];
        for ($i = 0; $i < $nombre; $i++) {
            $quand = $pause > 0 ? now() : $this->horodatage($debut, $fin);
            try {
                $dossier = DB::transaction(fn () => $this->deposer($etudiants, $demandes, $campagne, $referentiel, $piece, $motDePasse, $quand));
                $bilan[$dossier['etat']]++;
                if ($pause > 0) {
                    $this->line(sprintf('  %s  %-32s %s  %s', $quand->format('H:i:s'), $dossier['nom'], $dossier['numero'], $dossier['etat']));
                }
            } catch (\Throwable $e) {
                $bilan['echecs']++;
                $this->newLine();
                $this->warn('  Échec : ' . $e->getMessage());
            }
            $barre?->advance();
            if ($pause > 0 && $i < $nombre - 1) {
                usleep((int) ($pause * random_int(50, 150) * 10000)); // ±50 % pour un rythme irrégulier
            }
        }
        $barre?->finish();
        $this->newLine(2);

        $this->table(['Résultat', 'Nombre'], [
            ['Dossiers soumis', $bilan['soumis']],
            ['Brouillons (non soumis)', $bilan['brouillon']],
            ['Échecs', $bilan['echecs']],
        ]);
        $this->line('Admin : Hébergement > Admissions > « Nouvelles demandes ».');
        $this->line('Connexion étudiant possible : <e-mail affiché dans la fiche> / ' . self::MOT_DE_PASSE);
        $this->line('Nettoyage : php artisan crou:simuler-soumissions --purger');

        return $bilan['echecs'] === $nombre ? self::FAILURE : self::SUCCESS;
    }

    private function deposer(EtudiantRepositoryInterface $etudiants, DemandeRepositoryInterface $demandes, Campagne $campagne,
                             array $ref, string $piece, string $motDePasse, Carbon $quand): array
    {
        $genre = random_int(1, 100) <= 55 ? 1 : 2;
        $prenom = $this->hasard(self::PRENOMS[$genre]);
        $nom = $this->hasard(self::NOMS);
        $locale = random_int(1, 100) <= 30 && $ref['villes_locales'];
        $ville = $this->hasard($locale ? $ref['villes_locales'] : $ref['villes']);
        $etranger = random_int(1, 100) <= 8;

        $etudiant = $etudiants->create([
            'name' => "{$prenom} {$nom}",
            'date_naissance' => $quand->copy()->subYears(random_int(17, 26))->subDays(random_int(0, 364))->toDateString(),
            'lieu_naissance' => $this->hasard($ref['villes'])->name,
            'genre_id' => $genre,
            'nationalite' => $etranger ? $this->pondere(self::NATIONALITES) : 'IVOIRIENNE',
            'email1' => $this->unique('email1', fn () => Str::slug("{$prenom}.{$nom}", '.') . '.' . random_int(100, 9999) . '@' . self::DOMAINE),
            'telephone1' => $this->unique('telephone1', fn () => '+225' . $this->hasard(['07', '05', '01']) . random_int(10000000, 99999999)),
            'regions_id' => $ville->region_id,
            'ville_id' => $ville->id,
            'adresse' => $this->hasard(self::QUARTIERS) . ', ' . $ville->name,
            'matricule' => $this->unique('matricule', fn () => substr((string) ($campagne->annee_debut ?: $quand->year), -2) . random_int(1000000000, 9999999999)),
            'distance' => $locale ? random_int(2, 60) : random_int(80, 650),
            'autiste' => random_int(1, 100) <= 3 ? 1 : 0,
            'type_piece_id' => $etranger ? 2 : 1,
            'numero_piece' => $this->unique('numero_piece', fn () => ($etranger ? 'P' : 'CI') . random_int(100000000, 999999999)),
            'date_expiration' => $quand->copy()->addYears(random_int(1, 9))->toDateString(),
            'groupe_sanguin_id' => random_int(1, 8),
            'password' => $motDePasse,
        ]);

        // Niveau visé et niveau précédent.
        $rang = $this->pondere([1 => 40, 2 => 20, 3 => 18, 4 => 12, 5 => 10]);
        $niveaux = $ref['niveaux'];
        $brouillon = random_int(1, 100) <= 5;
        $annee = $campagne->annee_campagne ?: $quand->year . '-' . ($quand->year + 1);
        [$a, $b] = array_map('intval', explode('-', $annee) + [1 => 0]);

        $dossier = $demandes->create([
            'id_etudiant' => $etudiant->id_etudiant,
            'id_campagne' => $campagne->id_campagne,
            'niveau' => $niveaux[$rang] ?? null,
            'niveau_precedent' => $niveaux[$rang - 1] ?? null,
            'annee_academique_actuel' => $annee,
            'annee_academique_precedent' => $b ? ($a - 1) . '-' . ($b - 1) : null,
            'filiere' => $this->hasard($ref['filieres']),
            'moyenne' => round(max(6, min(18.5, $this->gauss(11.8, 2.3))), 2),
            // Pourcentage de crédits validés l’année précédente (formulaire : 0 à 100), sans objet en L1.
            'credit_valider' => $rang === 1 ? null : (int) round(max(20, min(100, $this->gauss(74, 15)))),
            'boursier' => random_int(1, 100) <= 25 ? 1 : 0,
            'cas_social' => random_int(1, 100) <= 8 ? $this->hasard(self::CAS_SOCIAUX) : null,
            'save_as_draft' => $brouillon,
        ]);

        // Pièces : les obligatoires presque toujours, les facultatives une fois sur deux.
        $pieces = [];
        foreach ($ref['documents'] as $document) {
            $obligatoire = (int) $document->champs_requis === 1;
            if (random_int(1, 100) <= ($obligatoire ? 90 : 45)) {
                $pieces[] = [
                    'id_document' => (string) Str::uuid(), 'id_campagne' => $campagne->id_campagne, 'demande_id' => $dossier->id_demande, 'etudiant_id' => $etudiant->id_etudiant,
                    'chemin_fichier' => $piece, 'extension' => 'pdf', 'taille_octets' => 600, 'type_document' => $document->name,
                    'statut' => 'depose', 'created_at' => $quand, 'updated_at' => $quand,
                ];
            }
        }
        DB::table('document_etudiant')->insert($pieces);

        // Les modèles horodatent à l’instant : on recale sur l’heure de dépôt simulée.
        DB::table('etudiants')->where('id_etudiant', $etudiant->id_etudiant)
            ->update(['date_inscription' => $quand, 'created_at' => $quand, 'updated_at' => $quand]);
        DB::table('demande')->where('id_demande', $dossier->id_demande)
            ->update(['date_demande' => $quand, 'created_at' => $quand, 'updated_at' => $quand]);
        DB::table('dossier_transitions')->where('demande_id', $dossier->id_demande)->update(['created_at' => $quand]);

        return ['nom' => $etudiant->name, 'numero' => $dossier->numero_demande, 'etat' => $brouillon ? 'brouillon' : 'soumis'];
    }

    private function purger(): int
    {
        $ids = DB::table('etudiants')->where('email1', 'like', '%@' . self::DOMAINE)->pluck('id_etudiant');
        if ($ids->isEmpty()) {
            $this->info('Aucun dossier simulé à supprimer.');
            return self::SUCCESS;
        }

        // Un dossier simulé qui a reçu une chambre, un loyer ou une sanction a modifié d’autres données
        // (occupation des chambres, échéanciers…) : on le laisse, à annuler depuis l’interface.
        $engages = collect([
            'assignation_chambres' => 'etudiant_id', 'loyers' => 'etudiant_id', 'etat_des_lieux' => 'id_etudiant',
            'sanctions' => 'etudiant_id', 'disciplinary_reports' => 'etudiant_id', 'departure_requests' => 'etudiant_id',
            'online_payments' => 'student_id', 'housing_entry_appointments' => 'student_id', 'student_contract_approvals' => 'student_id',
        ])->flatMap(fn ($colonne, $table) => DB::table($table)->whereIn($colonne, $ids)->pluck($colonne))->unique();
        $ids = $ids->diff($engages)->values();

        if (!$this->confirm("Supprimer {$ids->count()} dossier(s) simulé(s) ?", true)) {
            return self::SUCCESS;
        }
        DB::transaction(function () use ($ids) {
            foreach ($ids->chunk(500) as $lot) {
                $demandes = DB::table('demande')->whereIn('etudiant_id', $lot)->pluck('id_demande');
                DB::table('dossier_transitions')->whereIn('demande_id', $demandes)->delete();
                DB::table('admission_derogations')->whereIn('demande_id', $demandes)->delete();
                DB::table('demande')->whereIn('id_demande', $demandes)->delete();
                DB::table('document_etudiant')->whereIn('etudiant_id', $lot)->delete();
                foreach (['annonce_deliveries' => 'etudiant_id', 'student_api_tokens' => 'etudiant_id', 'housing_entry_messages' => 'student_id'] as $table => $colonne) {
                    DB::table($table)->whereIn($colonne, $lot)->delete();
                }
                DB::table('etudiants')->whereIn('id_etudiant', $lot)->delete();
            }
        });

        $this->info("{$ids->count()} dossier(s) simulé(s) supprimé(s).");
        if ($engages->isNotEmpty()) {
            $this->warn("{$engages->count()} dossier(s) conservé(s) : ils ont déjà une chambre, un loyer ou une sanction. Annulez-les depuis l’interface puis relancez --purger.");
        }
        return self::SUCCESS;
    }

    private function referentiel(): array
    {
        $villes = DB::table('villes')->get(['id', 'name', 'region_id'])->all();
        $niveaux = DB::table('niveau_etude')->pluck('id_niveau_etude', 'abreviation');
        return [
            'villes' => $villes,
            'villes_locales' => array_values(array_filter($villes, fn ($v) => (int) $v->region_id === self::REGION_LOCALE)),
            // Rang 0 = Terminale (niveau précédent d’un L1), puis L1 à M2.
            'niveaux' => array_values(array_filter([$niveaux['terminale'] ?? null, $niveaux['L1'] ?? null, $niveaux['L2'] ?? null,
                $niveaux['L3'] ?? null, $niveaux['M1'] ?? null, $niveaux['M2'] ?? null])),
            'filieres' => DB::table('filiere')->pluck('id_filiere')->map(fn ($id) => (string) $id)->all() ?: [null],
            'documents' => DB::table('document')->where('statut', 1)->whereNull('deleted_at')->get(['name', 'champs_requis'])->all(),
        ];
    }

    /** Période couverte : de l’ouverture de la campagne (30 jours au plus) jusqu’à maintenant. */
    private function fenetre(Campagne $campagne): array
    {
        $fin = now();
        if ($campagne->periode_fin && Carbon::parse($campagne->periode_fin)->endOfDay()->lt($fin)) {
            $fin = Carbon::parse($campagne->periode_fin)->endOfDay();
        }
        $debut = $campagne->periode_debut ? Carbon::parse($campagne->periode_debut)->startOfDay() : $fin->copy()->subDays(14);
        $debut = $debut->max($fin->copy()->subDays(30))->min($fin->copy()->subHour());
        return [$debut, $fin];
    }

    /** Rush à l’ouverture (20 %), puis afflux croissant jusqu’à la date limite ; dépôts surtout en journée et en soirée. */
    private function horodatage(Carbon $debut, Carbon $fin): Carbon
    {
        $jours = max(0, $debut->diffInDays($fin, false));
        $u = mt_rand() / mt_getrandmax();
        $jour = random_int(1, 100) <= 20 ? min($jours, (int) floor($u * 2)) : (int) floor($jours * sqrt($u));
        $quand = $debut->copy()->startOfDay()->addDays($jour)->setTime($this->pondere(self::HEURES), random_int(0, 59), random_int(0, 59));
        if ($quand->gt($fin)) $quand = $fin->copy()->subMinutes(random_int(1, 180));
        return $quand->lt($debut) ? $debut->copy()->addMinutes(random_int(0, 120)) : $quand;
    }

    /** PDF minimal servi comme pièce jointe de tous les dossiers simulés. */
    private function pieceJointe(): string
    {
        $chemin = public_path(self::DOSSIER_PIECES . '/piece-simulee.pdf');
        if (!File::exists($chemin)) {
            File::ensureDirectoryExists(dirname($chemin));
            $texte = 'BT /F1 18 Tf 72 720 Td (Piece justificative - DOSSIER SIMULE) Tj ET';
            $objets = ['<< /Type /Catalog /Pages 2 0 R >>', '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
                '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Contents 4 0 R /Resources << /Font << /F1 5 0 R >> >> >>',
                "<< /Length " . strlen($texte) . " >>\nstream\n{$texte}\nendstream", '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>'];
            $pdf = "%PDF-1.4\n";
            $positions = [];
            foreach ($objets as $n => $objet) {
                $positions[] = strlen($pdf);
                $pdf .= ($n + 1) . " 0 obj\n{$objet}\nendobj\n";
            }
            $xref = strlen($pdf);
            $pdf .= "xref\n0 " . (count($objets) + 1) . "\n0000000000 65535 f \n";
            foreach ($positions as $p) $pdf .= sprintf("%010d 00000 n \n", $p);
            $pdf .= "trailer\n<< /Size " . (count($objets) + 1) . " /Root 1 0 R >>\nstartxref\n{$xref}\n%%EOF\n";
            File::put($chemin, $pdf);
        }
        return asset(self::DOSSIER_PIECES . '/piece-simulee.pdf');
    }

    private function unique(string $colonne, callable $generer): string
    {
        do { $valeur = $generer(); } while (isset($this->pris[$colonne][$valeur]));
        $this->pris[$colonne][$valeur] = true;
        return $valeur;
    }

    private function hasard(array $liste): mixed
    {
        return $liste[array_rand($liste)];
    }

    private function pondere(array $poids): mixed
    {
        $tirage = random_int(1, array_sum($poids));
        foreach ($poids as $valeur => $p) {
            if (($tirage -= $p) <= 0) return $valeur;
        }
        return array_key_first($poids);
    }

    private function gauss(float $moyenne, float $ecart): float
    {
        $u = max(mt_rand() / mt_getrandmax(), 1e-9);
        return $moyenne + $ecart * sqrt(-2 * log($u)) * cos(2 * M_PI * mt_rand() / mt_getrandmax());
    }
}
