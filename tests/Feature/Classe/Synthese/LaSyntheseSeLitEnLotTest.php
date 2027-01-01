<?php

declare(strict_types=1);

namespace Tests\Feature\Classe\Synthese;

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
use Tests\Concerns\ConstruitLaSyntheseDesClasses;
use Tests\Concerns\ConstruitUneFicheDeClasse;
use Tests\Concerns\PoseDesChiffresDeFiche;
use Tests\Concerns\ValidatesAgainstOpenApi;
use Tests\TestCase;

/**
 * frontend_lms#913 (F4b) : la synthèse lit autant pour UNE classe que pour plusieurs. À horloge figée, la liste des
 * `select` de la seconde lecture (la première chauffe les caches), listes `in (…)` normalisées et triées, est la même
 * avec une classe (un élève, une séance terminée enregistrée, une présence, une ouverture) et avec QUATRE classes de
 * trois élèves et trois séances chacune, dans les deux volets. Une école jumelle, de même forme, existe à côté.
 */
final class LaSyntheseSeLitEnLotTest extends TestCase
{
    use ActsAsTenantUser;
    use BuildsEcoleIndependante;
    use ConstruitLaSyntheseDesClasses;
    use ConstruitUneFicheDeClasse;
    use PoseDesChiffresDeFiche;
    use RefreshDatabase;
    use ValidatesAgainstOpenApi;

    private const CLASSES = 4;

    private const TAILLE = 3;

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

    /** @return iterable<string, array{InstitutionMode}> */
    public static function volets(): iterable
    {
        yield 'école du LMS' => [InstitutionMode::Standalone];
        yield 'école KLASSCI' => [InstitutionMode::Klassci];
    }

    #[DataProvider('volets')]
    public function test_la_synthese_lit_autant_pour_une_classe_que_pour_quatre(InstitutionMode $volet): void
    {
        $une = $this->selectsDe($this->enseignantDe($volet, 1, 1), 1);
        $quatre = $this->selectsDe($this->enseignantDe($volet, self::CLASSES, self::TAILLE), self::CLASSES);

        self::assertNotEmpty(preg_grep('/from [`"]?chapter_progress[`"]?/i', $quatre), 'la mesure ne lit pas les ouvertures');
        if ($volet === InstitutionMode::Standalone) {
            self::assertNotEmpty(preg_grep('/from [`"]?esbtp_attendance[`"]?/i', $quatre), 'la mesure ne lit pas les présences');
            self::assertNotEmpty(preg_grep('/from [`"]?sous_periodes[`"]?/i', $quatre), 'la mesure ne lit pas les sous-périodes');
        }
        self::assertSame($une, $quatre, sprintf("1 classe : %d lectures ; %d : %d.\nEn plus : %s", count($une), self::CLASSES, count($quatre), implode(' | ', array_diff($quatre, $une))));
    }

    /** `$classes` classes du même enseignant, de `$taille` élèves et `$taille` séances chacune ; une école jumelle à côté. */
    private function enseignantDe(InstitutionMode $volet, int $classes, int $taille): User
    {
        $this->remplir($this->classeAuProgramme($volet), $taille);
        $scene = $this->classeAuProgramme($volet);
        $this->remplir($scene, $taille);
        for ($i = 1; $i < $classes; $i++) {
            $this->remplir($this->autreClasseDe($scene, "Classe $i"), $taille);
        }

        return $scene['formateur'];
    }

    /** @param  array<string, mixed>  $scene */
    private function remplir(array $scene, int $taille): void
    {
        if (! $scene['klassci']) {
            $this->sousPeriodeDe($scene, '2027-01-04', '2027-02-28');
        }
        for ($i = 1; $i < $taille; $i++) {
            $this->apprenantDe($scene);
        }
        for ($i = 0; $i < $taille; $i++) {
            $jour = Carbon::parse('2027-01-11 08:00', 'UTC')->addDays($i);
            $seance = $this->seanceAuProgramme($scene, "Séance $i", $jour->toDateTimeString(), $jour->copy()->addHours(2)->toDateTimeString());
            $chapitre = $this->enregistrementDe($scene, $seance, 'disponible');
            $this->presence($seance, $scene['apprenant'], null, 'connected');
            $this->ouverture($chapitre, $scene['apprenant'], $jour->copy()->addHours(3)->toDateTimeString());
        }
    }

    /** @return list<string> */
    private function selectsDe(User $enseignant, int $classes): array
    {
        $lire = fn () => $this->synthese($enseignant)->assertOk()->assertJsonCount($classes, 'data');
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
