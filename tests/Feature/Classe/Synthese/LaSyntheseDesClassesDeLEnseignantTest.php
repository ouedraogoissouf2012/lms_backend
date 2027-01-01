<?php

declare(strict_types=1);

namespace Tests\Feature\Classe\Synthese;

use App\Enums\InstitutionMode;
use App\Models\Seance;
use App\Models\User;
use App\Services\Attendances\Suivi\TauxDePresence;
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
 * frontend_lms#913 (F4b) : `GET /lms/enseignant/classes/synthese`, dans une école du LMS. Une ligne par classe de
 * l'enseignant (`classeIdsForTeacher`), sur SES séances terminées, non facultatives, de la fenêtre de chaque classe.
 * La présence moyenne est LA règle du taux ({@see TauxDePresence}) : une absence
 * justifiée n'entre pas au dénominateur. Un jeu à résultat connu, sous un vrai jeton Bearer, validé contre OpenAPI.
 *
 * Le bruit n'est jamais compté : un élève de l'école hors de ses classes, un élève d'une AUTRE de ses classes marqué
 * et ouvrant dans celle-ci, la séance d'un collègue, une facultative, une séance en direct, une école jumelle aux
 * mêmes libellés.
 */
final class LaSyntheseDesClassesDeLEnseignantTest extends TestCase
{
    use ActsAsTenantUser;
    use BuildsEcoleIndependante;
    use ConstruitLaSyntheseDesClasses;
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

    /**
     * Terminale D2 : 2 séances comptées ; 5 présences, 3 absences dont 1 justifiée : 5 ÷ (5 + 2) = 71 %. Première D3 :
     * 1 séance, 1 présent, 1 absent qui a ouvert : 50 %. Terminale D1 : aucune séance, aucun taux inventé.
     */
    public function test_l_enseignant_lit_une_ligne_par_classe(): void
    {
        $scene = $this->scene();

        self::assertSame([
            ['id' => $scene['premiere']['route'], 'libelle' => 'Première D3', 'effectif' => 2, 'seances' => 1, 'presence_moyenne' => 50, 'absents' => 1, 'absents_ayant_ouvert' => 1, 'ouvertures' => 1],
            ['id' => $scene['vide']['route'], 'libelle' => 'Terminale D1', 'effectif' => 1, 'seances' => 0, 'presence_moyenne' => null, 'absents' => 0, 'absents_ayant_ouvert' => 0, 'ouvertures' => 0],
            ['id' => $scene['route'], 'libelle' => 'Terminale D2', 'effectif' => 4, 'seances' => 2, 'presence_moyenne' => 71, 'absents' => 3, 'absents_ayant_ouvert' => 1, 'ouvertures' => 2],
        ], $this->synthese($scene['formateur'], self::PLAGE)->assertOk()->json('data'));
    }

    public function test_sans_plage_chaque_classe_lit_sa_propre_fenetre(): void
    {
        $scene = $this->scene();
        $lignes = $this->parLibelle($this->synthese($scene['formateur'])->assertOk());

        self::assertSame(['seances' => 0, 'presence_moyenne' => null, 'absents' => 0, 'absents_ayant_ouvert' => 0, 'ouvertures' => 0], array_slice($lignes['Première D3'], 3), 'sa sous-période commence le 18/01 : la séance du 13/01 en sort');
        self::assertSame(['seances' => 2, 'presence_moyenne' => 71, 'absents' => 3, 'absents_ayant_ouvert' => 1, 'ouvertures' => 2], array_slice($lignes['Terminale D2'], 3), 'sans période : 8 semaines avant');
    }

    public function test_chaque_enseignant_ne_lit_que_ses_classes(): void
    {
        $scene = $this->scene();

        $this->synthese($scene['collegue'], self::PLAGE)->assertOk()->assertExactJson(['success' => true, 'data' => []]);
        $jumelle = $this->synthese($scene['jumelle']['formateur'], self::PLAGE)->assertOk()->json('data');
        self::assertSame([['id' => $scene['jumelle']['route'], 'libelle' => 'Terminale D2', 'effectif' => 1, 'seances' => 1, 'presence_moyenne' => 100, 'absents' => 0, 'absents_ayant_ouvert' => 0, 'ouvertures' => 0]], $jumelle);
    }

    public function test_tout_autre_compte_que_l_enseignant_est_refuse(): void
    {
        $scene = $this->scene();

        foreach (['la gestion' => $scene['coordinateur'], 'l\'administration' => $this->membre($scene['ecole'], 'admin'), 'l\'apprenant' => $scene['apprenant']] as $qui => $compte) {
            $reponse = $this->synthese($compte, self::PLAGE);
            self::assertSame(403, $reponse->status(), $qui);
            self::assertSame('not_a_teacher', $reponse->json('reason'), $qui);
        }
        $this->synthese(User::factory()->create(['institution_id' => null, 'role' => 'supradmin']))->assertForbidden();
        $this->anonyme()->getJson('/api/lms/enseignant/classes/synthese')->assertUnauthorized();
    }

