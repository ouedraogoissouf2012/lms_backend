<?php

declare(strict_types=1);

namespace Tests\Feature\Classe\Fiche;

use App\Enums\InstitutionMode;
use App\Models\Seance;
use App\Models\User;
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
 * frontend_lms#913 (F4a) : les chiffres de la fiche, dans une école du LMS. L'enseignant de la classe les lit sur SES
 * séances et SES évaluations, la gestion sur toutes, l'apprenant jamais. Un jeu à résultat connu, sous un vrai jeton
 * Bearer, validé contre OpenAPI ; le bruit (un élève hors de la classe, le compte de l'enseignant, une école jumelle
 * aux mêmes libellés, un rappel en échec, une copie d'entraînement) n'est jamais compté.
 */
final class LesChiffresDeLaFicheTest extends TestCase
{
    use ActsAsTenantUser;
    use BuildsEcoleIndependante;
    use ConstruitUneFicheDeClasse;
    use PoseDesChiffresDeFiche;
    use RefreshDatabase;
    use ValidatesAgainstOpenApi;

    private const PLAGE = '?du=2027-01-11&au=2027-01-24';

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

    public function test_l_enseignant_lit_les_chiffres_de_ses_seules_seances(): void
    {
        $scene = $this->scene();
        $reponse = $this->fiche($scene['formateur'], $scene['route'], self::PLAGE)->assertOk()->assertJsonPath('data.lecteur', 'formateur');
        $seances = $this->parTitre($reponse, 'seances');

        self::assertSame(['effectif' => 5, 'connectes' => null, 'presents' => 2, 'absents' => [
            ['id' => $scene['chantal']->id, 'nom' => 'Chantal Yao', 'justifiee' => false, 'ouvert_le' => '2027-01-15T10:00:00+00:00'],
            ['id' => $scene['drissa']->id, 'nom' => 'Drissa Ouattara', 'justifiee' => true, 'ouvert_le' => null],
            ['id' => $scene['emma']->id, 'nom' => 'Emma Diallo', 'justifiee' => false, 'ouvert_le' => null],
        ], 'ouvert_par' => 2, 'rappels' => ['destinataires' => 0, 'coupes' => 1, 'envois' => []]], $seances['Suites']['chiffres']);
        self::assertSame(1, $seances['Permanence']['chiffres']['presents']);
        self::assertNull($seances['Permanence']['chiffres']['absents'], 'une facultative manquée n\'est jamais une absence');
        self::assertNull($seances['Permanence']['chiffres']['ouvert_par']);
        self::assertSame('en_direct', $seances['Direct']['statut']);
        self::assertSame(2, $seances['Direct']['chiffres']['connectes']);
        self::assertNull($seances['Direct']['chiffres']['presents']);
        self::assertSame(['destinataires' => 2, 'coupes' => 1, 'envois' => [
            ['palier_minutes' => 1440, 'envoye_le' => '2027-01-19T08:00:00+00:00'],
        ]], $seances['Demain']['chiffres']['rappels']);
        self::assertNull($seances['Chimie']['chiffres'], 'la séance d\'un collègue, sans ses chiffres');

        $evaluations = $this->parTitre($reponse, 'evaluations');
        self::assertSame(['effectif' => 5, 'rendus' => 3, 'a_corriger' => 1, 'moyenne_sur_20' => 13.5], $evaluations['Devoir 1']['chiffres']);
        self::assertNull($evaluations['Chimie éval']['chiffres'], 'l\'évaluation d\'un collègue, sans ses chiffres');
    }

    public function test_la_gestion_lit_les_chiffres_de_toutes_les_seances(): void
    {
        $scene = $this->scene();
        $reponse = $this->fiche($scene['coordinateur'], $scene['route'], self::PLAGE)->assertOk()->assertJsonPath('data.lecteur', 'gestion');
        $seances = $this->parTitre($reponse, 'seances');

        self::assertSame(2, $seances['Suites']['chiffres']['presents']);
        self::assertSame(1, $seances['Chimie']['chiffres']['presents']);
        self::assertSame(['Bakary Koné', 'Chantal Yao', 'Drissa Ouattara', 'Emma Diallo'], array_column($seances['Chimie']['chiffres']['absents'], 'nom'));
        self::assertNull($seances['Chimie']['chiffres']['ouvert_par'], 'aucun enregistrement');
        self::assertSame(['effectif' => 5, 'rendus' => 1, 'a_corriger' => 0, 'moyenne_sur_20' => 10.5], $this->parTitre($reponse, 'evaluations')['Chimie éval']['chiffres']);
    }

    public function test_l_apprenant_ne_lit_aucun_chiffre(): void
    {
        $scene = $this->scene();
        $reponse = $this->fiche($scene['apprenant'], $scene['route'], self::PLAGE)->assertOk()->assertJsonPath('data.lecteur', 'apprenant');

        foreach (['seances', 'evaluations'] as $genre) {
            $lignes = $this->parTitre($reponse, $genre);
            self::assertNotEmpty($lignes);
            foreach ($lignes as $titre => $ligne) {
                self::assertArrayHasKey('chiffres', $ligne);
                self::assertNull($ligne['chiffres'], "$genre « $titre »");
            }
        }
    }

    public function test_l_enseignant_d_une_autre_classe_est_refuse(): void
    {
        $scene = $this->scene();

        $this->fiche($scene['collegue'], $scene['route'], self::PLAGE)->assertForbidden()->assertJsonPath('reason', 'class_not_taught');
    }

    /**
     * Cinq apprenants ; un élève de l'école hors de la classe, présent, qui ouvre et reçoit partout ; une école
     * jumelle aux mêmes libellés.
     *
     * @return array<string, mixed>
     */
    private function scene(): array
    {
        $jumelle = $this->classeAuProgramme(InstitutionMode::Standalone);
        $s = $this->classeAuProgramme(InstitutionMode::Standalone);
        $eleves = [
            'awa' => $this->nomme($s['apprenant'], 'Awa Traoré'),
            'bakary' => $this->nomme($this->apprenantDe($s), 'Bakary Koné'),
            'chantal' => $this->nomme($this->apprenantDe($s), 'Chantal Yao'),
            'drissa' => $this->nomme($this->apprenantDe($s), 'Drissa Ouattara'),
            'emma' => $this->nomme($this->apprenantDe($s), 'Emma Diallo'),
        ];
        $collegue = $this->membre($s['ecole'], 'enseignant');
        $intrus = $this->membre($s['ecole'], 'etudiant');
        $this->seancesDe($s, $eleves, $collegue, $intrus, $jumelle['apprenant']);
        $this->evaluationsDe($s, $eleves, $collegue, $intrus);

        return [...$s, ...$eleves, 'collegue' => $collegue];
    }

    /**
     * @param  array<string, mixed>  $s
     * @param  array<string, User>  $e
     */
    private function seancesDe(array $s, array $e, User $collegue, User $intrus, User $jumeau): void
    {
        $suites = $this->seanceAuProgramme($s, 'Suites', '2027-01-12 08:00', '2027-01-12 10:00');
        $chapitre = $this->enregistrementDe($s, $suites, 'disponible');
        $this->marques($suites, [[$e['awa'], null, 'connected'], [$e['bakary'], 'late', 'connected'], [$e['chantal'], 'absent', 'connected'], [$e['drissa'], 'excused', null], [$intrus, null, 'connected']]);
        $this->ouverture($chapitre, $e['awa'], '2027-01-12 12:00');
        $this->ouverture($chapitre, $e['chantal'], '2027-01-15 10:00');
        $this->ouverture($chapitre, $intrus, '2027-01-13 10:00');

        $permanence = $this->seanceAuProgramme($s, 'Permanence', '2027-01-13 14:00', '2027-01-13 15:00', ['facultative' => true]);
        $this->presence($permanence, $e['awa'], null, 'connected');
        $chimie = $this->seanceAuProgramme($s, 'Chimie', '2027-01-14 08:00', '2027-01-14 10:00', ['responsable_id' => $collegue->id, 'created_by' => $collegue->id]);
        $this->presence($chimie, $e['awa'], 'present', 'connected');

        $direct = $this->seanceAuProgramme($s, 'Direct', '2027-01-19 09:00', '2027-01-19 11:00', [
            'visio_enabled' => true, 'visio_active' => true, 'visio_started_at' => Carbon::parse('2027-01-19 09:02', 'UTC'),
        ]);
        $this->marques($direct, [[$e['awa'], null, 'connected'], [$e['bakary'], null, 'connected'], [$e['chantal'], null, 'disconnected'], [$s['formateur'], null, 'connected'], [$intrus, null, 'connected']]);

        $demain = $this->seanceAuProgramme($s, 'Demain', '2027-01-20 08:00', '2027-01-20 10:00');
        $this->rappel($demain, $e['awa'], 1440, 'envoye', '2027-01-19 08:00');
        $this->rappel($demain, $e['bakary'], 1440, 'envoye', '2027-01-19 08:01');
        $this->rappel($demain, $e['chantal'], 1440, 'echec', '2027-01-19 08:00');
        $this->rappel($demain, $s['formateur'], 1440, 'envoye', '2027-01-19 07:00');
        $this->rappel($demain, $intrus, 1440, 'envoye', '2027-01-19 07:00');
        $this->rappel($demain, $jumeau, 1440, 'envoye', '2027-01-19 07:00', $jumeau->institution_id);
        $this->rappelsCoupes($e['drissa']);
        $this->rappelsCoupes($intrus);
    }

    /**
     * @param  array<string, mixed>  $s
     * @param  array<string, User>  $e
     */
    private function evaluationsDe(array $s, array $e, User $collegue, User $intrus): void
    {
        $devoir = $this->evaluationAuProgramme($s, 'Devoir 1', '2027-01-12 08:00', ['enseignant_id' => $s['formateur']->id]);
        $this->copieDe($devoir, $e['awa'], 'corrige', ['note_sur_20' => 12]);
        $this->copieDe($devoir, $e['awa'], 'soumis', ['attempt' => 2]);
        $this->copieDe($devoir, $e['bakary'], 'corrige', ['note_sur_20' => 15]);
        $this->copieDe($devoir, $e['chantal'], 'soumis');
        $this->copieDe($devoir, $e['drissa'], 'soumis', ['feedback' => '[PRACTICE] entraînement']);
        $this->copieDe($devoir, $intrus, 'corrige', ['note_sur_20' => 2]);

        $chimie = $this->evaluationAuProgramme($s, 'Chimie éval', '2027-01-14 08:00', ['enseignant_id' => $collegue->id]);
        $this->copieDe($chimie, $e['awa'], 'corrige', ['note_sur_20' => 10.5]);
    }

    /** @param  list<array{0: User, 1: ?string, 2: ?string}>  $lignes */
    private function marques(Seance $seance, array $lignes): void
    {
        foreach ($lignes as [$compte, $marque, $statut]) {
            $this->presence($seance, $compte, $marque, $statut);
        }
    }
}
