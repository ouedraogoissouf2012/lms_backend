<?php

declare(strict_types=1);

namespace Tests\Feature\Seances;

use App\Models\Institution;
use App\Models\Seance;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\ActsAsTenantUser;
use Tests\Concerns\BuildsVisioSeanceLocale;
use Tests\TestCase;

/**
 * #913 (R5) — école AUTONOME : une séance peut être FACULTATIVE. Le drapeau est faux par
 * défaut, accepté à la création et à la modification locales, et rendu par la réponse
 * d'écriture comme par la liste et le détail que l'apprenant lit.
 *
 * Le volet KLASSCI, où une séance n'est jamais facultative : {@see SeanceFacultativeKlassciTest}.
 *
 * Jeton Bearer RÉEL, par `asTenant()`.
 */
final class SeanceFacultativeTest extends TestCase
{
    use ActsAsTenantUser;
    use BuildsVisioSeanceLocale;
    use RefreshDatabase;

    private User $enseignant;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-01 07:00:00');
        $this->disableKlassciMiddleware();
        $this->ecoleAutonome();
        $this->enseignant = $this->compte('teacher');
    }

    public function test_la_creation_ecrit_et_rend_la_seance_facultative(): void
    {
        $reponse = $this->asTenant($this->enseignant)
            ->postJson('/api/lms/seances', $this->charge(['facultative' => true]))
            ->assertCreated()
            ->assertJsonPath('data.facultative', true);

        $this->assertSame(1, (int) self::ligne(Seance::query()->findOrFail($reponse->json('data.id')))['facultative']);
    }

    public function test_sans_mention_la_seance_n_est_pas_facultative(): void
    {
        $reponse = $this->asTenant($this->enseignant)
            ->postJson('/api/lms/seances', $this->charge())
            ->assertCreated()
            ->assertJsonPath('data.facultative', false);

        $this->assertSame(0, (int) self::ligne(Seance::query()->findOrFail($reponse->json('data.id')))['facultative']);
    }

    public function test_une_valeur_qui_n_est_pas_un_booleen_422(): void
    {
        $this->asTenant($this->enseignant)
            ->postJson('/api/lms/seances', $this->charge(['facultative' => 'peut-etre']))
            ->assertStatus(422)
            ->assertJsonValidationErrors('facultative');

        $this->asTenant($this->enseignant)
            ->patchJson('/api/lms/seances/'.$this->seanceLocale($this->enseignant)->id, ['facultative' => 'peut-etre'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('facultative');
    }

    public function test_la_modification_coche_puis_decoche_sans_toucher_au_reste(): void
    {
        $seance = $this->seanceLocale($this->enseignant, ['titre' => 'Révisions', 'date_seance' => '2026-12-02 08:00:00']);

        $this->asTenant($this->enseignant)
            ->patchJson('/api/lms/seances/'.$seance->id, ['facultative' => true])
            ->assertOk()
            ->assertJsonPath('data.facultative', true)
            ->assertJsonPath('data.titre', 'Révisions');
        $this->assertSame(1, (int) self::ligne($seance)['facultative']);

        $this->asTenant($this->enseignant)
            ->patchJson('/api/lms/seances/'.$seance->id, ['facultative' => false])
            ->assertOk()
            ->assertJsonPath('data.facultative', false);
        $this->assertSame(0, (int) self::ligne($seance)['facultative']);
    }

    public function test_un_patch_sans_le_drapeau_le_laisse_tel_quel(): void
    {
        $seance = $this->seanceLocale($this->enseignant, ['date_seance' => '2026-12-02 08:00:00']);
        $this->asTenant($this->enseignant)->patchJson('/api/lms/seances/'.$seance->id, ['facultative' => true])->assertOk();

        $this->asTenant($this->enseignant)
            ->patchJson('/api/lms/seances/'.$seance->id, ['titre' => 'Nouveau titre'])
            ->assertOk()
            ->assertJsonPath('data.facultative', true);
    }

    public function test_l_apprenant_lit_le_drapeau_dans_sa_liste_et_dans_le_detail(): void
    {
        $facultative = $this->seanceLocale($this->enseignant, ['date_seance' => '2026-12-02 08:00:00']);
        $this->seanceLocale($this->enseignant, ['date_seance' => '2026-12-02 14:00:00']);
        $this->asTenant($this->enseignant)->patchJson('/api/lms/seances/'.$facultative->id, ['facultative' => true])->assertOk();
        $apprenant = $this->eleveDe($this->classe);

        $liste = $this->asTenant($apprenant)->getJson('/api/lms/seances/upcoming?days=7')->assertOk();
        $this->assertSame([true, false], array_column($liste->json('data'), 'facultative'));

        $this->asTenant($apprenant)->getJson('/api/lms/seances/'.$facultative->id.'/details')
            ->assertOk()
            ->assertJsonPath('data.seance.facultative', true);
    }

    public function test_l_enseignant_d_une_autre_ecole_ne_coche_pas_la_seance(): void
    {
        $seance = $this->seanceLocale($this->enseignant, ['date_seance' => '2026-12-02 08:00:00']);
        $autre = $this->compte('teacher', Institution::factory()->standalone()->create());

        $this->asTenant($autre)
            ->patchJson('/api/lms/seances/'.$seance->id, ['facultative' => true])
            ->assertNotFound();

        $this->assertSame(0, (int) self::ligne($seance)['facultative']);
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function charge(array $extra = []): array
    {
        return $extra + [
            'titre' => 'Séance',
            'date_seance' => '2026-12-02T08:00:00+00:00',
            'classe_id' => $this->classe->id,
        ];
    }
}