    public function test_la_plage_suit_les_regles_de_la_fiche(): void
    {
        $scene = $this->scene();

        $this->synthese($scene['formateur'], '?du=2027-01-11')->assertUnprocessable()->assertJsonValidationErrors('au');
        $this->synthese($scene['formateur'], '?du=2027-01-11&au=2027-01-04')->assertUnprocessable()->assertJsonValidationErrors('au');
        $this->synthese($scene['formateur'], '?du=2027-01-11&au=2027-12-31')->assertUnprocessable()->assertJsonValidationErrors('au');
    }

    /** @return array<string, mixed> */
    private function scene(): array
    {
        $jumelle = $this->classeAuProgramme(InstitutionMode::Standalone);
        $this->presence($this->seanceAuProgramme($jumelle, 'Suites', '2027-01-12 08:00', '2027-01-12 10:00'), $jumelle['apprenant'], 'present', 'connected');

        $s = $this->classeAuProgramme(InstitutionMode::Standalone);
        $premiere = $this->autreClasseDe($s, 'Première D3');
        $vide = $this->autreClasseDe($s, 'Terminale D1');
        $this->sousPeriodeDe($premiere, '2027-01-18', '2027-02-28');
        $nonEnseignee = ['classe' => $this->classe($s['ecole'], 'Seconde A'), 'klassci' => false] + $s;
        $this->seanceAuProgramme($nonEnseignee, 'Hors de ses classes', '2027-01-12 14:00', '2027-01-12 16:00');

        $e = [
            'awa' => $s['apprenant'], 'bakary' => $this->apprenantDe($s), 'chantal' => $this->apprenantDe($s), 'drissa' => $this->apprenantDe($s),
            'fatou' => $premiere['apprenant'], 'gervais' => $this->apprenantDe($premiere), 'intrus' => $this->membre($s['ecole'], 'etudiant'),
        ];
        $collegue = $this->membre($s['ecole'], 'enseignant');
        $this->seancesDeTerminaleD2($s, $e, $collegue);
        $this->seancesDePremiereD3($premiere, $e);

        return [...$s, 'premiere' => $premiere, 'vide' => $vide, 'collegue' => $collegue, 'jumelle' => $jumelle];
    }

    /**
     * @param  array<string, mixed>  $s
     * @param  array<string, User>  $e
     */
    private function seancesDeTerminaleD2(array $s, array $e, User $collegue): void
    {
        $suites = $this->seanceAuProgramme($s, 'Suites', '2027-01-12 08:00', '2027-01-12 10:00');
        $chapitre = $this->enregistrementDe($s, $suites, 'disponible');
        $this->marques($suites, [[$e['awa'], null, 'connected'], [$e['bakary'], 'late', 'connected'], [$e['chantal'], 'absent', 'connected'], [$e['drissa'], 'excused', null], [$e['intrus'], null, 'connected'], [$e['fatou'], 'present', 'connected']]);
        foreach (['awa', 'chantal', 'intrus', 'fatou'] as $qui) {
            $this->ouverture($chapitre, $e[$qui], '2027-01-13 10:00');
        }

        $limites = $this->seanceAuProgramme($s, 'Limites', '2027-01-14 08:00', '2027-01-14 10:00');
        $this->marques($limites, [[$e['awa'], 'present', 'connected'], [$e['bakary'], 'present', 'connected'], [$e['chantal'], 'present', 'connected']]);

        $permanence = $this->seanceAuProgramme($s, 'Permanence', '2027-01-13 14:00', '2027-01-13 15:00', ['facultative' => true]);
        $this->presence($permanence, $e['awa'], null, 'connected');
        $chimie = $this->seanceAuProgramme($s, 'Chimie', '2027-01-15 08:00', '2027-01-15 10:00', ['responsable_id' => $collegue->id, 'created_by' => $collegue->id]);
        $this->presence($chimie, $e['awa'], 'present', 'connected');
        $this->seanceAuProgramme($s, 'Direct', '2027-01-19 09:00', '2027-01-19 11:00', [
            'visio_enabled' => true, 'visio_active' => true, 'visio_started_at' => Carbon::parse('2027-01-19 09:02', 'UTC'),
        ]);
        $this->seanceAuProgramme($s, 'Demain', '2027-01-20 08:00', '2027-01-20 10:00');
    }

    /**
     * @param  array<string, mixed>  $premiere
     * @param  array<string, User>  $e
     */
    private function seancesDePremiereD3(array $premiere, array $e): void
    {
        $derivees = $this->seanceAuProgramme($premiere, 'Dérivées', '2027-01-13 08:00', '2027-01-13 10:00');
        $chapitre = $this->enregistrementDe($premiere, $derivees, 'disponible');
        $this->marques($derivees, [[$e['fatou'], 'present', 'connected'], [$e['awa'], null, 'connected']]);
        $this->ouverture($chapitre, $e['gervais'], '2027-01-14 18:00');
        $this->ouverture($chapitre, $e['awa'], '2027-01-14 18:00');
    }

    /** @param  list<array{0: User, 1: ?string, 2: ?string}>  $lignes */
    private function marques(Seance $seance, array $lignes): void
    {
        foreach ($lignes as [$compte, $marque, $statut]) {
            $this->presence($seance, $compte, $marque, $statut);
        }
    }
}
