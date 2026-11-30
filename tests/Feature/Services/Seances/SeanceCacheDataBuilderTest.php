<?php

declare(strict_types=1);

namespace Tests\Feature\Services\Seances;

use App\Enums\TypeDeSeance;
use App\Models\Institution;
use App\Models\Seance;
use App\Models\User;
use App\Services\Seances\SeanceCacheDataBuilder;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Issue #474 — Contrat du collaborateur partagé SeanceCacheDataBuilder.
 *
 * Verrouille le mapping payload KLASSCI → cache local et les edge cases, pour
 * garantir que le job et le fetcher produisent des `Seance` identiques.
 */
final class SeanceCacheDataBuilderTest extends TestCase
{
    use RefreshDatabase;

    private function owner(): User
    {
        $institution = Institution::factory()->create();

        return User::factory()->for($institution)->create([
            'name' => 'Prof Test',
            'klassci_id' => 909,
            // #1881 : l'identité d'ENSEIGNANT, distincte du compte, est celle que la séance porte.
            'klassci_enseignant_id' => 5103,
        ]);
    }

    public function test_build_maps_full_payload(): void
    {
        $owner = $this->owner();

        $data = (new SeanceCacheDataBuilder)->build(
            [
                'id' => 42,
                'programmation' => ['date' => '2026-08-01', 'heure_debut' => '2026-08-01T09:30:00Z'],
                'classe' => ['id' => 501, 'nom' => 'Terminale A'],
            ],
            ['id' => 10, 'nom' => 'Mathématiques'],
            $owner,
        );

        self::assertSame($owner->institution_id, $data['institution_id']);
        self::assertSame(10, $data['klassci_matiere_id']);
        self::assertSame(501, $data['klassci_classe_id']);
        self::assertSame(5103, $data['klassci_enseignant_id'], "La séance porte l'identité d'enseignant, jamais le compte (#1881).");
        self::assertSame('Prof Test', $data['enseignant_nom']);
        self::assertSame('Mathématiques', $data['matiere_nom']);
        self::assertSame('Mathématiques', $data['titre']);
        self::assertSame('Terminale A', $data['classe_nom']);
        self::assertInstanceOf(Carbon::class, $data['date_seance']);
        self::assertSame('2026-08-01 09:30:00', $data['date_seance']->format('Y-m-d H:i:s'));
    }

    /**
     * #1668 : `type_cours` de la charge KLASSCI (clé relevée en production, D1411). Seules
     * CM, TD et TP sont reprises ; toute autre valeur, « course » comprise, donne null.
     */
    public function test_build_reprend_le_type_cours_connu_et_jamais_un_autre(): void
    {
        $avecTd = (new SeanceCacheDataBuilder)->build(
            ['id' => 1, 'type_cours' => 'TD', 'programmation' => ['date' => '2026-08-01']],
            ['id' => 10, 'nom' => 'Physique'],
            $this->owner(),
        );
        $avecCourse = (new SeanceCacheDataBuilder)->build(
            ['id' => 2, 'type_cours' => 'course', 'programmation' => ['date' => '2026-08-01']],
            ['id' => 10, 'nom' => 'Physique'],
            $this->owner(),
        );

        self::assertSame(TypeDeSeance::Td, $avecTd['type_seance']);
        self::assertNull($avecCourse['type_seance']);
    }

    public function test_build_falls_back_to_libelle_when_nom_absent(): void
    {
        $data = (new SeanceCacheDataBuilder)->build(
            ['id' => 1, 'programmation' => ['date' => '2026-08-01']],
            ['id' => 10, 'libelle' => 'Physique-Chimie'],
            $this->owner(),
        );

        self::assertSame('Physique-Chimie', $data['matiere_nom']);
        self::assertSame('Physique-Chimie', $data['titre']);
    }

    public function test_build_uses_date_only_when_heure_debut_missing(): void
    {
        $data = (new SeanceCacheDataBuilder)->build(
            ['id' => 1, 'programmation' => ['date' => '2026-08-01']],
            ['id' => 10, 'nom' => 'Maths'],
            $this->owner(),
        );

        self::assertInstanceOf(Carbon::class, $data['date_seance']);
        self::assertSame('2026-08-01 00:00:00', $data['date_seance']->format('Y-m-d H:i:s'));
    }

    /**
     * Le verrou des séances passées : le cache garde la fin RÉELLE de la programmation
     * (réalignée sur la date de la séance), et jamais une fin estimée.
     */
    public function test_build_garde_la_fin_reelle_et_jamais_une_estimation(): void
    {
        $avecFin = (new SeanceCacheDataBuilder)->build(
            ['id' => 1, 'programmation' => [
                'date' => '2026-08-01', 'heure_debut' => '2026-07-31T08:00:00Z', 'heure_fin' => '2026-07-31T12:00:00Z',
            ]],
            ['id' => 10, 'nom' => 'Maths'],
            $this->owner(),
        );
        $sansFin = (new SeanceCacheDataBuilder)->build(
            ['id' => 2, 'programmation' => ['date' => '2026-08-01', 'heure_debut' => '2026-08-01T08:00:00Z']],
            ['id' => 10, 'nom' => 'Maths'],
            $this->owner(),
        );

        self::assertInstanceOf(CarbonInterface::class, $avecFin['fin_seance']);
        self::assertSame('2026-08-01 12:00:00', $avecFin['fin_seance']->utc()->format('Y-m-d H:i:s'));
        self::assertNull($sansFin['fin_seance']);
    }

    public function test_build_returns_null_date_when_no_date(): void
    {
        $data = (new SeanceCacheDataBuilder)->build(
            ['id' => 1, 'programmation' => []],
            ['id' => 10, 'nom' => 'Maths'],
            $this->owner(),
        );

        self::assertNull($data['date_seance']);
    }

    public function test_build_tolerates_absent_classe(): void
    {
        $data = (new SeanceCacheDataBuilder)->build(
            ['id' => 1, 'programmation' => ['date' => '2026-08-01']],
            ['id' => 10, 'nom' => 'Maths'],
            $this->owner(),
        );

        self::assertNull($data['klassci_classe_id']);
        self::assertNull($data['classe_nom']);
    }

    public function test_apply_to_updates_only_non_null_fields_and_persists_once(): void
    {
        $institution = Institution::factory()->create();
        $seance = Seance::factory()->forInstitution($institution)->create([
            'enseignant_nom' => 'Ancien Nom',
            'classe_nom' => 'Ancienne Classe',
        ]);

        (new SeanceCacheDataBuilder)->applyTo($seance, [
            'enseignant_nom' => 'Nouveau Nom',
            'classe_nom' => null, // null → ne doit PAS écraser l'existant
        ]);

        $seance->refresh();
        self::assertSame('Nouveau Nom', $seance->enseignant_nom);
        self::assertSame('Ancienne Classe', $seance->classe_nom);
    }

    public function test_apply_to_is_noop_when_all_fields_null(): void
    {
        $institution = Institution::factory()->create();
        $seance = Seance::factory()->forInstitution($institution)->create(['enseignant_nom' => 'Inchangé']);
        $originalUpdatedAt = $seance->updated_at;

        (new SeanceCacheDataBuilder)->applyTo($seance, ['enseignant_nom' => null, 'classe_nom' => null]);

        $seance->refresh();
        self::assertSame('Inchangé', $seance->enseignant_nom);
        self::assertEquals($originalUpdatedAt, $seance->updated_at);
    }
}
