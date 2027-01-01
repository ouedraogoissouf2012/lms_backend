<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Rappels;

use App\Services\Rappels\EcheancesDuRappel;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

/**
 * lms#1936 (R6) : QUAND un rappel est dû, en fonction pure (ni base, ni horloge). La commande la lit chaque minute ; la
 * fiche de classe (F2) la lira pour afficher les prochains envois.
 *
 * - Un palier nul (« aucun ») n'a pas d'échéance.
 * - Un palier est dû de son échéance à 10 min après (fenêtre de rattrapage d'un passage manqué), jamais au-delà.
 * - Jamais à partir du début de la séance, même dans la fenêtre.
 */
final class EcheancesDuRappelTest extends TestCase
{
    private CarbonImmutable $debut;

    protected function setUp(): void
    {
        parent::setUp();
        $this->debut = CarbonImmutable::parse('2027-01-21 10:00:00', 'UTC');
    }

    public function test_chaque_palier_a_son_echeance_et_aucun_n_en_a_pas(): void
    {
        $echeances = EcheancesDuRappel::de($this->debut, [1440, 15, 0]);

        self::assertSame([1440, 15], array_keys($echeances), 'Du plus tôt au plus tard ; le palier nul est absent.');
        self::assertSame('2027-01-20 10:00:00', $echeances[1440]->format('Y-m-d H:i:s'));
        self::assertSame('2027-01-21 09:45:00', $echeances[15]->format('Y-m-d H:i:s'));
        self::assertSame([], EcheancesDuRappel::de($this->debut, [0, 0]));
    }

    public function test_un_palier_est_du_de_son_echeance_a_dix_minutes_apres(): void
    {
        $paliers = [1440, 15];

        self::assertSame([], $this->dusA('2027-01-20 09:59:59', $paliers), 'une seconde avant l\'échéance');
        self::assertSame([1440], $this->dusA('2027-01-20 10:00:00', $paliers), 'à l\'échéance');
        self::assertSame([1440], $this->dusA('2027-01-20 10:09:59', $paliers), 'dans la fenêtre');
        self::assertSame([], $this->dusA('2027-01-20 10:10:00', $paliers), 'la fenêtre est passée');
        self::assertSame([15], $this->dusA('2027-01-21 09:45:00', $paliers));
        self::assertSame([15], $this->dusA('2027-01-21 09:54:59', $paliers));
    }

    public function test_jamais_a_partir_du_debut_meme_dans_la_fenetre(): void
    {
        // Un palier de 15 min, rattrapé jusqu'à 09:55 : le début coupe toute fenêtre.
        self::assertSame([], $this->dusA('2027-01-21 10:00:00', [15]));
        self::assertSame([], $this->dusA('2027-01-21 10:05:00', [15]));
    }

    public function test_les_debuts_vises_couvrent_chaque_palier_possible(): void
    {
        $maintenant = CarbonImmutable::parse('2027-01-20 10:00:00', 'UTC');

        $plages = EcheancesDuRappel::debutsVises($maintenant, [1440, 15]);

        self::assertCount(2, $plages);
        foreach ([[1440, '2027-01-21 09:50:00', '2027-01-21 10:00:00'], [15, '2027-01-20 10:05:00', '2027-01-20 10:15:00']] as [$palier, $de, $a]) {
            self::assertSame($de, $plages[$palier][0]->format('Y-m-d H:i:s'), "palier {$palier}, borne basse");
            self::assertSame($a, $plages[$palier][1]->format('Y-m-d H:i:s'), "palier {$palier}, borne haute");
        }
        self::assertSame([], EcheancesDuRappel::debutsVises($maintenant, [0]));
    }

    /**
     * @param  list<int>  $paliers
     * @return list<int>
     */
    private function dusA(string $maintenant, array $paliers): array
    {
        return EcheancesDuRappel::dus($this->debut, $paliers, CarbonImmutable::parse($maintenant, 'UTC'));
    }
}
