<?php

declare(strict_types=1);

namespace Tests\Feature\Suivi;

use App\Models\AuditLog;
use App\Models\Institution;
use App\Models\User;
use App\Services\Attendances\Presence\ReglagesDeLaPresence;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\ActsAsTenantUser;
use Tests\Concerns\BuildsEcoleIndependante;
use Tests\Concerns\ValidatesAgainstOpenApi;
use Tests\TestCase;

/**
 * #1885 : le seuil de présence par le temps en visio, réglé par l'administration de l'école
 * (`GET|PUT /api/lms/suivi/presence/reglages`). Rangé dans `institutions.settings.presence`, sans toucher aux autres
 * réglages, et sans effet sur une autre école. Vraie route, vrai jeton.
 */
final class ReglagesDeLaPresenceTest extends TestCase
{
    use ActsAsTenantUser;
    use BuildsEcoleIndependante;
    use RefreshDatabase;
    use ValidatesAgainstOpenApi;

    private const CHEMIN = '/lms/suivi/presence/reglages';

    private const URL = '/api/lms/suivi/presence/reglages';

    public function test_l_admin_lit_le_defaut_puis_regle_son_seuil_sans_perdre_ses_autres_reglages(): void
    {
        $ecole = $this->ecole();
        $ecole->forceFill(['settings' => ['seuil_reussite' => 12, 'decrochage' => ['remises_manquees' => 3]]])->save();
        $admin = $this->membre($ecole, 'admin');

        $this->lire($admin)->assertOk()->assertJsonPath('data', ['seuil_pourcentage' => 50]);
        $this->regler($admin, ['seuil_pourcentage' => 75])->assertOk()->assertJsonPath('data', ['seuil_pourcentage' => 75]);
        $this->lire($admin)->assertOk()->assertJsonPath('data', ['seuil_pourcentage' => 75]);

        // assertEquals : une colonne JSON de MySQL ne garde pas l'ordre des clés.
        self::assertEquals(
            ['seuil_reussite' => 12, 'decrochage' => ['remises_manquees' => 3], 'presence' => ['seuil_pourcentage' => 75]],
            Institution::query()->findOrFail($ecole->id)->settings,
        );
        $journal = AuditLog::query()->where('action', 'presence_settings_updated')->sole();
        self::assertSame($admin->id, $journal->user_id);
        self::assertEquals(['avant' => ['seuil_pourcentage' => 50], 'apres' => ['seuil_pourcentage' => 75]], $journal->after);
    }

    /** Le seuil d'une école ne change rien pour une autre. */
    public function test_le_seuil_d_une_ecole_est_sans_effet_sur_une_autre(): void
    {
        $reglee = $this->ecole();
        $autre = $this->ecole();

        $this->regler($this->membre($reglee, 'admin'), ['seuil_pourcentage' => 80])->assertOk();

        $this->lire($this->membre($autre, 'admin'))->assertOk()->assertJsonPath('data.seuil_pourcentage', 50);
        self::assertSame(80, ReglagesDeLaPresence::deLEcole($reglee->id)->seuilPourcentage);
        self::assertSame(50, ReglagesDeLaPresence::deLEcole($autre->id)->seuilPourcentage);
    }

    public function test_un_seuil_hors_bornes_ou_absent_est_refuse_et_rien_n_est_ecrit(): void
    {
        $ecole = $this->ecole();
        $admin = $this->membre($ecole, 'admin');
        $avant = Institution::query()->findOrFail($ecole->id)->settings;

        foreach ([['seuil_pourcentage' => 0], ['seuil_pourcentage' => 101], [], ['seuil_pourcentage' => 'moitie']] as $saisie) {
            $this->regler($admin, $saisie)->assertUnprocessable();
        }

        self::assertEquals($avant, Institution::query()->findOrFail($ecole->id)->settings);
        self::assertSame(0, AuditLog::query()->where('action', 'presence_settings_updated')->count());
    }

    /** Une valeur stockée hors bornes (écrite à la main, ou par une version future) retombe sur le défaut. */
    public function test_une_valeur_stockee_hors_bornes_retombe_sur_le_defaut(): void
    {
        $ecole = $this->ecole();
        $ecole->forceFill(['settings' => ['presence' => ['seuil_pourcentage' => 250]]])->save();

        $this->lire($this->membre($ecole, 'admin'))->assertOk()->assertJsonPath('data.seuil_pourcentage', 50);
    }

    public function test_ni_le_coordinateur_ni_l_enseignant_ne_reglent_le_seuil(): void
    {
        $ecole = $this->ecole();

        foreach (['coordinateur', 'enseignant', 'etudiant'] as $role) {
            $membre = $this->membre($ecole, $role);
            $this->lire($membre)->assertForbidden();
            $this->regler($membre, ['seuil_pourcentage' => 60])->assertForbidden();
        }
        $this->anonyme()->getJson(self::URL)->assertUnauthorized();
    }

    private function lire(User $lecteur): TestResponse
    {
        $reponse = $this->asTenant($lecteur)->getJson(self::URL);
        $this->assertMatchesOpenApiResponse($reponse, self::CHEMIN, 'get');

        return $reponse;
    }

    /** @param  array<string, mixed>  $seuil */
    private function regler(User $auteur, array $seuil): TestResponse
    {
        $reponse = $this->asTenant($auteur)->putJson(self::URL, $seuil);
        $this->assertMatchesOpenApiResponse($reponse, self::CHEMIN, 'put');

        return $reponse;
    }
}
