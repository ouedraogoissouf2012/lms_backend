<?php

declare(strict_types=1);

namespace Tests\Feature\Rappels;

use App\Enums\InstitutionMode;
use App\Models\AuditLog;
use App\Models\Institution;
use App\Models\User;
use App\Services\Rappels\ReglagesDesRappels;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\ActsAsTenantUser;
use Tests\Concerns\BuildsEcoleIndependante;
use Tests\Concerns\ValidatesAgainstOpenApi;
use Tests\TestCase;

/**
 * lms#1936 (R3, décisions P6, P7 et P3) : les réglages des rappels de séance de l'école,
 * `GET|PUT /api/lms/rappels/reglages`. Rangés sous `institutions.settings.rappels`, les délais dans une liste
 * FERMÉE ; l'administration les règle, le coordinateur les consulte. Dans les deux volets (école KLASSCI, école
 * autonome) : le réglage est celui de l'école, quel que soit le volet. Vraie route, vrai jeton.
 */
final class ReglagesDesRappelsTest extends TestCase
{
    use ActsAsTenantUser;
    use BuildsEcoleIndependante;
    use RefreshDatabase;
    use ValidatesAgainstOpenApi;

    private const CHEMIN = '/lms/rappels/reglages';

    private const URL = '/api/lms/rappels/reglages';

    /** La maquette validée (25/12) : la veille et 15 min avant, aux apprenants et à l'enseignant, facultatives comprises. */
    private const DEFAUT = [
        'actifs' => true, 'premier_rappel_minutes' => 1440, 'second_rappel_minutes' => 15,
        'apprenants' => true, 'enseignant' => true, 'facultatives' => true,
    ];

    private const REGLES = [
        'actifs' => true, 'premier_rappel_minutes' => 720, 'second_rappel_minutes' => 0,
        'apprenants' => true, 'enseignant' => false, 'facultatives' => false,
    ];

    /** @return array<string, array{InstitutionMode}> */
    public static function volets(): array
    {
        return ['école KLASSCI' => [InstitutionMode::Klassci], 'école autonome' => [InstitutionMode::Standalone]];
    }

    #[DataProvider('volets')]
    public function test_l_admin_lit_le_defaut_puis_regle_ses_rappels_sans_perdre_ses_autres_reglages(InstitutionMode $volet): void
    {
        $ecole = $this->ecole($volet);
        $ecole->forceFill(['settings' => ['seuil_reussite' => 12, 'presence' => ['seuil_pourcentage' => 60]]])->save();
        $admin = $this->membre($ecole, $volet === InstitutionMode::Klassci ? 'superAdmin' : 'admin');

        $this->lire($admin)->assertOk()->assertJsonPath('data', self::DEFAUT);
        $this->regler($admin, self::REGLES)->assertOk()->assertJsonPath('data', self::REGLES);
        $this->lire($admin)->assertOk()->assertJsonPath('data', self::REGLES);

        // assertEquals : une colonne JSON de MySQL ne garde pas l'ordre des clés.
        self::assertEquals(
            ['seuil_reussite' => 12, 'presence' => ['seuil_pourcentage' => 60], 'rappels' => self::REGLES],
            Institution::query()->findOrFail($ecole->id)->settings,
        );
        $journal = AuditLog::query()->where('action', 'rappels_settings_updated')->sole();
        self::assertSame($admin->id, $journal->user_id);
        self::assertEquals(['avant' => self::DEFAUT, 'apres' => self::REGLES], $journal->after);
    }

