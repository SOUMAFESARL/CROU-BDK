<?php

namespace Tests\Feature;

use App\Http\Controllers\admin\users\ProfileController;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\TestCase;

class PhotoProfilAdminTest extends TestCase
{
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        Schema::create('users', function (Blueprint $t) {
            $t->string('id_user')->primary();
            $t->string('name');
            $t->string('photo')->nullable();
            $t->string('campus_id')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Storage::fake('local');
        $this->user = User::create(['id_user' => 'u1', 'name' => 'Kouassi Aya', 'campus_id' => 'c1']);
    }

    private function requete(string $methode, ?UploadedFile $photo = null): Request
    {
        $request = Request::create('/admin/mon-profil/photo', $methode, [], [], $photo ? ['photo' => $photo] : []);
        $request->setUserResolver(fn () => $this->user);

        return $request;
    }

    public function test_sans_photo_aucune_image_par_defaut(): void
    {
        $this->assertNull($this->user->urlDeSaPhoto());
        $this->expectException(NotFoundHttpException::class);
        app(ProfileController::class)->photo($this->requete('GET'));
    }

    public function test_changer_puis_retirer_sa_photo_supprime_les_anciens_fichiers(): void
    {
        $controller = app(ProfileController::class);

        $controller->updatePhoto($this->requete('POST', UploadedFile::fake()->image('a.jpg', 200, 200)));
        $premiere = $this->user->fresh()->photo;
        Storage::disk('local')->assertExists($premiere);
        $this->assertStringContainsString('/admin/mon-profil/photo', $this->user->urlDeSaPhoto());
        $this->assertSame(200, $controller->photo($this->requete('GET'))->getStatusCode());

        $controller->updatePhoto($this->requete('POST', UploadedFile::fake()->image('b.png', 200, 200)));
        Storage::disk('local')->assertMissing($premiere);
        $seconde = $this->user->fresh()->photo;
        Storage::disk('local')->assertExists($seconde);

        $controller->destroyPhoto($this->requete('DELETE'));
        Storage::disk('local')->assertMissing($seconde);
        $this->assertNull($this->user->fresh()->photo);
    }

    public function test_refuse_un_fichier_qui_n_est_pas_une_photo_ou_trop_lourd(): void
    {
        foreach ([UploadedFile::fake()->create('cv.pdf', 10, 'application/pdf'), UploadedFile::fake()->image('a.jpg')->size(3000)] as $fichier) {
            try {
                app(ProfileController::class)->updatePhoto($this->requete('POST', $fichier));
                $this->fail('Fichier accepté : '.$fichier->getClientOriginalName());
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('photo', $e->errors());
                $this->assertNull($this->user->fresh()->photo);
            }
        }
    }
}
