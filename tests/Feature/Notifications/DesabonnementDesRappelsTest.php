<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Enums\InstitutionMode;
use App\Models\PreferenceDeNotification;
use App\Models\User;
use App\Services\Notification\Preferences\LienDeDesabonnement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\ActsAsTenantUser;
use Tests\Concerns\BuildsEcoleIndependante;
use Tests\Concerns\ValidatesAgainstOpenApi;
use Tests\TestCase;

/**
 * lms#1936 (R1), décision P9 : couper ses rappels de séance sans se connecter, par un lien SIGNÉ propre au compte.
 *
 * - La messagerie poste directement vers l'API (`List-Unsubscribe-Post: List-Unsubscribe=One-Click`, RFC 8058) :
 *   `POST /api/rappels/desabonnement/{compte}` coupe, `DELETE` réactive. Le corps de la RFC est ignoré.
 * - La page du front porte la MÊME signature et attend un clic : elle poste vers la même porte.
 * - Un GET (l'antivirus qui suit le lien) ne coupe rien. Un lien altéré, détourné vers un autre compte ou expiré est
 *   refusé (403) ; un compte supprimé n'est plus atteint (404). Les essais sont bornés par IP.
 *
 * La porte est publique : aucun tenant n'est posé, la ligne porte l'établissement du compte, explicitement.
 */
final class DesabonnementDesRappelsTest extends TestCase
{
    use ActsAsTenantUser;
    use BuildsEcoleIndependante;
    use RefreshDatabase;
    use ValidatesAgainstOpenApi;

    private const CHEMIN = '/rappels/desabonnement/{compte}';

    private const PREFERENCES = '/api/lms/notifications/mes-preferences';

    public function test_la_messagerie_coupe_les_rappels_sans_connexion_puis_la_page_les_reactive(): void
    {
        foreach ([
            'apprenant, école KLASSCI' => User::factory()->create(['institution_id' => $this->ecole(InstitutionMode::Klassci)->getKey(), 'role' => 'etudiant']),
            'enseignant, école autonome' => $this->membre($this->ecole(), 'enseignant'),
        ] as $volet => $compte) {
            $lien = $this->liens()->pourLaMessagerie($compte);

            // Le corps exact d'un client de messagerie (RFC 8058, § 3.1), en formulaire.
            $coupe = $this->anonyme()->post($lien, ['List-Unsubscribe' => 'One-Click']);
            $coupe->assertOk()->assertJsonPath('data.rappels_de_seance', false);
            $this->assertMatchesOpenApiResponse($coupe, self::CHEMIN, 'post');
            $this->asTenant($compte)->getJson(self::PREFERENCES)->assertJsonPath('data.rappels_de_seance', false);

            $ligne = PreferenceDeNotification::query()->withoutGlobalScopes()->where('user_id', $compte->id)->sole();
            self::assertSame((int) $compte->institution_id, (int) $ligne->institution_id, $volet);

            $reactive = $this->anonyme()->deleteJson($lien);
            $reactive->assertOk()->assertJsonPath('data.rappels_de_seance', true);
            $this->assertMatchesOpenApiResponse($reactive, self::CHEMIN, 'delete');
            $this->asTenant($compte)->getJson(self::PREFERENCES)->assertJsonPath('data.rappels_de_seance', true);
        }
    }

    public function test_le_lien_de_la_page_mene_a_la_meme_porte_signee(): void
    {
        $compte = $this->membre($this->ecole(), 'etudiant');

        $page = $this->liens()->pourLaPage($compte);

        // L'adresse du front de phpunit.xml (`ACTIVATION_URL_FRONT`), la page, le compte ; la signature en requête.
        self::assertStringStartsWith('https://lms.test/rappels/desabonnement/'.$compte->id.'?', $page);
        $requete = parse_url($page, PHP_URL_QUERY);
        self::assertIsString($requete);
        self::assertStringContainsString('signature=', $requete);

        // Ce que la page envoie au clic : le même chemin et la même requête, sous `/api`.
        $this->anonyme()->postJson('/api/rappels/desabonnement/'.$compte->id.'?'.$requete)
            ->assertOk()->assertJsonPath('data.rappels_de_seance', false);
    }

