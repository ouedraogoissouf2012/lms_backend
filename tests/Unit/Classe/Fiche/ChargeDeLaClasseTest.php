<?php

declare(strict_types=1);

namespace Tests\Unit\Classe\Fiche;

use App\Models\Seance;
use App\Services\Classe\Fiche\ChargeDeLaClasse;
use App\Services\Classe\Fiche\FenetreDuProgramme;
use App\Services\Classe\Fiche\SeanceDuProgramme;
use Carbon\CarbonImmutable;
use DateTimeZone;
use Tests\TestCase;

/**
 * frontend_lms#913 (F2, décision P2) : la charge par semaine, calculée. Plage : quatre semaines du lundi
 * 4 janvier 2027, à GMT+1 ; la troisième n'a aucune séance (congés).
 */
final class ChargeDeLaClasseTest extends TestCase
{
    private FenetreDuProgramme $fenetre;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fenetre = FenetreDuProgramme::choisie('2027-01-04', '2027-01-31', null, new DateTimeZone('Africa/Lagos'), CarbonImmutable::parse('2027-01-19 09:20', 'UTC'));
    }

    public function test_la_mediane_paire_des_semaines_planifiees_ignore_la_semaine_vide(): void
    {
        $charge = ChargeDeLaClasse::de($this->fenetre, [
            $this->seance('2027-01-04 08:00', 60), $this->seance('2027-01-05 08:00', 60),
            $this->seance('2027-01-12 08:00', 120), $this->seance('2027-01-13 08:00', 120),
            $this->seance('2027-01-25 08:00', 300),
        ], []);

        $this->assertSame(['seances_minutes' => 240, 'facultatives_minutes' => 0, 'evaluations' => ['min' => 0, 'max' => 0], 'estimee' => false, 'semaines_planifiees' => 3], $charge);
    }

    public function test_une_semaine_paire_prend_la_moyenne_des_deux_du_milieu_et_les_facultatives_sont_a_part(): void
    {
        $charge = ChargeDeLaClasse::de($this->fenetre, [
            $this->seance('2027-01-04 08:00', 60), $this->seance('2027-01-06 08:00', 90, facultative: true),
            $this->seance('2027-01-11 08:00', 90),
        ], [CarbonImmutable::parse('2027-01-05 08:00', 'UTC'), CarbonImmutable::parse('2027-01-06 08:00', 'UTC'), CarbonImmutable::parse('2027-01-20 08:00', 'UTC')]);

        $this->assertSame(['seances_minutes' => 75, 'facultatives_minutes' => 45, 'evaluations' => ['min' => 0, 'max' => 2], 'estimee' => false, 'semaines_planifiees' => 2], $charge);
    }

    public function test_une_duree_inconnue_compte_deux_heures_et_se_dit_estimee(): void
    {
        $charge = ChargeDeLaClasse::de($this->fenetre, [$this->seance('2027-01-04 08:00', null)], []);

        $this->assertSame(120, $charge['seances_minutes'] ?? null);
        $this->assertTrue($charge['estimee'] ?? null);
    }

    public function test_sans_seance_non_facultative_aucune_charge(): void
    {
        $this->assertNull(ChargeDeLaClasse::de($this->fenetre, [$this->seance('2027-01-04 08:00', 60, facultative: true)], [CarbonImmutable::parse('2027-01-05 08:00', 'UTC')]));
        $this->assertNull(ChargeDeLaClasse::de($this->fenetre, [], []));
    }

    public function test_une_seance_se_range_dans_la_semaine_de_son_jour_a_l_ecole(): void
    {
        // Dimanche 10 janvier à 23:30 UTC : lundi 11 à 00:30 à Lagos, deuxième semaine.
        $charge = ChargeDeLaClasse::de($this->fenetre, [$this->seance('2027-01-04 08:00', 60), $this->seance('2027-01-10 23:30', 60)], []);

        $this->assertSame(2, $charge['semaines_planifiees'] ?? null);
        $this->assertSame(1, $this->fenetre->semaineDe(CarbonImmutable::parse('2027-01-10 23:30', 'UTC')));
        $this->assertSame(0, $this->fenetre->semaineDe(CarbonImmutable::parse('2027-01-10 22:59', 'UTC')));
        $this->assertNull($this->fenetre->semaineDe(CarbonImmutable::parse('2027-01-31 23:00', 'UTC')));
    }

    private function seance(string $debut, ?int $minutes, bool $facultative = false): SeanceDuProgramme
    {
        $seance = new Seance;
        $seance->forceFill([
            'date_seance' => CarbonImmutable::parse($debut, 'UTC'),
            'fin_seance' => $minutes === null ? null : CarbonImmutable::parse($debut, 'UTC')->addMinutes($minutes),
            'facultative' => $facultative,
        ]);
        $lue = SeanceDuProgramme::depuis($seance, 1, null);
        $this->assertNotNull($lue);

        return $lue;
    }
}
