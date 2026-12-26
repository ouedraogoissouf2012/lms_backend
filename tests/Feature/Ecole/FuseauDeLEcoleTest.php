<?php

declare(strict_types=1);

namespace Tests\Feature\Ecole;

use App\Enums\FuseauHoraire;
use App\Enums\InstitutionMode;
use App\Models\AuditLog;
use App\Models\Institution;
use App\Models\User;
use App\Services\Ecole\FuseauDeLEcole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\ActsAsTenantUser;
use Tests\Concerns\BuildsEcoleIndependante;
use Tests\Concerns\ValidatesAgainstOpenApi;
use Tests\TestCase;

/**
 * lms#1936 (R3, décision P10) : le fuseau horaire de l'école, `GET|PUT /api/lms/ecole/fuseau`. Une liste FERMÉE
 * (GMT, Abidjan, par défaut ; GMT+1, Lagos), rangée sous `institutions.settings.fuseau`. Les heures des rappels et de
 * la fiche de classe s'y afficheront. L'administration le règle, le coordinateur le consulte ; les deux volets.
 */
final class FuseauDeLEcoleTest extends TestCase
{
    use ActsAsTenantUser;
    use BuildsEcoleIndependante;
    use RefreshDatabase;
    use ValidatesAgainstOpenApi;

    private const CHEMIN = '/lms/ecole/fuseau';

    private const URL = '/api/lms/ecole/fuseau';

    /** @return array<string, array{InstitutionMode}> */
    public static function volets(): array
    {
        return ['école KLASSCI' => [InstitutionMode::Klassci], 'école autonome' => [InstitutionMode::Standalone]];
    }

    #[DataProvider('volets')]
    public function test_l_admin_lit_gmt_par_defaut_puis_regle_gmt_plus_un_sans_perdre_ses_autres_reglages(InstitutionMode $volet): void
    {
        $ecole = $this->ecole($volet);
        $ecole->forceFill(['settings' => ['seuil_reussite' => 12, 'rappels' => ['actifs' => false]]])->save();
        $admin = $this->membre($ecole, $volet === InstitutionMode::Klassci ? 'superAdmin' : 'admin');

        $this->lire($admin)->assertOk()->assertJsonPath('data', ['zone' => 'Africa/Abidjan']);
        $this->regler($admin, ['zone' => 'Africa/Lagos'])->assertOk()->assertJsonPath('data', ['zone' => 'Africa/Lagos']);
        $this->lire($admin)->assertOk()->assertJsonPath('data', ['zone' => 'Africa/Lagos']);

        self::assertEquals(
            ['seuil_reussite' => 12, 'rappels' => ['actifs' => false], 'fuseau' => ['zone' => 'Africa/Lagos']],
            Institution::query()->findOrFail($ecole->id)->settings,
        );
        $journal = AuditLog::query()->where('action', 'fuseau_settings_updated')->sole();
        self::assertSame($admin->id, $journal->user_id);
        self::assertEquals(['avant' => ['zone' => 'Africa/Abidjan'], 'apres' => ['zone' => 'Africa/Lagos']], $journal->after);
    }

    public function test_un_fuseau_hors_liste_ou_absent_est_refuse_et_rien_n_est_ecrit(): void
    {
        $ecole = $this->ecole();
        $admin = $this->membre($ecole, 'admin');
        $avant = Institution::query()->findOrFail($ecole->id)->settings;

        foreach ([['zone' => 'Europe/Paris'], ['zone' => 'GMT+1'], ['zone' => ''], ['zone' => 1], []] as $saisie) {
            $this->regler($admin, $saisie)->assertUnprocessable();
        }

        self::assertEquals($avant, Institution::query()->findOrFail($ecole->id)->settings);
        self::assertSame(0, AuditLog::query()->where('action', 'fuseau_settings_updated')->count());
    }

    /** Une zone stockée hors liste retombe sur GMT ; le service rend une zone que PHP connaît. */
    public function test_une_zone_stockee_hors_liste_retombe_sur_gmt_et_le_service_la_rend_utilisable(): void
    {
        $ecole = $this->ecole();
        $ecole->forceFill(['settings' => ['fuseau' => ['zone' => 'Europe/Paris']]])->save();

        $this->lire($this->membre($ecole, 'admin'))->assertOk()->assertJsonPath('data', ['zone' => 'Africa/Abidjan']);
        self::assertSame(FuseauHoraire::Gmt, FuseauDeLEcole::deLEcole($ecole->id)->zone);
        self::assertSame('Africa/Lagos', FuseauHoraire::GmtPlusUn->tz()->getName());
        self::assertSame(3600, FuseauHoraire::GmtPlusUn->tz()->getOffset(new \DateTimeImmutable('2027-01-21 10:00:00')));
        self::assertSame(0, FuseauHoraire::Gmt->tz()->getOffset(new \DateTimeImmutable('2027-07-21 10:00:00')));
    }

    public function test_le_fuseau_d_une_ecole_est_sans_effet_sur_une_autre(): void
    {
        $reglee = $this->ecole(InstitutionMode::Klassci);
        $autre = $this->ecole();

        $this->regler($this->membre($reglee, 'superAdmin'), ['zone' => 'Africa/Lagos'])->assertOk();

        $this->lire($this->membre($autre, 'admin'))->assertOk()->assertJsonPath('data', ['zone' => 'Africa/Abidjan']);
        self::assertSame(FuseauHoraire::GmtPlusUn, FuseauDeLEcole::deLEcole($reglee->id)->zone);
        self::assertSame(FuseauHoraire::Gmt, FuseauDeLEcole::deLEcole($autre->id)->zone);
    }

    #[DataProvider('volets')]
    public function test_le_coordinateur_consulte_sans_regler_et_le_reste_de_l_ecole_n_y_a_pas_acces(InstitutionMode $volet): void
    {
        $ecole = $this->ecole($volet);

        $coordinateur = $this->membre($ecole, 'coordinateur');
        $this->lire($coordinateur)->assertOk()->assertJsonPath('data', ['zone' => 'Africa/Abidjan']);
        $this->regler($coordinateur, ['zone' => 'Africa/Lagos'])->assertForbidden();

        foreach (['enseignant', 'etudiant'] as $role) {
            $membre = $this->membre($ecole, $role);
            $this->lire($membre)->assertForbidden();
            $this->regler($membre, ['zone' => 'Africa/Lagos'])->assertForbidden();
        }
        $this->anonyme()->getJson(self::URL)->assertUnauthorized();

        self::assertSame(FuseauHoraire::Gmt, FuseauDeLEcole::deLEcole($ecole->id)->zone);
    }

    private function lire(User $lecteur): TestResponse
    {
        $reponse = $this->asTenant($lecteur)->getJson(self::URL);
        $this->assertMatchesOpenApiResponse($reponse, self::CHEMIN, 'get');

        return $reponse;
    }

    /** @param  array<string, mixed>  $saisie */
    private function regler(User $auteur, array $saisie): TestResponse
    {
        $reponse = $this->asTenant($auteur)->putJson(self::URL, $saisie);
        $this->assertMatchesOpenApiResponse($reponse, self::CHEMIN, 'put');

        return $reponse;
    }
}
