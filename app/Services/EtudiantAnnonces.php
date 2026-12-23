<?php

namespace App\Services;

use App\Models\Annonce;
use App\Models\Etudiant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Props de la page React « Annonces » de l'espace étudiant (Etudiant/Annonces) :
 * annonces du flux d'actualité visibles par l'étudiant (Annonce::visibleParEtudiant :
 * publiées, non expirées, canal « flux », audience qui le concerne), filtrables par
 * priorité et recherche (`?priorite=`, `?search=`), paginées. Seules les valeurs affichées sont envoyées.
 * « J'aime » : un par étudiant et par annonce (table `annonce_likes`), total dans `annonces.reactions`.
 * Lecture : une annonce est « lue » dès que l'étudiant l'ouvre (table `annonce_lectures`) ; le nombre
 * d'annonces non lues alimente le badge du menu (EtudiantMenu).
 */
class EtudiantAnnonces
{
    /** Priorités (Annonce::PRIORITES) : libellé et teinte du badge. */
    private const PRIORITES = [
        'normale' => ['Normale', 'neutral'],
        'haute' => ['Haute', 'warning'],
        'urgente' => ['Urgente', 'danger'],
    ];

    public function __construct(private readonly AnnoncePiecesJointes $piecesJointes) {}

    public function props(Etudiant $etudiant, Request $request, bool $mobile = false): array
    {
        $filtres = [
            'priorite' => array_key_exists((string) $request->query('priorite'), self::PRIORITES) ? (string) $request->query('priorite') : '',
            'search' => Str::limit(trim((string) $request->query('search')), 100, ''),
        ];
        $annonces = $this->filtrer($this->requete($etudiant), $filtres)
            ->orderByDesc('date_publication')
            ->orderByDesc('id_annonce')
            ->paginate(10)
            ->withPath(route($mobile ? 'api.student.annonces.index' : 'etudiants.dashboard'))->appends($request->except('page', 'annonce', 'canal'));

        // Lien partagé (`?annonce=`) : l'annonce s'ouvre directement, si elle est visible par l'étudiant.
        $selection = $request->filled('annonce')
            ? $this->requete($etudiant)->whereKey((string) $request->query('annonce'))->first()
            : null;

        $ids = collect($annonces->items())->push($selection)->filter()->map->getKey()->all();
        $marquees = fn (string $table) => DB::table($table)->where('etudiant_id', (string) $etudiant->getKey())
            ->whereIn('annonce_id', $ids)->pluck('annonce_id')->flip();
        $aimees = $marquees('annonce_likes');
        $lues = $marquees('annonce_lectures');
        $formater = fn (Annonce $annonce) => $this->annonce($annonce, $aimees->has($annonce->getKey()), $lues->has($annonce->getKey()), $mobile ? 'api.student.annonces' : 'etudiants.annonce');

        return [
            'compteurs' => $this->compteurs($etudiant),
            'filtres' => $filtres,
            'priorites' => collect(self::PRIORITES)->map(fn ($p, $cle) => ['cle' => $cle, 'libelle' => $p[0]])->values()->all(),
            'annonces' => collect($annonces->items())->map($formater)->values()->all(),
            'pagination' => EtudiantMaintenance::pagination($annonces),
            'selection' => $selection ? $formater($selection) : null,
            'urls' => ['page' => route('etudiants.dashboard', ['section' => 'annonce'])],
        ];
    }

    /**
     * Ajoute ou retire le « J'aime » de l'étudiant sur une annonce qu'il peut voir.
     *
     * @return bool vrai si l'annonce est désormais aimée
     */
    public function basculerJaime(Etudiant $etudiant, string $annonceId): bool
    {
        if (! $this->requete($etudiant)->whereKey($annonceId)->exists()) {
            throw ValidationException::withMessages(['annonce' => 'Cette annonce n’est pas disponible.']);
        }
        $cle = ['annonce_id' => $annonceId, 'etudiant_id' => (string) $etudiant->getKey()];

        return DB::transaction(function () use ($cle, $annonceId) {
            $annonce = Annonce::query()->whereKey($annonceId)->lockForUpdate()->firstOrFail();
            if (DB::table('annonce_likes')->where($cle)->delete() > 0) {
                $annonce->newQuery()->whereKey($annonceId)->where('reactions', '>', 0)->decrement('reactions');

                return false;
            }
            DB::table('annonce_likes')->insert($cle + ['created_at' => now(), 'updated_at' => now()]);
            $annonce->newQuery()->whereKey($annonceId)->increment('reactions');

            return true;
        });
    }

    /** Nombre d'annonces visibles par l'étudiant qu'il n'a pas encore ouvertes. */
    public function nonLues(Etudiant $etudiant): int
    {
        return $this->requete($etudiant)
            ->whereNotIn('id_annonce', DB::table('annonce_lectures')->select('annonce_id')->where('etudiant_id', (string) $etudiant->getKey()))
            ->count();
    }

