<?php

declare(strict_types=1);

namespace Tests\Feature\Classe\Fiche;

use App\Enums\InstitutionMode;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\ActsAsTenantUser;
use Tests\Concerns\BuildsEcoleIndependante;
use Tests\Concerns\ConstruitUneFicheDeClasse;
use Tests\Concerns\ValidatesAgainstOpenApi;
use Tests\TestCase;

/**
 * frontend_lms#913 (F2) : qui lit la fiche d'une classe (`GET /api/lms/classes/{classe}/programme`), et les classes
 * de l'apprenant (`GET /api/lms/eleve/classes`), dans les deux volets, sous de vrais jetons Bearer. Deux écoles aux
 * mêmes libellés existent côte à côte.
 *
 * | Lecteur | Réponse |
 * |---|---|
 * | gestion | 200, `lecteur: gestion` |
 * | enseignant de la classe | 200, `lecteur: formateur` |
 * | apprenant inscrit et actif | 200, `lecteur: apprenant` |
 * | autre compte de l'école | 403 |
 * | autre école | 404 |
 * | supradmin | 403 |
 */
final class LaFicheDeClasseSOuvreASesLecteursTest extends TestCase
{
    use ActsAsTenantUser;
    use BuildsEcoleIndependante;
    use ConstruitUneFicheDeClasse;
    use RefreshDatabase;
    use ValidatesAgainstOpenApi;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2027-01-19 09:20:00', 'UTC'));
        $this->disableKlassciMiddleware();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @return iterable<string, array{InstitutionMode}> */
    public static function volets(): iterable
    {
        yield 'école du LMS' => [InstitutionMode::Standalone];
        yield 'école KLASSCI' => [InstitutionMode::Klassci];
    }

    #[DataProvider('volets')]
    public function test_la_gestion_l_enseignant_et_l_apprenant_de_la_classe_la_lisent(InstitutionMode $volet): void
    {
        $scene = $this->classeAuProgramme($volet);
        $this->classeAuProgramme($volet);

        $this->fiche($scene['coordinateur'], $scene['route'])->assertOk()->assertJsonPath('data.lecteur', 'gestion')
            ->assertJsonPath('data.classe', ['id' => $scene['route'], 'libelle' => 'Terminale D2', 'effectif' => 1]);
        $this->fiche($this->membre($scene['ecole'], 'admin'), $scene['route'])->assertOk()->assertJsonPath('data.lecteur', 'gestion');
        $this->fiche($scene['formateur'], $scene['route'])->assertOk()->assertJsonPath('data.lecteur', 'formateur');
        $this->fiche($scene['apprenant'], $scene['route'])->assertOk()->assertJsonPath('data.lecteur', 'apprenant');
    }

    #[DataProvider('volets')]
    public function test_un_autre_compte_de_l_ecole_est_refuse(InstitutionMode $volet): void
    {
        $scene = $this->classeAuProgramme($volet);
        $voisine = $this->classeAuProgramme($volet);

        $this->fiche($this->membre($scene['ecole'], 'enseignant'), $scene['route'])->assertForbidden()->assertJsonPath('reason', 'class_not_taught');
        $this->fiche($this->membre($scene['ecole'], 'etudiant'), $scene['route'])->assertForbidden()->assertJsonPath('reason', 'not_in_class');
        // L'enseignant et l'apprenant de la classe homonyme d'une autre école ne sont pas ceux de celle-ci.
        $this->fiche($voisine['formateur'], $voisine['route'])->assertOk();
        $this->fiche($scene['formateur'], $scene['route'])->assertOk();
    }

    public function test_un_apprenant_dont_l_inscription_n_est_pas_active_est_refuse(): void
    {
        $scene = $this->classeAuProgramme(InstitutionMode::Standalone);
        $parti = $this->apprenantDe($scene, 'abandonne');

        $this->fiche($parti, $scene['route'])->assertForbidden()->assertJsonPath('reason', 'not_in_class');
    }

    #[DataProvider('volets')]
    public function test_une_autre_ecole_aux_memes_libelles_ne_la_trouve_pas(InstitutionMode $volet): void
    {
        $scene = $this->classeAuProgramme($volet);
        $autre = $this->classeAuProgramme($volet);

        $this->fiche($autre['coordinateur'], $scene['route'])->assertNotFound()->assertJsonPath('reason', 'class_out_of_scope');
        $this->fiche($autre['apprenant'], $scene['route'])->assertNotFound()->assertJsonPath('reason', 'class_out_of_scope');
    }

    public function test_le_supradmin_et_l_anonyme_n_y_entrent_pas(): void
    {
        $scene = $this->classeAuProgramme(InstitutionMode::Standalone);
        $supradmin = User::factory()->create(['institution_id' => null, 'role' => 'supradmin']);

        $this->fiche($supradmin, $scene['route'])->assertForbidden();
        $this->anonyme()->getJson('/api/lms/classes/'.$scene['route'].'/programme')->assertUnauthorized();
        $this->anonyme()->getJson('/api/lms/eleve/classes')->assertUnauthorized();
    }

    /** Deux écoles de deux volets, servies l'une après l'autre dans le même processus : chacune par sa source. */
    public function test_deux_ecoles_de_deux_volets_sont_servies_chacune_par_la_sienne(): void
    {
        $locale = $this->classeAuProgramme(InstitutionMode::Standalone);
        $klassci = $this->classeAuProgramme(InstitutionMode::Klassci);

        $this->fiche($locale['apprenant'], $locale['route'])->assertOk()->assertJsonPath('data.classe.id', $locale['route']);
        $this->fiche($klassci['apprenant'], $klassci['route'])->assertOk()->assertJsonPath('data.classe.id', $klassci['route']);
        $this->mesClasses($locale['apprenant'])->assertOk()->assertJsonPath('data', [['id' => $locale['route'], 'libelle' => 'Terminale D2']]);
        $this->mesClasses($klassci['apprenant'])->assertOk()->assertJsonPath('data', [['id' => $klassci['route'], 'libelle' => 'Terminale D2']]);
    }

    #[DataProvider('volets')]
    public function test_l_apprenant_lit_ses_classes_par_l_identifiant_que_la_fiche_accepte(InstitutionMode $volet): void
    {
        $scene = $this->classeAuProgramme($volet);
        $this->classeAuProgramme($volet);
        $this->classeAuProgramme($volet, 'Première D3');

        $this->mesClasses($scene['apprenant'])->assertOk()->assertJsonPath('data', [['id' => $scene['route'], 'libelle' => 'Terminale D2']]);
        $this->fiche($scene['apprenant'], $scene['route'])->assertOk();
    }

    #[DataProvider('volets')]
    public function test_un_compte_qui_n_est_pas_apprenant_n_a_pas_de_classes_d_apprenant(InstitutionMode $volet): void
    {
        $scene = $this->classeAuProgramme($volet);

        $this->mesClasses($scene['formateur'])->assertForbidden()->assertJsonPath('reason', 'not_a_student');
        $this->mesClasses($scene['coordinateur'])->assertForbidden()->assertJsonPath('reason', 'not_a_student');
    }

    private function mesClasses(User $lecteur): TestResponse
    {
        $reponse = $this->asTenant($lecteur)->getJson('/api/lms/eleve/classes');
        $this->assertMatchesOpenApiResponse($reponse, '/lms/eleve/classes', 'get');

        return $reponse;
    }
}
