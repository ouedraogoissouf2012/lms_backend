<?php

declare(strict_types=1);

namespace Tests\Feature\Classe\Synthese;

use App\Enums\InstitutionMode;
use App\Models\Classe;
use App\Models\User;
use App\Services\Audience\ElevesDeLaClasse;
use App\Services\Classe\Fiche\KlassciPeriodeDeLaClasse;
use App\Services\Classe\Fiche\KlassciSeancesDeLaClasse;
use App\Services\Classe\Fiche\LocalePeriodeDeLaClasse;
use App\Services\Classe\Fiche\LocalesSeancesDeLaClasse;
use App\Services\Classe\Fiche\PeriodeDeLaClasse;
use App\Services\Classe\Fiche\PlageDeLaClasse;
use App\Services\Classe\Fiche\SeanceDuProgramme;
use App\Services\Classe\Fiche\SeancesDeLaClasse;
use App\Services\Enrollment\CompositeEnrollmentSource;
use App\Services\Enrollment\EnrollmentSource;
use App\Services\Enrollment\EnrollmentSourceDeLEcole;
use App\Services\Enrollment\InMemoryEnrollmentSource;
use App\Services\Enrollment\KlassciEnrollmentSource;
use App\Services\Enrollment\LocalEnrollmentSource;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\ActsAsTenantUser;
use Tests\Concerns\BuildsEcoleIndependante;
use Tests\Concerns\ConstruitLaSyntheseDesClasses;
use Tests\Concerns\ConstruitUneFicheDeClasse;
use Tests\Concerns\ValidatesAgainstOpenApi;
use Tests\TestCase;

/**
 * frontend_lms#913 (F4b) : les formes EN LOT des lectures de classe, dont chaque forme unitaire est le cas d'une seule
 * classe (une seule règle). Pour chaque implémentation : le lot rend, classe par classe, exactement ce que la forme
 * unitaire rend, et ce résultat est connu. Deux écoles aux mêmes libellés (et, en KLASSCI, à la même identité de
 * classe) sont lues dans le même lot : aucune ne prête ses lignes à l'autre.
 */
final class LesLecturesDeClasseEnLotTest extends TestCase
{
    use ActsAsTenantUser;
    use BuildsEcoleIndependante;
    use ConstruitLaSyntheseDesClasses;
    use ConstruitUneFicheDeClasse;
    use RefreshDatabase;
    use ValidatesAgainstOpenApi;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2027-01-19 09:20:00', 'UTC'));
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
    public function test_les_seances_en_lot_sont_celles_de_chaque_classe(InstitutionMode $volet): void
    {
        $l = $this->lot($volet);
        $source = app($volet === InstitutionMode::Klassci ? KlassciSeancesDeLaClasse::class : LocalesSeancesDeLaClasse::class);
        $du = Carbon::parse('2027-01-11 00:00', 'UTC');
        $au = Carbon::parse('2027-01-24 23:59:59', 'UTC');

        $lot = $source->dansLesPlages(array_map(static fn (Classe $c): PlageDeLaClasse => new PlageDeLaClasse($c, $du, $au), $l['classes']));

        self::assertSame([$l['a1']->id => ['A1 lundi'], $l['a2']->id => ['A2 mardi'], $l['b1']->id => ['B1 lundi']], self::titres($lot));
        self::assertSame(self::titres($lot), self::titres($this->uneParUne($l['classes'], static fn (Classe $c): array => $source->dans($c, $du, $au))));
        self::assertSame([$l['a1']->id => ['A1 lundi', 'A1 février']], self::titres($source->dansLesPlages([new PlageDeLaClasse($l['a1'], $du, Carbon::parse('2027-02-28', 'UTC'))])), 'chaque classe a sa plage');
        self::assertSame([], $source->dansLesPlages([]));
    }

    public function test_les_periodes_en_lot_sont_celles_de_chaque_classe(): void
    {
        $l = $this->lot(InstitutionMode::Standalone);
        $aujourdhui = Carbon::parse('2027-01-19', 'UTC');
        $source = app(LocalePeriodeDeLaClasse::class);
        $this->sousPeriodeDe(['ecole' => $l['ecoleB'], 'classe' => $l['b1']], '2026-09-01', '2026-12-20');
        $l['a2']->forceFill(['training_session_id' => $l['b1']->refresh()->training_session_id])->save();

        $lot = $source->desClasses($l['classes'], $aujourdhui);

        self::assertSame(['Trimestre 2', null], [$lot[$l['a1']->id]['sous_periode']['libelle'] ?? null, $lot[$l['b1']->id]['sous_periode'] ?? null]);
        self::assertSame('Année 2026-2027', $lot[$l['b1']->id]['libelle'] ?? null);
        self::assertNull($lot[$l['a2']->id], 'la période d\'une autre école n\'est jamais la sienne');
        self::assertSame($lot, $this->uneParUne($l['classes'], static fn (Classe $c): ?array => $source->de($c, $aujourdhui)));
        self::assertSame(array_fill_keys(array_keys($lot), null), app(KlassciPeriodeDeLaClasse::class)->desClasses($l['classes'], $aujourdhui));
    }

