<?php

declare(strict_types=1);

namespace Tests\Feature\Catalogue;

use App\Models\Classe;
use App\Models\Institution;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\Yaml\Yaml;
use Tests\Concerns\ActsAsTenantUser;
use Tests\Concerns\PreparesClasseWithCode;
use Tests\TestCase;

/**
 * #1967-a (frontend_lms#868, recette CL09 et CL10, décisions du 23/12/2026) — premier temps, TOLÉRANT.
 *
 * - CL09 : « Sans limite » devient un choix EXPLICITE (`sans_limite`), à la création et à la modification ; il
 *   contredit un nombre de places (422). L'ancien envoi (`effectif` nul ou absent) passe ENCORE : le front en ligne
 *   ne connaît pas le choix ; l'exiger avant son déploiement rendrait une 422 à chaque création (second temps).
 * - CL10 : `emettre_code` crée la classe ET émet son code d'inscription en un seul geste ; la réponse 201 rend le code
 *   (`code_inscription`), qui ouvre la porte par code. Sans la demande, aucun code.
 *
 * Vrai jeton (`asTenant`), les deux volets : en école KLASSCI, la porte du catalogue refuse tout (403).
 */
final class LeChoixDeLaCapaciteEtLeCodeTest extends TestCase
{
    use ActsAsTenantUser;
    use PreparesClasseWithCode;
    use RefreshDatabase;

    // ── CL09 : « Sans limite », un choix explicite ──

    public function test_sans_limite_explicite_a_la_creation(): void
    {
        $ecole = Institution::factory()->standalone()->create();

        $reponse = $this->creer($ecole, ['libelle' => 'BTS 1', 'sans_limite' => true])->assertCreated();

        self::assertNull($reponse->json('data.effectif'));
        self::assertSame(0, $this->capaciteEnBase($reponse->json('data.id')));
    }

    public function test_sans_limite_faux_garde_le_nombre_de_places(): void
    {
        $ecole = Institution::factory()->standalone()->create();

        $id = $this->creer($ecole, ['libelle' => 'BTS 1', 'effectif' => 30, 'sans_limite' => false])->assertCreated()->json('data.id');

        self::assertSame(30, $this->capaciteEnBase($id));
    }

    public function test_sans_limite_et_un_nombre_de_places_se_contredisent_a_la_creation(): void
    {
        $ecole = Institution::factory()->standalone()->create();

        $this->creer($ecole, ['libelle' => 'BTS 1', 'effectif' => 30, 'sans_limite' => true])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['sans_limite' => 'Choisissez un nombre de places ou « Sans limite », pas les deux.']);

        self::assertSame(0, Classe::query()->withoutGlobalScope('institution')->where('institution_id', $ecole->id)->count());
    }

    public function test_sans_limite_explicite_a_la_modification(): void
    {
        $ecole = Institution::factory()->standalone()->create();
        $classe = $this->classeDe($ecole, 30);

        $this->modifier($ecole, $classe, ['sans_limite' => true])->assertOk();

        self::assertSame(0, $this->capaciteEnBase($classe->id));
    }

    public function test_une_modification_contradictoire_est_refusee(): void
    {
        $ecole = Institution::factory()->standalone()->create();
        $classe = $this->classeDe($ecole, 30);

        $this->modifier($ecole, $classe, ['effectif' => 5, 'sans_limite' => true])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['sans_limite']);

        self::assertSame(30, $this->capaciteEnBase($classe->id));
    }

    public function test_une_modification_sans_aucun_choix_reste_refusee(): void
    {
        $ecole = Institution::factory()->standalone()->create();
        $classe = $this->classeDe($ecole, 30);

        $this->modifier($ecole, $classe, [])->assertUnprocessable()->assertJsonValidationErrors(['effectif']);
        $this->modifier($ecole, $classe, ['sans_limite' => false])->assertUnprocessable()->assertJsonValidationErrors(['effectif']);

        self::assertSame(30, $this->capaciteEnBase($classe->id));
    }

    // ── CL10 : la classe et son code en un seul geste ──

    public function test_la_classe_nait_avec_son_code_quand_il_est_demande(): void
    {
        $ecole = Institution::factory()->standalone()->create();

        $reponse = $this->creer($ecole, ['libelle' => 'BTS 1', 'effectif' => 30, 'emettre_code' => true])->assertCreated();

        $code = $reponse->json('data.code_inscription');
        self::assertIsString($code);
        self::assertNotSame('', $code);
        self::assertSame($code, DB::table('classes')->where('id', $reponse->json('data.id'))->value('code_inscription'));

        // Le code ouvre la porte par code, tout de suite.
        $this->asTenant($this->apprenant($ecole, 'awa@test.ci'))->postJson('/api/me/inscriptions', ['code' => $code])->assertStatus(201);
    }

    public function test_sans_la_demande_aucun_code_n_est_emis(): void
    {
        $ecole = Institution::factory()->standalone()->create();

        foreach ([[], ['emettre_code' => false]] as $i => $surcharge) {
            $reponse = $this->creer($ecole, ['libelle' => "BTS {$i}", 'sans_limite' => true, ...$surcharge])->assertCreated();

            self::assertArrayHasKey('code_inscription', (array) $reponse->json('data'));
            self::assertNull($reponse->json('data.code_inscription'));
            self::assertNull(DB::table('classes')->where('id', $reponse->json('data.id'))->value('code_inscription'));
        }
    }

    public function test_en_ecole_klassci_rien_n_est_cree_meme_avec_le_code(): void
    {
        $ecole = Institution::factory()->create();

        $this->creer($ecole, ['libelle' => 'BTS 1', 'sans_limite' => true, 'emettre_code' => true])
            ->assertForbidden()
            ->assertJsonPath('reason', 'catalogue_managed_by_klassci');

        self::assertSame(0, Classe::query()->withoutGlobalScope('institution')->where('institution_id', $ecole->id)->count());
    }

    // ── Contrat ──

    public function test_la_spec_decrit_le_choix_et_le_code(): void
    {
        $schemas = Yaml::parseFile(base_path('docs/openapi.yaml'))['components']['schemas'];

        self::assertSame('boolean', $schemas['ClasseInput']['properties']['sans_limite']['type']);
        self::assertSame('boolean', $schemas['ClasseInput']['properties']['emettre_code']['type']);
        $cree = $schemas['ClasseCreated']['properties']['data']['properties']['code_inscription'];
        self::assertSame('string', $cree['type']);
        self::assertTrue($cree['nullable']);
    }

    // ── Harnais ──

    /** @param  array<string, mixed>  $charge */
    private function creer(Institution $ecole, array $charge): TestResponse
    {
        return $this->asTenant($this->responsable($ecole))->postJson('/api/classes', $charge);
    }

    /** @param  array<string, mixed>  $charge */
    private function modifier(Institution $ecole, Classe $classe, array $charge): TestResponse
    {
        return $this->asTenant($this->responsable($ecole))->putJson("/api/classes/{$classe->id}/capacite", $charge);
    }

    private function classeDe(Institution $ecole, int $capacite): Classe
    {
        return Classe::factory()->create(['institution_id' => $ecole->id, 'klassci_id' => null, 'effectif' => $capacite]);
    }

    private function responsable(Institution $ecole): User
    {
        // Sans jeton KLASSCI : la re-synchronisation n'a rien à faire ici.
        return User::factory()->create(['institution_id' => $ecole->id, 'role' => 'superAdmin', 'klassci_token' => null]);
    }

    private function capaciteEnBase(mixed $classeId): int
    {
        return (int) DB::table('classes')->where('id', $classeId)->value('effectif');
    }
}
