<?php

namespace Tests\Feature;

use App\Http\Controllers\admin\auth\AuthController;
use App\Http\Middleware\Cors;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\VerifyCsrfToken;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Protections communes : jeton CSRF, en-têtes, partage d'origines, essais du code 2FA, fichiers envoyés. */
class SecuriteWebTest extends TestCase
{
    private function csrf(Request $request): string
    {
        // Laravel ne vérifie pas le jeton pendant les tests : la vérification est réactivée ici.
        $middleware = new class($this->app, $this->app->make(Encrypter::class)) extends VerifyCsrfToken
        {
            protected function runningUnitTests()
            {
                return false;
            }
        };

        return $middleware->handle($request, fn () => response('ok'))->getContent();
    }

    private function envoi(string $uri, array $data = []): Request
    {
        $request = Request::create($uri, 'POST', $data);
        $session = $this->app['session.store'];
        $session->put('_token', 'jeton-de-session');
        $request->setLaravelSession($session);

        return $request;
    }

    public function test_web_posts_without_the_session_token_are_rejected(): void
    {
        foreach (['/admin/utilisateur/store', '/etudiant/demandes-sortie', '/login-etudiant'] as $uri) {
            try {
                $this->csrf($this->envoi($uri));
                $this->fail("$uri accepte un envoi sans jeton.");
            } catch (TokenMismatchException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_the_session_token_is_accepted_in_the_form_or_the_header(): void
    {
        $this->assertSame('ok', $this->csrf($this->envoi('/admin/utilisateur/store', ['_token' => 'jeton-de-session'])));
        $request = $this->envoi('/admin/utilisateur/store');
        $request->headers->set('X-CSRF-TOKEN', 'jeton-de-session');
        $this->assertSame('ok', $this->csrf($request));
    }

    public function test_the_mobile_api_is_not_subject_to_the_session_token(): void
    {
        $this->assertSame('ok', $this->csrf($this->envoi('/api/V1/auth/authenticate')));
    }

    public function test_every_web_space_verifies_the_session_token(): void
    {
        $this->app->make(Kernel::class);
        $groupes = $this->app['router']->getMiddlewareGroups();
        foreach (['web', 'admin', 'etudiants'] as $groupe) {
            $this->assertContains(VerifyCsrfToken::class, $groupes[$groupe]);
        }
    }

    public function test_security_headers_and_cross_origin_access_by_space(): void
    {
        $passer = fn (string $uri) => (new SecurityHeaders)->handle(Request::create($uri), fn ($r) => (new Cors)->handle($r, fn () => response('ok')));

        $web = $passer('https://crou.test/admin/connexion')->headers;
        $this->assertSame('SAMEORIGIN', $web->get('X-Frame-Options'));
        $this->assertSame('nosniff', $web->get('X-Content-Type-Options'));
        $this->assertNotNull($web->get('Strict-Transport-Security'));
        $this->assertNull($web->get('Access-Control-Allow-Origin'));

        $api = $passer('https://crou.test/api/V1/resultats')->headers;
        $this->assertSame('*', $api->get('Access-Control-Allow-Origin'));
        $this->assertNull($api->get('X-Frame-Options'));
    }

    public function test_two_factor_code_is_blocked_after_too_many_attempts(): void
    {
        $essayer = function (string $code) {
            $request = $this->envoi('/admin/verification-2fa', ['code' => $code]);
            $request->session()->put('admin_2fa', ['user_id' => 'u1', 'code' => Hash::make('123456'), 'expires_at' => now()->addMinutes(10)->timestamp]);

            return $this->app->make(AuthController::class)->twoFactorVerify($request);
        };
        for ($i = 0; $i < 5; $i++) {
            $this->assertTrue($essayer('000000')->getSession()->get('errors')->has('code'));
        }
        // Même avec le bon code et une nouvelle session, le compte reste bloqué.
        $reponse = $essayer('123456');
        $this->assertSame(route('admin.login'), $reponse->getTargetUrl());
        $this->assertStringContainsString('Trop de codes incorrects', $reponse->getSession()->get('errors')->first('email'));
    }

    public function test_uploads_served_publicly_refuse_page_and_script_extensions(): void
    {
        Storage::fake('public');
        foreach (['note.html', 'note.php', 'note.svg', 'note.phtml'] as $nom) {
            try {
                doc_upload('annonce', 'png', UploadedFile::fake()->create($nom, 1, 'application/pdf'));
                $this->fail("$nom a été enregistré.");
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        }
        doc_upload('annonce', 'png', UploadedFile::fake()->create('note.pdf', 1, 'application/pdf'));
        $this->assertCount(1, Storage::disk('public')->files('annonce'));
    }
}
