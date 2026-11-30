<?php

declare(strict_types=1);

namespace Tests\Feature\Seances;

use App\Enums\InstitutionMode;
use App\Models\Institution;
use App\Models\Seance;
use App\Models\User;
use App\Services\Notification\VisioNotificationTargets;
use App\Services\Seances\SeanceCacheDataBuilder;
use App\Services\SeancesHistoryQueryService;
use App\Services\Visio\Recording\SeanceRecordingAccessService;
use App\Services\Visio\VisioActorAuthorization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\ActsAsTenantUser;
use Tests\Concerns\BuildsEcoleIndependante;
use Tests\TestCase;

/**
 * #1881 (ARRÊT 1 validé le 30/11) — `seances.klassci_enseignant_id` porte l'identité d'ENSEIGNANT KLASSCI
 * (#1409, l'espace de l'annuaire #873 et de `evaluations.klassci_enseignant_id` #119), jamais le numéro de
 * COMPTE (`users.klassci_id`). Les écrivains y mettaient le compte, et les lecteurs se partageaient les deux
 * espaces : l'enregistrement ne rejoignait pas son cours (#1881), la gestion ne filtrait plus par enseignant, et
 * trois lecteurs tolérants laissaient un collègue posséder la séance d'un autre par collision (#707).
 *
 * A : compte 9103, enseignant 5103. B, un collègue : compte 5103 (le même nombre que l'id d'enseignant de A),
 * enseignant 6000. Toute séance de A porte 5103 ; B n'en possède aucune. École KLASSCI, jeton Bearer réel.
 */
final class UnSeulEspaceDIdsEnseignantTest extends TestCase
{
    use ActsAsTenantUser;
    use BuildsEcoleIndependante;
    use RefreshDatabase;

    private Institution $ecole;

    private User $a;