    public function test_un_simple_get_du_lien_ne_coupe_rien(): void
    {
        $compte = $this->membre($this->ecole(), 'etudiant');
        $lien = $this->liens()->pourLaMessagerie($compte);

        // Un antivirus de messagerie qui suit le lien : il lit, il ne poste pas.
        $this->anonyme()->get($lien)->assertStatus(405);

        self::assertSame(0, PreferenceDeNotification::query()->withoutGlobalScopes()->count());
        $this->asTenant($compte)->getJson(self::PREFERENCES)->assertJsonPath('data.rappels_de_seance', true);
    }

    public function test_un_lien_altere_ou_detourne_vers_un_autre_compte_ne_coupe_rien(): void
    {
        $ecole = $this->ecole();
        $titulaire = $this->membre($ecole, 'etudiant');
        $autre = $this->membre($ecole, 'etudiant');
        $lien = $this->liens()->pourLaMessagerie($titulaire);

        $altere = preg_replace_callback('/signature=([0-9a-f])/', static fn (array $m): string => 'signature='.($m[1] === 'a' ? 'b' : 'a'), $lien);
        self::assertIsString($altere);
        self::assertNotSame($lien, $altere);
        $refus = $this->anonyme()->postJson($altere);
        $refus->assertForbidden();
        $this->assertMatchesOpenApiResponse($refus, self::CHEMIN, 'post');

        // La signature du titulaire, posée sur le chemin d'un autre compte.
        $detourne = str_replace('/desabonnement/'.$titulaire->id.'?', '/desabonnement/'.$autre->id.'?', $lien);
        self::assertNotSame($lien, $detourne);
        $this->anonyme()->postJson($detourne)->assertForbidden();
        $this->anonyme()->deleteJson($detourne)->assertForbidden();

        self::assertSame(0, PreferenceDeNotification::query()->withoutGlobalScopes()->count());
    }

    public function test_un_lien_expire_ne_coupe_plus_rien(): void
    {
        $compte = $this->membre($this->ecole(), 'etudiant');
        $lien = $this->liens()->pourLaMessagerie($compte);

        $this->travel(LienDeDesabonnement::JOURS_PAR_DEFAUT + 1)->days();

        $this->anonyme()->postJson($lien)->assertForbidden();
        self::assertSame(0, PreferenceDeNotification::query()->withoutGlobalScopes()->count());
    }

    public function test_un_compte_supprime_n_est_plus_atteint(): void
    {
        $compte = $this->membre($this->ecole(), 'etudiant');
        $lien = $this->liens()->pourLaMessagerie($compte);

        $compte->delete();

        $reponse = $this->anonyme()->postJson($lien);
        $reponse->assertNotFound();
        $this->assertMatchesOpenApiResponse($reponse, self::CHEMIN, 'post');
        self::assertSame(0, PreferenceDeNotification::query()->withoutGlobalScopes()->count());
    }

    public function test_les_essais_sont_bornes_par_ip(): void
    {
        $compte = $this->membre($this->ecole(), 'etudiant');
        $faux = '/api/rappels/desabonnement/'.$compte->id.'?expires=9999999999&signature=faux';

        for ($essai = 1; $essai <= 10; $essai++) {
            $this->anonyme()->postJson($faux)->assertForbidden();
        }

        $reponse = $this->anonyme()->postJson($faux);
        $reponse->assertTooManyRequests();
        $this->assertMatchesOpenApiResponse($reponse, self::CHEMIN, 'post');
    }

    private function liens(): LienDeDesabonnement
    {
        return $this->app->make(LienDeDesabonnement::class);
    }
}
