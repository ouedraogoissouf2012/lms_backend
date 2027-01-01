<?php

declare(strict_types=1);

namespace Tests\Feature\Classe\Synthese;

use App\Enums\InstitutionMode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Tests\Concerns\ActsAsTenantUser;
use Tests\Concerns\BuildsEcoleIndependante;
use Tests\Concerns\ConstruitLaSyntheseDesClasses;
use Tests\Concerns\ConstruitUneFicheDeClasse;
use Tests\Concerns\PoseDesChiffresDeFiche;
use Tests\Concerns\ValidatesAgainstOpenApi;
use Tests\TestCase;

/**
 * frontend_lms#913 (F4b) : la synthèse dans une école KLASSCI. Les classes et les séances se désignent par leur
 * identité KLASSCI ; le LMS n'y lit aucune présence (Q1 de #1683) : taux, absents et absents ayant ouvert valent
 * `null`, comme en F4a, et les ouvertures restent. Une école jumelle porte la MÊME identité de classe.
 */
final class LaSyntheseDUneEcoleKlassciTest extends TestCase
{
    use ActsAsTenantUser;
    use BuildsEcoleIndependante;
    use ConstruitLaSyntheseDesClasses;
    use ConstruitUneFicheDeClasse;
    use PoseDesChiffresDeFiche;
    use RefreshDatabase;
    use ValidatesAgainstOpenApi;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2027-01-19 09:20:00', 'UTC'));
        $this->disableKlassciMiddleware();
        Cache::flush();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_l_enseignant_lit_ses_classes_et_leurs_ouvertures_sans_presence(): void
    {
        $s = $this->classeAuProgramme(InstitutionMode::Klassci);
        $jumelle = $this->classeAuProgramme(InstitutionMode::Klassci, 'Terminale D2', (int) $s['classe']->klassci_id);
        $premiere = $this->autreClasseDe($s, 'Première D3');
        $bakary = $this->apprenantDe($s);

        $suites = $this->seanceAuProgramme($s, 'Suites', '2027-01-12 08:00', '2027-01-12 10:00');
        $chapitre = $this->enregistrementDe($s, $suites, 'disponible');
        $this->presence($suites, $s['apprenant'], 'present', 'connected');
        foreach ([$s['apprenant'], $bakary, $premiere['apprenant']] as $compte) {
            $this->ouverture($chapitre, $compte, '2027-01-13 10:00');
        }
        $this->seanceAuProgramme($s, 'Chimie', '2027-01-14 08:00', '2027-01-14 10:00', ['klassci_enseignant_id' => (int) $s['formateur']->klassci_enseignant_id + 97]);
        $this->seanceAuProgramme($s, 'Permanence', '2027-01-15 08:00', '2027-01-15 10:00', ['facultative' => true]);

        $autre = $this->seanceAuProgramme($jumelle, 'Suites', '2027-01-12 08:00', '2027-01-12 10:00');
        $this->ouverture($this->enregistrementDe($jumelle, $autre, 'disponible'), $jumelle['apprenant'], '2027-01-13 10:00');

        self::assertSame([
            ['id' => $premiere['route'], 'libelle' => 'Première D3', 'effectif' => 1, 'seances' => 0, 'presence_moyenne' => null, 'absents' => null, 'absents_ayant_ouvert' => null, 'ouvertures' => 0],
            ['id' => $s['route'], 'libelle' => 'Terminale D2', 'effectif' => 2, 'seances' => 1, 'presence_moyenne' => null, 'absents' => null, 'absents_ayant_ouvert' => null, 'ouvertures' => 2],
        ], $this->synthese($s['formateur'], '?du=2027-01-11&au=2027-01-24')->assertOk()->json('data'));
        self::assertSame(
            [['id' => $jumelle['route'], 'libelle' => 'Terminale D2', 'effectif' => 1, 'seances' => 1, 'presence_moyenne' => null, 'absents' => null, 'absents_ayant_ouvert' => null, 'ouvertures' => 1]],
            $this->synthese($jumelle['formateur'], '?du=2027-01-11&au=2027-01-24')->assertOk()->json('data'),
        );
    }

    public function test_la_gestion_d_une_ecole_klassci_est_refusee(): void
    {
        $s = $this->classeAuProgramme(InstitutionMode::Klassci);

        $this->synthese($s['coordinateur'])->assertForbidden()->assertJsonPath('reason', 'not_a_teacher');
        $this->synthese($s['apprenant'])->assertForbidden()->assertJsonPath('reason', 'not_a_teacher');
    }
}
