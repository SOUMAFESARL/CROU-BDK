<?php

namespace App\Http\Controllers\admin\users;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\SystemSecurity;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ProfileController extends Controller
{
    private const DOSSIER_PHOTOS = 'users/photos';

    public function show(Request $request): Response
    {
        $user = $request->user('admin');
        abort_unless($user, 401);
        $user->loadMissing(['genre', 'role']);

        return Inertia::render('Admin/Profil', [
            'user' => [
                'name' => (string) $user->name,
                'civilite' => $user->genre?->name,
                'role' => $user->role?->name,
                'email' => $user->email,
                'telephone' => $user->telephone_principal,
                'createdAt' => $user->created_at?->toIso8601String(),
                'photo' => $user->urlDeSaPhoto(),
            ],
            'reglesMotDePasse' => SystemSecurity::passwordRequirements(),
            'urls' => [
                'motDePasse' => route('admin.profile.password'),
                'photo' => route('admin.profile.photo.update'),
            ],
        ]);
    }

    public function updatePassword(Request $request): RedirectResponse
    {
        $user = $request->user('admin');
        abort_unless($user, 401);
        $data = $request->validate([
            'password' => ['required', 'string', 'confirmed', SystemSecurity::passwordRule()],
        ], [
            'password.required' => 'Renseignez le nouveau mot de passe.',
            'password.confirmed' => 'La confirmation ne correspond pas au nouveau mot de passe.',
        ]);
        $user->password = $data['password'];
        $user->setRememberToken(\Illuminate\Support\Str::random(60));
        $user->save();
        $request->session()->regenerate();

        return redirect()->route('admin.profile.show')->with('success', 'Votre mot de passe a été modifié.');
    }

    /** Photo de l'utilisateur connecté. */
    public function photo(Request $request): StreamedResponse
    {
        $chemin = $request->user('admin')?->photo;
        abort_unless($this->estPhotoLocale($chemin) && Storage::disk('local')->exists($chemin), 404);

        return Storage::disk('local')->response($chemin, null, [
            'Cache-Control' => 'private, max-age=86400',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function updatePhoto(Request $request): RedirectResponse
    {
        $user = $request->user('admin');
        abort_unless($user, 401);
        $request->validate([
            'photo' => ['required', 'file', 'mimes:jpg,jpeg,png,webp', 'max:2048', 'dimensions:max_width=6000,max_height=6000'],
        ], [
            'photo.required' => 'Choisissez une photo.',
            'photo.uploaded' => 'La photo n’a pas pu être envoyée : elle ne doit pas dépasser 2 Mo.',
            'photo.mimes' => 'Utilisez une photo JPEG, PNG ou WebP.',
            'photo.max' => 'La photo ne doit pas dépasser 2 Mo.',
            'photo.dimensions' => 'La photo ne doit pas dépasser 6000 × 6000 pixels.',
        ]);

        $chemin = $request->file('photo')->store(self::DOSSIER_PHOTOS, 'local');
        abort_unless($chemin, 500);
        $this->remplacerPhoto($user, $chemin);

        return redirect()->route('admin.profile.show')->with('success', 'Votre photo de profil a été modifiée.');
    }

    public function destroyPhoto(Request $request): RedirectResponse
    {
        $user = $request->user('admin');
        abort_unless($user, 401);
        $this->remplacerPhoto($user, null);

        return redirect()->route('admin.profile.show')->with('success', 'Votre photo de profil a été retirée.');
    }

    /** Enregistre la nouvelle photo (ou aucune), puis supprime l'ancien fichier. */
    private function remplacerPhoto(User $user, ?string $chemin): void
    {
        $ancienne = $user->photo;
        $user->photo = $chemin;
        $user->save();

        if ($this->estPhotoLocale($ancienne)) {
            Storage::disk('local')->delete($ancienne);
        }
    }

    /** Fichier déposé depuis « Mon profil » (les anciennes photos sont des adresses complètes). */
    private function estPhotoLocale(?string $chemin): bool
    {
        return $chemin !== null && str_starts_with($chemin, self::DOSSIER_PHOTOS.'/');
    }
}
