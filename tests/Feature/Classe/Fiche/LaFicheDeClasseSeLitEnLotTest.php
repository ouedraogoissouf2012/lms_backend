<?php

declare(strict_types=1);

namespace Tests\Feature\Classe\Fiche;

use App\Enums\InstitutionMode;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\ActsAsTenantUser;
use Tests\Concerns\BuildsEcoleIndependante;
use Tests\Concerns\ConstruitUneFicheDeClasse;
use Tests\Concerns\PoseDesChiffresDeFiche;
use Tests\Concerns\ValidatesAgainstOpenApi;
use Tests\TestCase;

/**
 * frontend_lms#913 (F2) : la fiche lit autant pour un petit programme que pour un grand. À horloge figée, la liste
 * des `select` de la seconde lecture (la première chauffe les caches), listes `in (…)` normalisées et triées, est la
 * même avec UNE séance enregistrée (présence, enregistrement disponible), UNE évaluation et sa copie, UN élève, et
 * avec SIX de chacun, dans les deux volets, pour l'apprenant comme pour la gestion.
 *
 * F4a : l'enseignant de la classe aussi, et, pour le personnel, les chiffres (présences de la classe, ouvertures,
 * rappels, copies de tous les élèves) se lisent eux aussi en lot : la mesure doit lire `envois_de_rappel`.
 */
final class LaFicheDeClasseSeLitEnLotTest extends TestCase
{
    use ActsAsTenantUser;
    use BuildsEcoleIndependante;
    use ConstruitUneFicheDeClasse;
    use PoseDesChiffresDeFiche;
    use RefreshDatabase;
    use ValidatesAgainstOpenApi;

    private const GRAND = 6;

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

    /** @return iterable<string, array{InstitutionMode, string}> */
    public static function lectures(): iterable
    {
        foreach (['école du LMS' => InstitutionMode::Standalone, 'école KLASSCI' => InstitutionMode::Klassci] as $nom => $volet) {
            yield "$nom, l'apprenant" => [$volet, 'apprenant'];
            yield "$nom, la gestion" => [$volet, 'coordinateur'];
            yield "$nom, l'enseignant" => [$volet, 'formateur'];
        }
    }

    #[DataProvider('lectures')]
    public function test_la_fiche_lit_autant_pour_un_element_que_pour_six(InstitutionMode $volet, string $lecteur): void
    {
        $petit = $this->selectsDe($this->programmeDe($volet, 1), $lecteur);
        $grand = $this->selectsDe($this->programmeDe($volet, self::GRAND), $lecteur);

        self::assertNotEmpty(preg_grep('/from [`"]?seance_recordings[`"]?/i', $grand), 'la mesure ne lit pas les enregistrements');
        if ($lecteur !== 'apprenant') {
            self::assertNotEmpty(preg_grep('/from [`"]?envois_de_rappel[`"]?/i', $grand), 'la mesure ne lit pas les chiffres');
        }
        self::assertSame($petit, $grand, sprintf("1 élément : %d lectures ; %d : %d.\nEn plus : %s", count($petit), self::GRAND, count($grand), implode(' | ', array_diff($grand, $petit))));
    }

    /**
     * Une classe de `$n` élèves, `$n` séances terminées (une présence, un enregistrement disponible chacune) et `$n`
     * évaluations (une copie corrigée chacune). Une seconde école, de même forme, existe à côté.
     *
     * @return array{route: int, lecteurs: array<string, User>, taille: int}
     */
    private function programmeDe(InstitutionMode $volet, int $n): array
    {
        $this->remplir($this->classeAuProgramme($volet), $n);
        $scene = $this->classeAuProgramme($volet);
        $this->remplir($scene, $n);

        return ['route' => $scene['route'], 'lecteurs' => ['apprenant' => $scene['apprenant'], 'coordinateur' => $scene['coordinateur'], 'formateur' => $scene['formateur']], 'taille' => $n];
    }

    /** @param  array<string, mixed>  $scene */
    private function remplir(array $scene, int $n): void
    {
        for ($i = 1; $i < $n; $i++) {
            $this->apprenantDe($scene);
        }
        for ($i = 0; $i < $n; $i++) {
            $jour = Carbon::parse('2027-01-11 08:00', 'UTC')->addDays($i);
            $seance = $this->seanceAuProgramme($scene, "Séance $i", $jour->toDateTimeString(), $jour->copy()->addHours(2)->toDateTimeString());
            $chapitre = $this->enregistrementDe($scene, $seance, 'disponible');
            $this->presence($seance, $scene['apprenant'], null, 'connected');
            $this->ouverture($chapitre, $scene['apprenant'], $jour->copy()->addHours(3)->toDateTimeString());
            $this->rappel($seance, $scene['apprenant'], 1440, 'envoye', $jour->copy()->subDay()->toDateTimeString());
            $evaluation = $this->evaluationAuProgramme($scene, "Évaluation $i", $jour->toDateTimeString(), [
                'enseignant_id' => $scene['formateur']->id, 'klassci_enseignant_id' => $scene['formateur']->klassci_enseignant_id,
            ]);
            $this->copieDe($evaluation, $scene['apprenant'], 'corrige', ['note_sur_20' => 14]);
        }
    }

    /**
     * @param  array{route: int, lecteurs: array<string, User>, taille: int}  $programme
     * @return list<string>
     */
    private function selectsDe(array $programme, string $lecteur): array
    {
        $lire = fn () => $this->fiche($programme['lecteurs'][$lecteur], $programme['route'], '?du=2027-01-11&au=2027-01-24')
            ->assertOk()->assertJsonCount($programme['taille'], 'data.semaines.0.seances')->assertJsonCount($programme['taille'], 'data.semaines.0.evaluations');
        $lire();
        $this->app['auth']->forgetGuards();

        $requetes = [];
        DB::listen(static function (QueryExecuted $requete) use (&$requetes): void {
            $requetes[] = $requete->sql;
        });
        $lire();
        // `DB::listen` ne se retire pas : la liste est figée au moment de la mesure.
        $mesure = $requetes;

        $selects = array_values(array_map(
            static fn (string $sql): string => (string) preg_replace('/ in \([^)]*\)/i', ' in (…)', $sql),
            array_filter($mesure, static fn (string $sql): bool => stripos(ltrim($sql), 'select') === 0),
        ));
        sort($selects);

        return $selects;
    }
}
