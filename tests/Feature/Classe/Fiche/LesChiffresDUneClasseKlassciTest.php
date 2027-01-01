<?php

declare(strict_types=1);

namespace Tests\Feature\Classe\Fiche;

use App\Enums\InstitutionMode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Tests\Concerns\ActsAsTenantUser;
use Tests\Concerns\BuildsEcoleIndependante;
use Tests\Concerns\ConstruitUneFicheDeClasse;
use Tests\Concerns\PoseDesChiffresDeFiche;
use Tests\Concerns\ValidatesAgainstOpenApi;
use Tests\TestCase;

/**
 * frontend_lms#913 (F4a) : les chiffres de la fiche dans une école KLASSCI. Le LMS n'y lit aucune présence (Q1 de
 * #1683) : ni présents ni absents ; les ouvertures, les rappels et les copies restent, propres à la classe. La
 * propriété d'une séance et d'une évaluation passe par l'identité KLASSCI de l'enseignant. Une école jumelle (même
 * identité de classe, même libellé) n'y entre pas.
 */
final class LesChiffresDUneClasseKlassciTest extends TestCase
{
    use ActsAsTenantUser;
    use BuildsEcoleIndependante;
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

    public function test_l_enseignant_lit_ouvertures_rappels_et_copies_sans_presence(): void
    {
        $scene = $this->scene();
        $reponse = $this->fiche($scene['formateur'], $scene['route'], '?du=2027-01-11&au=2027-01-24')->assertOk()->assertJsonPath('data.lecteur', 'formateur');
        $seances = $this->parTitre($reponse, 'seances');

        self::assertSame(['effectif' => 2, 'connectes' => null, 'presents' => null, 'absents' => null, 'ouvert_par' => 1, 'rappels' => [
            'destinataires' => 1, 'coupes' => 1, 'envois' => [['palier_minutes' => 60, 'envoye_le' => '2027-01-12T07:00:00+00:00']],
        ]], $seances['Suites']['chiffres']);
        self::assertNull($seances['Chimie']['chiffres'], 'la séance d\'un collègue (autre identité KLASSCI)');
        self::assertSame(['effectif' => 2, 'rendus' => 1, 'a_corriger' => 0, 'moyenne_sur_20' => 14.5], $this->parTitre($reponse, 'evaluations')['Devoir 1']['chiffres']);
    }

    public function test_la_gestion_lit_aussi_les_seances_des_collegues(): void
    {
        $scene = $this->scene();
        $seances = $this->parTitre($this->fiche($scene['coordinateur'], $scene['route'], '?du=2027-01-11&au=2027-01-24')->assertOk(), 'seances');

        self::assertSame(2, $seances['Chimie']['chiffres']['effectif']);
        self::assertNull($seances['Chimie']['chiffres']['presents']);
        self::assertSame(1, $seances['Suites']['chiffres']['ouvert_par']);
    }

    /** @return array<string, mixed> */
    private function scene(): array
    {
        $s = $this->classeAuProgramme(InstitutionMode::Klassci);
        $jumelle = $this->classeAuProgramme(InstitutionMode::Klassci, 'Terminale D2', (int) $s['classe']->klassci_id);
        $bakary = $this->apprenantDe($s);

        $suites = $this->seanceAuProgramme($s, 'Suites', '2027-01-12 08:00', '2027-01-12 10:00');
        $chapitre = $this->enregistrementDe($s, $suites, 'disponible');
        $this->presence($suites, $s['apprenant'], null, 'connected');
        $this->ouverture($chapitre, $s['apprenant'], '2027-01-12 12:00');
        $this->rappel($suites, $s['apprenant'], 60, 'envoye', '2027-01-12 07:00');
        $this->rappel($suites, $jumelle['apprenant'], 60, 'envoye', '2027-01-12 06:00', $jumelle['ecole']->id);
        $this->rappelsCoupes($bakary);
        $this->rappelsCoupes($jumelle['apprenant']);

        $this->seanceAuProgramme($s, 'Chimie', '2027-01-14 08:00', '2027-01-14 10:00', ['klassci_enseignant_id' => (int) $s['formateur']->klassci_enseignant_id + 97]);

        $devoir = $this->evaluationAuProgramme($s, 'Devoir 1', '2027-01-12 08:00', ['klassci_enseignant_id' => $s['formateur']->klassci_enseignant_id]);
        $this->copieDe($devoir, $s['apprenant'], 'corrige', ['note_sur_20' => 14.5]);
        $this->copieDe($devoir, $jumelle['apprenant'], 'soumis', ['institution_id' => $jumelle['ecole']->id]);

        return $s;
    }
}
