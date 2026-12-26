<?php

declare(strict_types=1);

namespace Tests\Feature\LMS\Visio;

use App\Enums\ConsentPurpose;
use App\Models\Seance;
use App\Models\User;
use App\Services\Visio\Recording\RecordingConsentGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Concerns\ActsAsTenantUser;
use Tests\Concerns\BuildsVisioSeanceLocale;
use Tests\TestCase;

/**
 * #1918 — `can_manage_recording` dit si le compte peut LANCER l'enregistrement, pas s'il modère la salle.
 *
 * Le drapeau recopiait le statut de modérateur (`VisioActorAuthorization::canManage` : la gestion de l'école OU
 * l'enseignant propriétaire). Or `recording/start` exige la permission `visio.enregistrements`, que seul le rôle
 * Enseignant porte, et le service exige l'enseignant propriétaire (`SeanceRecordingAccessService::canControl`). Un
 * coordinateur voyait donc « Enregistrer le cours », puis recevait un 403.
 *
 * Le drapeau a désormais UNE source, celle que `start` applique. Le statut de modérateur du jeton, lui, ne change
 * pas : la gestion de l'école modère toujours la salle (docs/ops/visio-roles.md). Sous vrai jeton porteur.
 */
final class LeDroitDEnregistrerSuitLaPermissionTest extends TestCase
{
    use ActsAsTenantUser;
    use BuildsVisioSeanceLocale;
    use RefreshDatabase;

    private const SECRET = 'secret-de-test-jamais-utilise-en-production';

    protected function setUp(): void
    {
        parent::setUp();
        $this->disableKlassciMiddleware();
        Http::fake();
        Queue::fake();
        Config::set('services.visio.jitsi.app_id', 'lms-klassci');
        Config::set('services.visio.jitsi.app_secret', self::SECRET);
        Config::set('services.visio.jitsi.audience', 'visio-klassci');
        Config::set('services.visio.jitsi.domain', 'visio.klassci.test');
        $this->ecoleAutonome();
    }

    public function test_l_enseignant_proprietaire_modere_et_peut_enregistrer(): void
    {
        $auteur = $this->compte('teacher');

        $this->assertDroits($this->rejoindre($this->seanceLocaleActive($auteur), $auteur), moderateur: true, enregistre: true);
    }

    public function test_le_coordinateur_modere_mais_ne_peut_pas_enregistrer(): void
    {
        $seance = $this->seanceLocaleActive($this->compte('teacher'));

        // #1926 : la gestion modère avec sa Captation.
        $this->assertDroits($this->rejoindre($seance, $this->avecCaptation($this->compte('coordinator'))), moderateur: true, enregistre: false);
    }

    public function test_l_admin_modere_mais_ne_peut_pas_enregistrer(): void
    {
        $seance = $this->seanceLocaleActive($this->compte('teacher'));

        $this->assertDroits($this->rejoindre($seance, $this->avecCaptation($this->compte('admin'))), moderateur: true, enregistre: false);
    }

    public function test_l_eleve_ne_modere_pas_et_ne_peut_pas_enregistrer(): void
    {
        $seance = $this->seanceLocaleActive($this->compte('teacher'));

        $this->assertDroits($this->rejoindre($seance, $this->eleveDe($this->classe)), moderateur: false, enregistre: false);
    }

    /**
     * UNE source : pour chaque compte qui entre, le drapeau rendu est exactement « `recording/start` ne me refuse
     * pas par 403 ». L'enseignant propriétaire reçoit 422 (consentement non recueilli), jamais 403.
     */
    public function test_le_drapeau_dit_exactement_ce_que_start_accorde(): void
    {
        $auteur = $this->compte('teacher');
        $seance = $this->seanceLocaleActive($auteur);

        foreach (['auteur' => $auteur, 'coordinateur' => $this->compte('coordinator'), 'admin' => $this->compte('admin')] as $qui => $compte) {
            $drapeau = $this->rejoindre($seance, $compte)->assertOk()->json('data.can_manage_recording');
            $start = $this->asTenant($compte)->postJson("/api/lms/seances/{$seance->id}/recording/start")->status();

            self::assertSame($start !== Response::HTTP_FORBIDDEN, $drapeau, "{$qui} : drapeau {$this->texte($drapeau)}, start HTTP {$start}");
        }
    }

    /** #1926 : la Captation déposée comme la fenêtre le fait (`POST /visio/consent`, sans séance). */
    private function avecCaptation(User $compte): User
    {
        app(RecordingConsentGuard::class)->record($compte, $compte, ConsentPurpose::Capture, true, null, ['origine' => 'test-1926']);

        return $compte;
    }

    /** @return TestResponse<Response> */
    private function rejoindre(Seance $seance, User $compte): TestResponse
    {
        return $this->asTenant($compte)->postJson("/api/lms/seances/{$seance->id}/join");
    }

    /** @param  TestResponse<Response>  $reponse */
    private function assertDroits(TestResponse $reponse, bool $moderateur, bool $enregistre): void
    {
        $reponse->assertOk()->assertJsonPath('data.visio_token_available', true);
        $parties = explode('.', (string) $reponse->json('data.visio_token'));
        self::assertCount(3, $parties);
        $claims = json_decode((string) base64_decode(strtr($parties[1], '-_', '+/'), true), true);
        self::assertIsArray($claims);

        self::assertSame($moderateur ? 'true' : 'false', $claims['context']['user']['moderator'] ?? null, 'statut de modérateur');
        self::assertSame($enregistre, $reponse->json('data.can_manage_recording'), 'droit d’enregistrer');
    }

    private function texte(mixed $valeur): string
    {
        return var_export($valeur, true);
    }
}
