<?php

use App\Support\ReleveNotesBac;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

// Document « Relevé de notes du bac » du référentiel, exigé des nouveaux bacheliers (niveau précédent : Terminale) à
// l'étape « Documents » du formulaire public de demande (App\Support\ReleveNotesBac).
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('document') || DB::table('document')->where('slug', ReleveNotesBac::SLUG)->exists()) {
            return;
        }
        // Seules les colonnes présentes sont renseignées (schéma hérité des dumps SQL).
        $colonnes = array_flip(Schema::getColumnListing('document'));
        DB::table('document')->insert(array_intersect_key([
            'id_document' => (string) Str::uuid(),
            'name' => ReleveNotesBac::NOM,
            'slug' => ReleveNotesBac::SLUG,
            'description' => 'Exigé des nouveaux bacheliers (niveau précédent : Terminale) dans le formulaire de demande d’hébergement.',
            'format_accepte' => 'pdf, jpg, png',
            'taille_max_mo' => 2,
            'champs_requis' => 1,
            'statut' => 1,
            'ordre_affiche' => 99,
            'created_at' => now(),
            'updated_at' => now(),
        ], $colonnes));
    }

    public function down(): void
    {
        if (Schema::hasTable('document')) {
            DB::table('document')->where('slug', ReleveNotesBac::SLUG)->delete();
        }
    }
};
