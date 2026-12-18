<?php

namespace App\Http\Controllers\admin\immobilier\depart_etat_des_lieux;

use App\Http\Controllers\Controller;
use App\Models\DepartureRequest;
use App\Models\DepartureSetting;
use App\Models\MotifCloture;
use App\Services\AdminAccess;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class DepartureSettingController extends Controller
{
    /**
     * Paramètres de clôture (page React `Admin/Hebergement/Departs/Parametres`) : règles de clôture des séjours
     * et motifs de clôture proposés dans « Libérer chambre » (onglet `?onglet=motifs`).
     */
    public function edit(Request $request)
    {
        $settings = DepartureSetting::current();
        $access = app(AdminAccess::class);
        $admin = $request->user('admin');
        $url = fn (string $route, mixed $parametres = []) => $access->allows($admin, $route) ? route($route, $parametres) : null;

        return Inertia::render('Admin/Hebergement/Departs/Parametres', [
            'settings' => [
                'notice_days' => (int) $settings->notice_days,
                'unpaid_blocking_threshold' => (float) $settings->unpaid_blocking_threshold,
                'damage_retention_grid' => collect($settings->damage_retention_grid ?? [])
                    ->map(fn ($rule) => is_array($rule)
                        ? ['label' => (string) ($rule['label'] ?? ''), 'amount' => (float) ($rule['amount'] ?? 0)]
                        : ['label' => (string) $rule, 'amount' => 0.0])
                    ->filter(fn ($rule) => trim($rule['label']) !== '')->values(),
                'updated_at' => $settings->updated_at?->format('Y-m-d H:i'),
            ],
            'motifs' => $this->motifs($url),
            'onglet' => $request->query('onglet') === 'motifs' ? 'motifs' : 'regles',
            'urls' => [
                'update' => $url('admin.hebergement.depart_etat_des_lieux.settings.update'),
                'departs' => $url('admin.hebergement.depart_etat_des_lieux.depart'),
                'motif_store' => $url('admin.hebergement.depart_etat_des_lieux.settings.motifs.store'),
            ],
        ]);
    }

    /** Motifs de clôture avec le nombre de demandes de sortie qui les portent (libellé ou code historique). */
    private function motifs(\Closure $url): array
    {
        $utilisations = [];
        DepartureRequest::query()->whereNotNull('motif')->selectRaw('motif, count(*) as total')->groupBy('motif')->get()
            ->each(function ($ligne) use (&$utilisations) {
                $cle = MotifCloture::cle(MotifCloture::libelleDe($ligne->motif) ?? '');
                $utilisations[$cle] = ($utilisations[$cle] ?? 0) + (int) $ligne->total;
            });

        return MotifCloture::orderBy('libelle')->get()->map(fn (MotifCloture $motif) => [
            'id' => $motif->id_motif,
            'libelle' => $motif->libelle,
            'utilisations' => $utilisations[$motif->cle] ?? 0,
            'updated_at' => $motif->updated_at?->format('Y-m-d H:i'),
            'urls' => [
                'update' => $url('admin.hebergement.depart_etat_des_lieux.settings.motifs.update', $motif->id_motif),
                'destroy' => $url('admin.hebergement.depart_etat_des_lieux.settings.motifs.destroy', $motif->id_motif),
            ],
        ])->values()->all();
    }

    public function storeMotif(Request $request)
    {
        $data = $this->validerMotif($request);
        MotifCloture::create([...$data, 'created_by' => getInfoAdmin()->users->id_user ?? null]);

        return back()->with('success', 'Le motif de clôture a été ajouté.');
    }

    public function updateMotif(Request $request, string $motif)
    {
        $motif = MotifCloture::findOrFail($motif);
        $data = $this->validerMotif($request, $motif);
        $motif->update([...$data, 'updated_by' => getInfoAdmin()->users->id_user ?? null]);

        return back()->with('success', 'Le motif de clôture a été modifié.');
    }

    /**
     * Suppression douce avec un motif obligatoire (conservé en base avec son auteur). Les demandes de sortie
     * déjà enregistrées gardent leur motif (texte) : il est seulement retiré de la liste proposée.
     */
    public function destroyMotif(Request $request, string $motif)
    {
        $donnees = $request->validate(['motif_suppression' => 'required|string|max:2000'], [
            'motif_suppression.required' => 'Indiquez le motif de la suppression.',
            'motif_suppression.string' => 'Le motif de la suppression n’est pas valide.',
            'motif_suppression.max' => 'Le motif de la suppression ne doit pas dépasser 2000 caractères.',
        ]);
        if (trim($donnees['motif_suppression']) === '') {
            throw ValidationException::withMessages(['motif_suppression' => 'Indiquez le motif de la suppression.']);
        }
        MotifCloture::findOrFail($motif)->supprimer($donnees['motif_suppression'], getInfoAdmin()->users->id_user ?? null);

        return back()->with('success', 'Le motif de clôture a été supprimé.');
    }

    private function validerMotif(Request $request, ?MotifCloture $motif = null): array
    {
        $data = $request->validate([
            'libelle' => 'required|string|max:100',
        ], [
            'libelle.required' => 'Renseignez le libellé du motif.',
            'libelle.max' => 'Le libellé ne doit pas dépasser 100 caractères.',
        ]);
        $data['libelle'] = MotifCloture::nettoyer($data['libelle']);
        if ($data['libelle'] === '') {
            throw ValidationException::withMessages(['libelle' => 'Renseignez le libellé du motif.']);
        }
        $doublon = MotifCloture::where('cle', MotifCloture::cle($data['libelle']))
            ->when($motif, fn ($q) => $q->whereKeyNot($motif->id_motif))->exists();
        if ($doublon) {
            throw ValidationException::withMessages(['libelle' => 'Ce motif existe déjà.']);
        }

        return $data;
    }

    public function update(Request $request)
    {
        $data = $request->validate([
            'notice_days'=>'required|integer|min:0|max:365',
            'unpaid_blocking_threshold'=>'required|numeric|min:0',
            'damage_labels'=>'nullable|array',
            'damage_labels.*'=>'nullable|string|max:255',
            'damage_amounts'=>'nullable|array',
            'damage_amounts.*'=>'nullable|numeric|min:0',
        ]);
        $grid = collect($data['damage_labels'] ?? [])->map(function ($label, $index) use ($data) {
            return ['label'=>trim((string)$label),'amount'=>(float)($data['damage_amounts'][$index] ?? 0)];
        })->filter(fn($item)=>$item['label']!=='')->values()->all();
        DepartureSetting::current()->update([
            'notice_days'=>$data['notice_days'],
            'unpaid_blocking_threshold'=>$data['unpaid_blocking_threshold'],
            'damage_retention_grid'=>$grid,
            'updated_by'=>getInfoAdmin()->users->id_user ?? null,
        ]);
        return back()->with('success','Les paramètres de clôture ont été enregistrés.');
    }
}