    /** Enregistre la lecture d'une annonce visible par l'étudiant (sans effet si elle est déjà lue). */
    public function marquerLue(Etudiant $etudiant, string $annonceId): void
    {
        if (! $this->requete($etudiant)->whereKey($annonceId)->exists()) {
            throw ValidationException::withMessages(['annonce' => 'Cette annonce n’est pas disponible.']);
        }
        DB::table('annonce_lectures')->insertOrIgnore([
            'annonce_id' => $annonceId, 'etudiant_id' => (string) $etudiant->getKey(), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /**
     * Vues par annonce : une par étudiant l'ayant ouverte (`annonce_lectures`). Le compteur `annonces.vues` n'est alimenté
     * nulle part : ne pas s'y fier. Null si la table n'est pas installée.
     *
     * @param  iterable<string>|\Illuminate\Database\Eloquent\Builder  $annonces  identifiants, ou requête qui les sélectionne
     * @return \Illuminate\Support\Collection<string, int>|null  annonce => vues (absente si aucune)
     */
    public static function vues($annonces): ?\Illuminate\Support\Collection
    {
        if (! \Illuminate\Support\Facades\Schema::hasTable('annonce_lectures')) {
            return null;
        }

        return DB::table('annonce_lectures')->whereIn('annonce_id', $annonces)->groupBy('annonce_id')
            ->selectRaw('annonce_id, COUNT(*) as total')->pluck('total', 'annonce_id')->map(fn ($total) => (int) $total);
    }

    /** Fichier joint à une annonce visible par l'étudiant. */
    public function pieceJointe(Etudiant $etudiant, string $annonceId, int $index): Response
    {
        return $this->piecesJointes->reponse($this->requete($etudiant)->whereKey($annonceId)->firstOrFail(), $index);
    }

    private function requete(Etudiant $etudiant): Builder
    {
        return Annonce::visibleParEtudiant($etudiant);
    }

    private function filtrer(Builder $requete, array $filtres): Builder
    {
        if ($filtres['priorite'] !== '') {
            $requete->where('priorite', $filtres['priorite']);
        }
        $recherche = $filtres['search'];
        if ($recherche === '') {
            return $requete;
        }
        // Jokers saisis (% et _) recherchés littéralement ; ESCAPE explicite, compris par MySQL et SQLite.
        $motif = '%'.strtr($recherche, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';

        return $requete->where(fn (Builder $q) => $q->whereRaw("titre like ? escape '!'", [$motif])->orWhereRaw("contenu like ? escape '!'", [$motif]));
    }

    /** Nombre d'annonces visibles, lues et non lues par l'étudiant, sans les filtres. */
    private function compteurs(Etudiant $etudiant): array
    {
        $toutes = $this->requete($etudiant)->count();
        $nonLues = $this->nonLues($etudiant);

        return ['toutes' => $toutes, 'lues' => max(0, $toutes - $nonLues), 'nonLues' => $nonLues];
    }

    private function annonce(Annonce $annonce, bool $aimee, bool $lue, string $prefix): array
    {
        $priorite = $annonce->priorite ?: 'normale';
        [$libelle, $ton] = self::PRIORITES[$priorite] ?? [ucfirst($priorite), 'neutral'];
        $publiee = $annonce->date_publication ?? $annonce->created_at;
        $texte = trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags(str_replace(['</p>', '<br>', '<br/>', '<br />'], ' ', (string) $annonce->contenu)), ENT_QUOTES | ENT_HTML5, 'UTF-8')));

        return [
            'id' => (string) $annonce->getKey(),
            'titre' => (string) $annonce->titre,
            'extrait' => Str::limit($texte, 220),
            // HTML de l'éditeur admin : rendu côté page par RichTextView (schéma Tiptap, pas de HTML arbitraire).
            'contenu' => (string) $annonce->contenu,
            'priorite' => ['cle' => $priorite, 'libelle' => $libelle, 'ton' => $ton],
            'publieeLe' => $publiee ? formatDateFr($publiee->format('Y-m-d')).' à '.$publiee->format('H:i') : null,
            // Annonce modifiée par l'administration après sa publication.
            'modifieeLe' => $annonce->est_modifiee ? formatDateFr($annonce->date_modification->format('Y-m-d')).' à '.$annonce->date_modification->format('H:i') : null,
            // Liste façon boîte mail : heure du jour même, sinon jour et mois (avec l'année si elle est passée).
            'dateCourte' => $publiee?->locale('fr')->isoFormat($publiee->isToday() ? 'HH:mm' : ($publiee->isCurrentYear() ? 'D MMM' : 'DD/MM/YYYY')),
            'expireLe' => $annonce->date_expiration ? formatDateFr($annonce->date_expiration->format('Y-m-d')) : null,
            'lue' => $lue,
            'aime' => $aimee,
            'jaimes' => max(0, (int) $annonce->reactions),
            'piecesJointes' => $this->piecesJointes->liste($annonce, $prefix.'.piece-jointe'),
            'urlJaime' => route($prefix.'.jaime', $annonce->getKey()),
            'urlLecture' => route($prefix.'.lecture', $annonce->getKey()),
        ];
    }
}
