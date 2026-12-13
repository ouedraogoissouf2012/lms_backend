<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Attendances\Presence;

use App\Enums\AttendanceMark;
use App\Models\Seance;
use App\Services\Attendances\Presence\BaseDeLaSeance;
use App\Services\Attendances\Presence\PresenceCalculee;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * #1885 — la présence déduite du temps passé en visio, sur une visio réelle de 9 h 00 à 10 h 00 (60 minutes), sauf
 * mention contraire. Aucune base de données : la séance n'est qu'un porteur d'attributs.
 */
final class PresenceCalculeeTest extends TestCase
{
    private const SEUIL = 50;

    /** @return iterable<string, array{0: int, 1: AttendanceMark, 2: int}> minutes présentes → marque, pourcentage */
    public static function parts(): iterable
    {
        yield '0 %' => [0, AttendanceMark::Absent, 0];
        yield '49 % (29 min 24 s)' => [-1, AttendanceMark::Absent, 49];
        yield '50 % (30 min)' => [30, AttendanceMark::Present, 50];
        yield '100 %' => [60, AttendanceMark::Present, 100];
    }

    #[DataProvider('parts')]
    public function test_la_part_du_temps_decide_au_seuil(int $minutes, AttendanceMark $marque, int $pourcentage): void
    {
        $sortie = $minutes === -1 ? $this->a('09:29:24') : $this->a('09:00')->addMinutes($minutes);
        $intervalles = $minutes === 0 ? [] : [[$this->a('09:00'), $sortie]];

        $presence = $this->calculer($intervalles);

        self::assertSame($marque, $presence->marque);
        self::assertSame($pourcentage, $presence->pourcentage);
        self::assertSame(BaseDeLaSeance::REELLE, $presence->base);
    }

    /** L'exemple de l'issue : entrer à 0, sortir à 5, revenir à 55 ne vaut pas 100 %, mais 10 minutes. */
    public function test_les_reconnexions_se_cumulent(): void
    {
        $presence = $this->calculer([[$this->a('09:00'), $this->a('09:05')], [$this->a('09:55'), $this->a('10:00')]]);

        self::assertSame(600, $presence->secondes);
        self::assertSame(AttendanceMark::Absent, $presence->marque);
    }

    /** Deux onglets ouverts en même temps ne comptent qu'une fois : l'union, pas la somme. */
    public function test_deux_connexions_qui_se_chevauchent_ne_comptent_qu_une_fois(): void
    {
        $presence = $this->calculer([[$this->a('09:00'), $this->a('09:20')], [$this->a('09:10'), $this->a('09:25')]]);

        self::assertSame(25 * 60, $presence->secondes);
        self::assertSame(AttendanceMark::Absent, $presence->marque);
    }

    public function test_une_entree_tardive_au_dessus_du_seuil_est_un_retard(): void
    {
        $tardive = $this->calculer([[$this->a('09:06'), $this->a('10:00')]]);
        $toleree = $this->calculer([[$this->a('09:05'), $this->a('10:00')]]);

        self::assertSame(AttendanceMark::Late, $tardive->marque);
        self::assertSame(AttendanceMark::Present, $toleree->marque, 'Cinq minutes pile : toléré (strictement plus pour un retard).');
    }

    public function test_une_entree_tardive_sous_le_seuil_est_une_absence(): void
    {
        self::assertSame(AttendanceMark::Absent, $this->calculer([[$this->a('09:40'), $this->a('10:00')]])->marque);
    }

    /** Le seuil de l'école déplace la borne. */
    public function test_le_seuil_de_l_ecole_s_applique(): void
    {
        $intervalles = [[$this->a('09:00'), $this->a('09:40')]];

        self::assertSame(AttendanceMark::Absent, $this->calculer($intervalles, seuil: 70)->marque);
        self::assertSame(AttendanceMark::Present, $this->calculer($intervalles, seuil: 60)->marque);
    }

    /** Le temps hors de la visio ne compte pas : la connexion est coupée à la base. */
    public function test_le_temps_hors_de_la_base_ne_compte_pas(): void
    {
        self::assertSame(30 * 60, $this->calculer([[$this->a('08:30'), $this->a('09:30')]])->secondes);
    }

    /** Visio non terminée : la séance prévue sert de base, et la session ouverte court jusqu'à maintenant. */
    public function test_une_seance_en_cours_se_mesure_sur_la_duree_prevue(): void
    {
        $seance = $this->seance(['visio_started_at' => $this->a('09:00'), 'visio_ended_at' => null, 'fin_seance' => $this->a('10:00')]);
        $base = BaseDeLaSeance::de($seance);
        self::assertNotNull($base);

        $presence = PresenceCalculee::calculer([[$this->a('09:00'), null]], $base, self::SEUIL, $this->a('09:45'));

        self::assertSame(BaseDeLaSeance::PREVUE, $presence->base);
        self::assertSame(75, $presence->pourcentage);
        self::assertSame(AttendanceMark::Present, $presence->marque);
    }

    public function test_sans_fin_programmee_la_base_est_estimee_a_deux_heures(): void
    {
        $base = BaseDeLaSeance::de($this->seance(['visio_started_at' => null, 'visio_ended_at' => null, 'fin_seance' => null]));

        self::assertNotNull($base);
        self::assertSame(BaseDeLaSeance::ESTIMEE, $base->nature);
        self::assertSame(2 * 3600, $base->secondes());
    }

    /** #1888 : une visio dont la fin précède le début n'est pas une base ; la séance prévue la remplace. */
    public function test_une_fin_avant_le_debut_n_est_pas_une_base_reelle(): void
    {
        $base = BaseDeLaSeance::de($this->seance(['visio_started_at' => $this->a('09:39:58'), 'visio_ended_at' => $this->a('09:39:49')]));

        self::assertNotNull($base);
        self::assertSame(BaseDeLaSeance::PREVUE, $base->nature);
        self::assertTrue($base->debutDuRetard->equalTo($this->a('09:39:58')), 'Le retard se mesure depuis le démarrage réel.');
    }

    public function test_sans_debut_programme_ni_visio_terminee_rien_n_est_calcule(): void
    {
        self::assertNull(BaseDeLaSeance::de($this->seance(['date_seance' => null, 'visio_started_at' => null, 'visio_ended_at' => null])));
    }

    /** @param  list<array{0: CarbonImmutable, 1: CarbonImmutable|null}>  $intervalles */
    private function calculer(array $intervalles, int $seuil = self::SEUIL): PresenceCalculee
    {
        $base = BaseDeLaSeance::de($this->seance());
        self::assertNotNull($base);

        return PresenceCalculee::calculer($intervalles, $base, $seuil, $this->a('12:00'));
    }

    /** @param  array<string, mixed>  $attributs */
    private function seance(array $attributs = []): Seance
    {
        return (new Seance)->forceFill($attributs + [
            'date_seance' => $this->a('09:00'),
            'fin_seance' => $this->a('10:00'),
            'visio_started_at' => $this->a('09:00'),
            'visio_ended_at' => $this->a('10:00'),
        ]);
    }

    private function a(string $heure): CarbonImmutable
    {
        return CarbonImmutable::parse('2026-12-12 '.$heure, 'UTC');
    }
}