    #[DataProvider('volets')]
    public function test_les_inscrits_en_lot_sont_ceux_de_chaque_classe_pour_les_cinq_sources(InstitutionMode $volet): void
    {
        $l = $this->lot($volet);
        $attendus = [$l['a1']->id => $l['inscritsA1'], $l['a2']->id => $l['inscritsA2'], $l['b1']->id => $l['inscritsB1']];
        $memoire = new InMemoryEnrollmentSource;
        foreach ($attendus as $classe => $eleves) {
            foreach ($eleves as $eleve) {
                $memoire->assign($eleve, $classe);
            }
        }

        foreach ([
            'école' => app(EnrollmentSourceDeLEcole::class), 'composite' => app(CompositeEnrollmentSource::class),
            'locale' => app(LocalEnrollmentSource::class), 'KLASSCI' => app(KlassciEnrollmentSource::class), 'mémoire' => $memoire,
        ] as $nom => $source) {
            $lot = $source->localStudentIdsOfClasses($l['classes']);
            self::assertSame($this->uneParUne($l['classes'], static fn (Classe $c): array => $source->localStudentIdsOf($c)), $lot, $nom);
            $doitLire = $nom === 'école' || $nom === 'composite' || $nom === 'mémoire' || ($nom === 'locale') === ($volet === InstitutionMode::Standalone);
            self::assertSame($doitLire ? $attendus : array_fill_keys(array_keys($attendus), []), $lot, $nom);
        }
        self::assertSame([], app(EnrollmentSourceDeLEcole::class)->localStudentIdsOfClasses([]));
    }

    public function test_l_ecole_de_chaque_classe_choisit_sa_source_dans_un_meme_lot(): void
    {
        $locale = $this->lot(InstitutionMode::Standalone);
        $klassci = $this->lot(InstitutionMode::Klassci);
        $source = app(EnrollmentSourceDeLEcole::class);

        self::assertSame(
            [$locale['a1']->id => $locale['inscritsA1'], $klassci['a1']->id => $klassci['inscritsA1']],
            $source->localStudentIdsOfClasses([$locale['a1'], $klassci['a1']]),
        );
    }

    #[DataProvider('volets')]
    public function test_les_eleves_en_lot_sont_ceux_de_chaque_classe(InstitutionMode $volet): void
    {
        $l = $this->lot($volet);
        $eleves = app(ElevesDeLaClasse::class);
        $ecole = $l['ecoleA']->id;
        $ids = static fn (array $parClasse): array => array_map(static fn ($c): array => $c->map(static fn (User $u): int => $u->id)->all(), $parClasse);

        $lot = $ids($eleves->desClasses([$l['a1'], $l['a2']], $ecole));

        self::assertSame([$l['a1']->id => $l['inscritsA1'], $l['a2']->id => $l['inscritsA2']], $lot);
        self::assertSame($lot, $ids($this->uneParUne([$l['a1'], $l['a2']], static fn (Classe $c) => $eleves->de($c, $ecole))));
    }

    /**
     * École A : A1 (deux élèves, une séance dans la plage et une en février), A2 (un élève, une séance), toutes deux
     * enseignées par le même formateur ; A1 a une sous-période en cours. École B : B1, même libellé (et même identité
     * KLASSCI) que A1, un élève et une séance le même jour.
     *
     * @return array<string, mixed>
     */
    private function lot(InstitutionMode $volet): array
    {
        $a = $this->classeAuProgramme($volet, 'Terminale D2');
        $b = $this->classeAuProgramme($volet, 'Terminale D2', $a['klassci'] ? (int) $a['classe']->klassci_id : null);
        $a2 = $this->autreClasseDe($a, 'Première D3');
        $second = $this->apprenantDe($a);
        if (! $a['klassci']) {
            $this->sousPeriodeDe($a, '2027-01-04', '2027-03-28');
        }
        $this->seanceAuProgramme($a, 'A1 lundi', '2027-01-11 08:00', '2027-01-11 10:00');
        $this->seanceAuProgramme($a, 'A1 février', '2027-02-15 08:00', '2027-02-15 10:00');
        $this->seanceAuProgramme($a2, 'A2 mardi', '2027-01-12 08:00', '2027-01-12 10:00');
        $this->seanceAuProgramme($b, 'B1 lundi', '2027-01-11 08:00', '2027-01-11 10:00');
        $inscritsA1 = [$a['apprenant']->id, $second->id];
        sort($inscritsA1);

        return [
            'ecoleA' => $a['ecole'], 'ecoleB' => $b['ecole'], 'a1' => $a['classe']->refresh(), 'a2' => $a2['classe'], 'b1' => $b['classe'],
            'classes' => [$a['classe'], $a2['classe'], $b['classe']],
            'inscritsA1' => $inscritsA1, 'inscritsA2' => [$a2['apprenant']->id], 'inscritsB1' => [$b['apprenant']->id],
        ];
    }

    /**
     * @template T
     *
     * @param  list<Classe>  $classes
     * @param  callable(Classe): T  $lire
     * @return array<int, T>
     */
    private function uneParUne(array $classes, callable $lire): array
    {
        $lues = [];
        foreach ($classes as $classe) {
            $lues[$classe->id] = $lire($classe);
        }

        return $lues;
    }

    /**
     * @param  array<int, list<SeanceDuProgramme>>  $parClasse
     * @return array<int, list<string>>
     */
    private static function titres(array $parClasse): array
    {
        return array_map(static fn (array $seances): array => array_map(static fn (SeanceDuProgramme $s): string => (string) $s->seance->titre, $seances), $parClasse);
    }
}