    /** Une valeur hors de la liste fermée, un booléen qui n'en est pas un, une clé absente : 422, rien n'est écrit. */
    public function test_une_saisie_hors_liste_ou_incomplete_est_refusee_et_rien_n_est_ecrit(): void
    {
        $ecole = $this->ecole();
        $admin = $this->membre($ecole, 'admin');
        $avant = Institution::query()->findOrFail($ecole->id)->settings;

        $refusees = [
            ['premier_rappel_minutes' => 600] + self::REGLES,
            ['second_rappel_minutes' => 45] + self::REGLES,
            ['premier_rappel_minutes' => 60] + self::REGLES,
            ['actifs' => 'oui'] + self::REGLES,
            array_diff_key(self::REGLES, ['facultatives' => true]),
            [],
        ];
        foreach ($refusees as $saisie) {
            $this->regler($admin, $saisie)->assertUnprocessable();
        }

        self::assertEquals($avant, Institution::query()->findOrFail($ecole->id)->settings);
        self::assertSame(0, AuditLog::query()->where('action', 'rappels_settings_updated')->count());
    }

    /** Une valeur stockée hors liste (écrite à la main, ou par une version future) retombe sur son défaut, seule. */
    public function test_une_valeur_stockee_hors_liste_retombe_sur_son_defaut(): void
    {
        $ecole = $this->ecole();
        $ecole->forceFill(['settings' => ['rappels' => [
            'actifs' => 'oui', 'premier_rappel_minutes' => 999, 'second_rappel_minutes' => 30,
            // 0 n'est pas un booléen : il ne vaut pas « non », il retombe sur le défaut (oui).
            'apprenants' => false, 'enseignant' => 0, 'facultatives' => false,
        ]]])->save();

        $this->lire($this->membre($ecole, 'admin'))->assertOk()->assertJsonPath('data', [
            'actifs' => true, 'premier_rappel_minutes' => 1440, 'second_rappel_minutes' => 30,
            'apprenants' => false, 'enseignant' => true, 'facultatives' => false,
        ]);
    }

    /** Le réglage d'une école ne change rien pour une autre, lu par la route comme par le service. */
    public function test_le_reglage_d_une_ecole_est_sans_effet_sur_une_autre(): void
    {
        $reglee = $this->ecole();
        $autre = $this->ecole(InstitutionMode::Klassci);

        $this->regler($this->membre($reglee, 'admin'), self::REGLES)->assertOk();

        $this->lire($this->membre($autre, 'superAdmin'))->assertOk()->assertJsonPath('data', self::DEFAUT);
        self::assertSame(self::REGLES, ReglagesDesRappels::deLEcole($reglee->id)->enTableau());
        self::assertSame(self::DEFAUT, ReglagesDesRappels::deLEcole($autre->id)->enTableau());
        self::assertSame(self::DEFAUT, ReglagesDesRappels::deLEcole(null)->enTableau());
    }

    /** P7 : l'admin règle, le coordinateur consulte ; l'enseignant et l'apprenant n'y ont pas accès. */
    #[DataProvider('volets')]
    public function test_le_coordinateur_consulte_sans_regler_et_le_reste_de_l_ecole_n_y_a_pas_acces(InstitutionMode $volet): void
    {
        $ecole = $this->ecole($volet);

        $coordinateur = $this->membre($ecole, 'coordinateur');
        $this->lire($coordinateur)->assertOk()->assertJsonPath('data', self::DEFAUT);
        $this->regler($coordinateur, self::REGLES)->assertForbidden();

        foreach (['enseignant', 'etudiant'] as $role) {
            $membre = $this->membre($ecole, $role);
            $this->lire($membre)->assertForbidden();
            $this->regler($membre, self::REGLES)->assertForbidden();
        }
        $this->anonyme()->getJson(self::URL)->assertUnauthorized();

        self::assertNull(Institution::query()->findOrFail($ecole->id)->settings['rappels'] ?? null);
    }

    private function lire(User $lecteur): TestResponse
    {
        $reponse = $this->asTenant($lecteur)->getJson(self::URL);
        $this->assertMatchesOpenApiResponse($reponse, self::CHEMIN, 'get');

        return $reponse;
    }

    /** @param  array<string, mixed>  $reglages */
    private function regler(User $auteur, array $reglages): TestResponse
    {
        $reponse = $this->asTenant($auteur)->putJson(self::URL, $reglages);
        $this->assertMatchesOpenApiResponse($reponse, self::CHEMIN, 'put');

        return $reponse;
    }
}
