<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Enums\InstitutionMode;
use App\Models\Institution;
use App\Models\PreferenceDeNotification;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\ActsAsTenantUser;
use Tests\Concerns\BuildsEcoleIndependante;
use Tests\Concerns\ValidatesAgainstOpenApi;
use Tests\TestCase;

/**
 * front#914, lms#1936 (R1) : la préférence « rappels de séance » d'un compte, enregistrée sur le serveur
 * (`GET|PUT /api/lms/notifications/mes-preferences`). Avant, les Paramètres la gardaient dans le seul navigateur.
 *
 * Le compte ne lit et n'écrit que LA SIENNE : la route ne prend aucun identifiant de compte. Sans ligne, les rappels
 * sont actifs. La ligne porte l'établissement du compte. Vraie route, vrai jeton, dans les deux volets.
 */
final class PreferenceDeRappelTest extends TestCase
{
    use ActsAsTenantUser;
    use BuildsEcoleIndependante;
    use RefreshDatabase;
    use ValidatesAgainstOpenApi;

    private const CHEMIN = '/lms/notifications/mes-preferences';

    private const URL = '/api/lms/notifications/mes-preferences';

    public function test_un_compte_lit_ses_rappels_actifs_puis_les_coupe_et_les_retrouve_coupes(): void
    {
        foreach ($this->comptesDesDeuxVolets() as $volet => $compte) {
            $this->lire($compte)->assertOk()->assertJsonPath('data.rappels_de_seance', true);
            $this->regler($compte, false)->assertOk()->assertJsonPath('data.rappels_de_seance', false);
            $this->lire($compte)->assertOk()->assertJsonPath('data.rappels_de_seance', false);
            $this->regler($compte, true)->assertOk()->assertJsonPath('data.rappels_de_seance', true);

            $ligne = PreferenceDeNotification::query()->withoutGlobalScopes()->where('user_id', $compte->id)->sole();
            self::assertSame((int) $compte->institution_id, (int) $ligne->institution_id, $volet);
            self::assertTrue($ligne->rappels_de_seance, $volet);
        }
    }

    public function test_couper_ses_rappels_ne_touche_ni_un_camarade_ni_une_autre_ecole(): void
    {
        $ecole = $this->ecole();
        $moi = $this->membre($ecole, 'etudiant');
        $camarade = $this->membre($ecole, 'etudiant');
        $ailleurs = $this->compteKlassci($this->ecole(InstitutionMode::Klassci), 'etudiant');

        $this->regler($moi, false)->assertOk();

        $this->lire($camarade)->assertOk()->assertJsonPath('data.rappels_de_seance', true);
        $this->lire($ailleurs)->assertOk()->assertJsonPath('data.rappels_de_seance', true);
        $lignes = PreferenceDeNotification::query()->withoutGlobalScopes()->pluck('user_id')->all();
        self::assertSame([$moi->id], array_map('intval', $lignes));
    }

    public function test_regler_deux_fois_garde_une_seule_ligne(): void
    {
        $compte = $this->membre($this->ecole(), 'enseignant');

        $this->regler($compte, false)->assertOk();
        $this->regler($compte, false)->assertOk();
        $this->regler($compte, true)->assertOk();

        self::assertSame(1, PreferenceDeNotification::query()->withoutGlobalScopes()->where('user_id', $compte->id)->count());
    }

    public function test_une_saisie_qui_n_est_pas_un_booleen_est_refusee_et_rien_n_est_ecrit(): void
    {
        $compte = $this->membre($this->ecole(), 'enseignant');

        foreach ([[], ['rappels_de_seance' => 'oui'], ['rappels_de_seance' => null], ['rappels_de_seance' => 2]] as $saisie) {
            $reponse = $this->asTenant($compte)->putJson(self::URL, $saisie);
            $reponse->assertUnprocessable();
            $this->assertMatchesOpenApiResponse($reponse, self::CHEMIN, 'put');
        }

        self::assertSame(0, PreferenceDeNotification::query()->withoutGlobalScopes()->count());
    }

    public function test_l_anonyme_est_refuse_et_un_compte_sans_ecole_n_a_pas_de_rappels_a_regler(): void
    {
        $this->anonyme()->getJson(self::URL)->assertUnauthorized();
        $this->anonyme()->putJson(self::URL, ['rappels_de_seance' => false])->assertUnauthorized();

        $supradmin = User::factory()->create(['institution_id' => null, 'role' => 'supradmin']);
        $this->asTenant($supradmin)->getJson(self::URL)->assertForbidden()->assertJsonPath('reason', 'no_institution');
        $this->asTenant($supradmin)->putJson(self::URL, ['rappels_de_seance' => false])->assertForbidden();

        self::assertSame(0, PreferenceDeNotification::query()->withoutGlobalScopes()->count());
    }

    /**
     * Un apprenant d'une école créée depuis KLASSCI, un enseignant d'une école créée depuis le LMS.
     *
     * @return array<string, User>
     */
    private function comptesDesDeuxVolets(): array
    {
        return [
            'apprenant, école KLASSCI' => $this->compteKlassci($this->ecole(InstitutionMode::Klassci), 'etudiant'),
            'enseignant, école autonome' => $this->membre($this->ecole(), 'enseignant'),
        ];
    }

    /** Un compte tel que la connexion KLASSCI le crée : la fabrique pose ses identités KLASSCI. */
    private function compteKlassci(Institution $ecole, string $role): User
    {
        return User::factory()->create(['institution_id' => $ecole->getKey(), 'role' => $role]);
    }

    private function lire(User $compte): TestResponse
    {
        $reponse = $this->asTenant($compte)->getJson(self::URL);
        $this->assertMatchesOpenApiResponse($reponse, self::CHEMIN, 'get');

        return $reponse;
    }

    private function regler(User $compte, bool $actifs): TestResponse
    {
        $reponse = $this->asTenant($compte)->putJson(self::URL, ['rappels_de_seance' => $actifs]);
        $this->assertMatchesOpenApiResponse($reponse, self::CHEMIN, 'put');

        return $reponse;
    }
}