    private User $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->disableKlassciMiddleware();
        Http::fake();
        $this->ecole = $this->ecole(InstitutionMode::Klassci);
        $this->a = $this->enseignant(9103, 5103);
        $this->b = $this->enseignant(5103, 6000);
    }

    public function test_le_miroir_ecrit_l_identite_d_enseignant_jamais_le_compte(): void
    {
        self::assertSame(5103, $this->miroir($this->a)['klassci_enseignant_id']);
    }

    public function test_sans_identite_d_enseignant_le_miroir_ecrit_null_sans_repli_sur_le_compte(): void
    {
        $sansIdentite = $this->enseignant(9300, null);

        self::assertNull($this->miroir($sansIdentite)['klassci_enseignant_id']);
    }

    public function test_la_gestion_filtre_par_l_enseignant_de_l_annuaire_une_seance_ecrite_par_le_miroir(): void
    {
        $seance = $this->seanceDuMiroir($this->a, 801);
        $gestion = $this->membre($this->ecole, 'coordinateur');
        $gestion->forceFill(['klassci_token' => 'jeton-gestion'])->save();

        $lignes = $this->asTenant($gestion)->getJson('/api/lms/seances/upcoming?teacher_id=5103')->assertOk()->json('data');

        self::assertSame([$seance->klassci_seance_id], array_map(static fn (array $l): int => (int) $l['id'], $lignes));
    }

    public function test_la_notification_atteint_l_enseignant_jamais_le_compte_de_meme_numero(): void
    {
        $cible = app(VisioNotificationTargets::class)->enseignant(['klassci_enseignant_id' => 5103, 'institution_id' => $this->ecole->id]);

        self::assertSame($this->a->id, $cible?->id, 'L\'enseignant 5103 est A, pas le compte 5103 de B.');
    }

    public function test_l_autorisation_de_la_visio_refuse_la_collision(): void
    {
        $seance = $this->seanceDeA(802);
        $autorisation = app(VisioActorAuthorization::class);

        self::assertSame([true, false], [$autorisation->canManage($seance, $this->a), $autorisation->canManage($seance, $this->b)]);
        self::assertSame([[802], []], [$this->seancesGerees($this->a), $this->seancesGerees($this->b)], 'La forme requête suit la règle.');
    }

    public function test_l_historique_refuse_la_collision(): void
    {
        $seance = $this->seanceDeA(803);
        $seance->forceFill(['visio_started_at' => now()->subHour()])->save();
        $historique = app(SeancesHistoryQueryService::class);

        self::assertSame(1, $historique->getHistoryForUser($this->a, [])['pagination']['total']);
        self::assertSame(0, $historique->getHistoryForUser($this->b, [])['pagination']['total'], 'B a lu l\'historique de A.');
    }

    public function test_l_enregistrement_refuse_la_collision(): void
    {
        $seance = $this->seanceDeA(804);
        $acces = app(SeanceRecordingAccessService::class);

        self::assertSame([true, false], [$acces->canControl($seance, $this->a), $acces->canControl($seance, $this->b)]);
    }

    public function test_sans_identite_d_enseignant_la_seance_se_possede_par_son_createur(): void
    {
        $sansIdentite = $this->enseignant(9300, null);
        $seance = $this->seanceDuMiroir($sansIdentite, 805);
        $homonyme = $this->enseignant(9301, 9300);

        self::assertNull($seance->klassci_enseignant_id);
        $autorisation = app(VisioActorAuthorization::class);
        self::assertSame([true, false], [$autorisation->canManage($seance, $sansIdentite), $autorisation->canManage($seance, $homonyme)]);
    }

    private function enseignant(int $compte, ?int $identite): User
    {
        $enseignant = $this->membre($this->ecole, 'enseignant');
        $enseignant->forceFill(['klassci_id' => $compte, 'klassci_enseignant_id' => $identite])->save();

        return $enseignant;
    }

    /** @return array<string, mixed> ce que la synchronisation et le fetch écrivent pour une séance de `$proprietaire` */
    private function miroir(User $proprietaire): array
    {
        return app(SeanceCacheDataBuilder::class)->build(
            ['id' => 1, 'programmation' => ['date' => now()->addDay()->toDateString(), 'heure_debut' => now()->addDay()->setTime(9, 0)->toIso8601String()], 'classe' => ['id' => 301, 'nom' => 'BTS 1']],
            ['id' => 77, 'nom' => 'Génie civil'],
            $proprietaire,
        );
    }

    /**
     * Une séance telle que la synchronisation la crée (`SeanceUpsertService::create`) : la sortie du miroir, puis
     * son auteur. La factory ne fournit que les colonnes que le miroir ne pose pas.
     */
    private function seanceDuMiroir(User $proprietaire, int $klassciSeanceId): Seance
    {
        return Seance::factory()->for($this->ecole)->create($this->miroir($proprietaire) + [
            'klassci_seance_id' => $klassciSeanceId,
            'is_active' => true,
            'created_by' => $proprietaire->id,
        ]);
    }

    /**
     * Une séance de A dans l'espace CIBLE (5103, son id d'enseignant). La collision se joue là : le compte de B
     * porte le même nombre, et un lecteur qui accepte aussi le compte en ferait le propriétaire de B.
     */
    private function seanceDeA(int $klassciSeanceId): Seance
    {
        return Seance::factory()->for($this->ecole)->create([
            'klassci_seance_id' => $klassciSeanceId,
            'klassci_enseignant_id' => 5103,
            'created_by' => $this->a->id,
            'is_active' => true,
        ]);
    }

    /** @return list<int> les séances que `$enseignant` gère, par la forme requête de la règle */
    private function seancesGerees(User $enseignant): array
    {
        $requete = Seance::query()->withoutGlobalScope('institution');
        app(VisioActorAuthorization::class)->limitToTeacherSeances($requete, $enseignant);

        return array_map('intval', $requete->pluck('klassci_seance_id')->all());
    }
}
