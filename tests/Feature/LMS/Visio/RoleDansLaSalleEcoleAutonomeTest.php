<?php

declare(strict_types=1);

namespace Tests\Feature\LMS\Visio;

use App\Enums\ConsentPurpose;
use App\Models\Institution;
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
 * #1884 — le rôle que le jeton d'une salle donne à chaque compte d'une école AUTONOME, sous vrai jeton porteur.
 *
 * Le test de bout en bout du 12/12 a montré l'insigne de modérateur sur la vignette d'un élève. La cause était
 * dans la pile visio : jicofo, avec son authentification active, rend « owner » tout porteur de jeton
 * (docs/ops/visio-roles.md). Le jeton du LMS, lui, disait juste. Ce test fige ce que le LMS doit continuer à
 * dire. Seuls l'enseignant propriétaire et la gestion reçoivent `moderator: "true"`. Un élève reçoit "false",
 * un enseignant qui n'est pas propriétaire ne reçoit aucun jeton. Le droit d'enregistrer rendu à l'interface
 * (`can_manage_recording`) est une autre question (#1918) : seul l'enseignant propriétaire l'a.
 *
 * Il couvre ce que la garde existante laisse dans l'ombre : école autonome (séance locale, classe locale,
 * aucun identifiant KLASSCI) et jeton porteur réel (`asTenant`, et non `Sanctum::actingAs`). Le tenant est
 * donc résolu comme en production.
 */
final class RoleDansLaSalleEcoleAutonomeTest extends TestCase
{
    use ActsAsTenantUser;
    use BuildsVisioSeanceLocale;
    use RefreshDatabase;

    /** Valeur fictive, et son nom le dit : le contrat de NoHardcodedSecretsTest. */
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

    public function test_un_eleve_de_la_classe_entre_sans_le_role_de_moderation(): void
    {
        $seance = $this->seanceLocaleActive($this->compte('teacher'));

        $this->assertRoleDansLaSalle($this->rejoindre($seance, $this->eleveDe($this->classe)), false, false);
    }

    public function test_l_enseignant_auteur_de_la_seance_entre_moderateur(): void
    {
        $auteur = $this->compte('teacher');

        $this->assertRoleDansLaSalle($this->rejoindre($this->seanceLocaleActive($auteur), $auteur), true, true);
    }

    public function test_un_coordinateur_de_l_ecole_entre_moderateur(): void
    {
        $seance = $this->seanceLocaleActive($this->compte('teacher'));

        // #1926 : la gestion modère avec sa Captation (sans elle, `member` : LeStatutDeModerateurEstExpliciteTest).
        $this->assertRoleDansLaSalle($this->rejoindre($seance, $this->avecCaptation($this->compte('coordinator'))), true, false);
    }

    public function test_un_admin_de_l_ecole_entre_moderateur(): void
    {
        $seance = $this->seanceLocaleActive($this->compte('teacher'));

        $this->assertRoleDansLaSalle($this->rejoindre($seance, $this->avecCaptation($this->compte('admin'))), true, false);
    }

    public function test_un_enseignant_qui_n_est_pas_l_auteur_n_obtient_aucun_jeton(): void
    {
        $seance = $this->seanceLocaleActive($this->compte('teacher'));

        $reponse = $this->rejoindre($seance, $this->compte('teacher'))->assertForbidden();

        self::assertNull($reponse->json('data.visio_token'));
    }

    /** Deux établissements (§1.3) : la gestion d'une autre école ne trouve pas la séance, et n'a aucun jeton. */
    public function test_le_coordinateur_d_une_autre_ecole_n_obtient_aucun_jeton(): void
    {
        $seance = $this->seanceLocaleActive($this->compte('teacher'));
        $autreEcole = Institution::factory()->standalone()->create();

        $reponse = $this->rejoindre($seance, $this->compte('coordinator', $autreEcole))->assertNotFound();

        self::assertNull($reponse->json('data.visio_token'));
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

    /**
     * Le claim que prosody lit (une CHAÎNE, `VisioAccessTokenIssuer`), et le droit d'enregistrer rendu à
     * l'interface, qui suit `recording/start` et non le statut de modérateur (#1918).
     *
     * @param  TestResponse<Response>  $reponse
     */
    private function assertRoleDansLaSalle(TestResponse $reponse, bool $moderateur, bool $enregistre): void
    {
        $reponse->assertOk()->assertJsonPath('data.visio_token_available', true);

        $claims = $this->claims((string) $reponse->json('data.visio_token'));

        self::assertSame($moderateur ? 'true' : 'false', $claims['context']['user']['moderator']);
        self::assertSame($enregistre, $reponse->json('data.can_manage_recording'));
    }

    /**
     * Les claims d'un jeton dont la signature tient : sans elle, prosody le rejetterait sans message.
     *
     * @return array{context: array{user: array{moderator: string}}}
     */
    private function claims(string $jeton): array
    {
        $parties = explode('.', $jeton);
        self::assertCount(3, $parties, "Jeton mal formé : {$jeton}");

        $hmac = hash_hmac('sha256', $parties[0].'.'.$parties[1], self::SECRET, true);
        $signature = rtrim(strtr(base64_encode($hmac), '+/', '-_'), '=');
        self::assertSame($signature, $parties[2], 'Signature invalide.');

        $claims = json_decode((string) base64_decode(strtr($parties[1], '-_', '+/'), true), true);
        self::assertIsArray($claims);

        /** @var array{context: array{user: array{moderator: string}}} $claims */
        return $claims;
    }
}
