<?php

declare(strict_types=1);

namespace Tests\Feature\Visio;

use App\Enums\ConsentPurpose;
use App\Models\Consent;
use App\Models\Institution;
use App\Models\Seance;
use App\Models\User;
use App\Services\Visio\Recording\RecordingConsentGuard;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LogicException;
use Tests\TestCase;

/**
 * frontend_lms#913 (F1) — `RecordingConsentGuard` lit les consentements EN LOT : plusieurs comptes,
 * séances et finalités en une requête. Une seule règle (#716, #1917) : le DERNIER consentement (par
 * `id`) donné au plus tard à l'instant lu, propre à la séance ou sans séance, accordé et non retiré.
 *
 * Deux preuves :
 * - la règle est figée sur un jeu varié, cas par cas, pour les deux formes ;
 * - la forme en lot rend, pour chaque triplet (compte, finalité, séance) et chaque instant, ce que rend
 *   la forme unitaire : les lignes lues pour un AUTRE compte ou une AUTRE séance du lot n'y entrent pas.
 *
 * Le jeu couvre deux écoles : un accord global, un refus propre à une séance qui le contredit, un
 * accord retiré par une ligne plus récente, une ligne accordée mais marquée retirée, un accord à venir,
 * un compte sans aucune ligne.
 */
final class LesConsentementsSeLisentEnLotTest extends TestCase
{
    use RefreshDatabase;

    private RecordingConsentGuard $garde;

    /** @var array<string, User> */
    private array $comptes = [];

    /** @var array<string, Seance> */
    private array $seances = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-20 10:00:00', 'UTC'));
        $this->garde = $this->app->make(RecordingConsentGuard::class);
        $this->jeu();
    }

    public function test_la_regle_est_figee_pour_les_deux_formes(): void
    {
        $cas = [
            ['un refus propre à la séance contredit l\'accord global', 'lanceur1', ConsentPurpose::Diffusion, 'S1', null, false],
            ['l\'accord global vaut pour une autre séance', 'lanceur1', ConsentPurpose::Diffusion, 'S2', null, true],
            ['sans séance, la ligne la plus récente de toutes fait foi', 'lanceur1', ConsentPurpose::Diffusion, null, null, false],
            ['un retrait plus récent l\'emporte', 'lanceur1', ConsentPurpose::Reutilisation, 'S1', null, false],
            ['avant le retrait, l\'accord valait', 'lanceur1', ConsentPurpose::Reutilisation, 'S1', '-2 days', true],
            ['une ligne d\'une autre séance ne compte pas', 'lanceur1', ConsentPurpose::Capture, 'S1', null, false],
            ['une ligne propre à la séance compte', 'lanceur1', ConsentPurpose::Capture, 'S2', null, true],
            ['accordée mais marquée retirée : refusé', 'lanceur2', ConsentPurpose::Diffusion, 'S1', null, false],
            ['accord propre à la séance', 'lanceur2', ConsentPurpose::Diffusion, 'S2', null, true],
            ['avant l\'accord propre à la séance, rien', 'lanceur2', ConsentPurpose::Diffusion, 'S2', '-4 days', false],
            ['un accord à venir ne vaut pas encore', 'lanceur2', ConsentPurpose::Reutilisation, 'S2', null, false],
            ['l\'accord à venir vaut à son heure', 'lanceur2', ConsentPurpose::Reutilisation, 'S2', '+2 days', true],
            ['aucune ligne : refusé', 'eleve', ConsentPurpose::Diffusion, 'S1', null, false],
            ['autre école, accord propre à sa séance', 'lanceurB', ConsentPurpose::Diffusion, 'S3', null, true],
            ['autre école, accord global', 'lanceurB', ConsentPurpose::Diffusion, 'S1', null, true],
        ];

        foreach ($cas as [$libelle, $compte, $finalite, $seance, $decalage, $attendu]) {
            $at = $decalage === null ? null : Carbon::now()->modify($decalage);
            $userId = $this->comptes[$compte]->id;
            $seanceId = $seance === null ? null : $this->seances[$seance]->id;
            $lot = $this->garde->grantedByAccounts([$userId], [$finalite], $seanceId === null ? null : [$seanceId], $at);

            self::assertSame($attendu, $this->garde->grantedByAccount($userId, $finalite, $seanceId, $at), 'forme unitaire : '.$libelle);
            self::assertSame($attendu, $lot->accorde($userId, $finalite, $seanceId), 'forme en lot : '.$libelle);
        }
    }

    public function test_la_forme_en_lot_rend_ce_que_rend_la_forme_unitaire(): void
    {
        $comptes = array_values(array_map(static fn (User $compte): int => $compte->id, $this->comptes));
        $seances = array_values(array_map(static fn (Seance $seance): int => $seance->id, $this->seances));
        $verifies = 0;

        foreach ([null, '-4 days', '-2 days', '+2 days'] as $decalage) {
            $at = $decalage === null ? null : Carbon::now()->modify($decalage);
            $parSeance = $this->garde->grantedByAccounts($comptes, ConsentPurpose::cases(), $seances, $at);
            $sansSeance = $this->garde->grantedByAccounts($comptes, ConsentPurpose::cases(), null, $at);

            foreach ($comptes as $compte) {
                foreach (ConsentPurpose::cases() as $finalite) {
                    foreach ([...$seances, null] as $seance) {
                        $lot = $seance === null ? $sansSeance : $parSeance;
                        self::assertSame(
                            $this->garde->grantedByAccount($compte, $finalite, $seance, $at),
                            $lot->accorde($compte, $finalite, $seance),
                            sprintf('compte %d, %s, séance %s, instant %s', $compte, $finalite->value, $seance ?? 'aucune', $decalage ?? 'présent'),
                        );
                        $verifies++;
                    }
                }
            }
        }

        self::assertSame(4 * count($comptes) * count(ConsentPurpose::cases()) * (count($seances) + 1), $verifies);
    }

    public function test_un_triplet_hors_de_la_lecture_est_une_erreur_et_non_un_refus(): void
    {
        $lanceur = $this->comptes['lanceur1']->id;
        $lot = $this->garde->grantedByAccounts([$lanceur], [ConsentPurpose::Diffusion], [$this->seances['S2']->id]);

        $this->assertLogicException(fn () => $lot->accorde($lanceur, ConsentPurpose::Diffusion, $this->seances['S1']->id));
        $this->assertLogicException(fn () => $lot->accorde($lanceur, ConsentPurpose::Diffusion, null));
        $this->assertLogicException(fn () => $lot->accorde($lanceur, ConsentPurpose::Reutilisation, $this->seances['S2']->id));
        $this->assertLogicException(fn () => $lot->accorde($this->comptes['lanceur2']->id, ConsentPurpose::Diffusion, $this->seances['S2']->id));
    }

    private function assertLogicException(callable $lecture): void
    {
        try {
            $lecture();
        } catch (LogicException) {
            $this->addToAssertionCount(1);

            return;
        }
        self::fail('un triplet non lu doit lever une LogicException, pas rendre un refus silencieux');
    }

    /** Les lignes, dans l'ordre des `id` : c'est l'ordre qui départage. */
    private function jeu(): void
    {
        $a = Institution::factory()->standalone()->create();
        $b = Institution::factory()->standalone()->create();
        foreach (['lanceur1' => $a, 'lanceur2' => $a, 'eleve' => $a, 'lanceurB' => $b] as $nom => $ecole) {
            $this->comptes[$nom] = User::factory()->for($ecole)->create(['role' => $nom === 'eleve' ? 'etudiant' : 'enseignant']);
        }
        foreach (['S1' => $a, 'S2' => $a, 'S3' => $b] as $nom => $ecole) {
            $this->seances[$nom] = Seance::factory()->forInstitution($ecole)->create();
        }

        $this->ligne('lanceur1', ConsentPurpose::Diffusion, null, true, '-10 days');
        $this->ligne('lanceur1', ConsentPurpose::Diffusion, 'S1', false, '-5 days');
        $this->ligne('lanceur1', ConsentPurpose::Reutilisation, null, true, '-3 days');
        $this->ligne('lanceur1', ConsentPurpose::Reutilisation, null, false, '-1 day');
        $this->ligne('lanceur1', ConsentPurpose::Capture, 'S2', true, '-10 days');
        $this->ligne('lanceur2', ConsentPurpose::Diffusion, 'S2', true, '-2 days');
        $this->ligne('lanceur2', ConsentPurpose::Reutilisation, null, true, '+1 day');
        $this->ligne('lanceur2', ConsentPurpose::Diffusion, 'S1', true, '-1 day', retiree: true);
        $this->ligne('lanceurB', ConsentPurpose::Diffusion, null, true, '-10 days');
        $this->ligne('lanceurB', ConsentPurpose::Diffusion, 'S3', true, '-10 days');
    }

    private function ligne(string $compte, ConsentPurpose $finalite, ?string $seance, bool $accorde, string $quand, bool $retiree = false): void
    {
        $user = $this->comptes[$compte];
        $instant = Carbon::now()->modify($quand);
        Consent::query()->create([
            'institution_id' => $user->institution_id,
            'user_id' => $user->id,
            'seance_id' => $seance === null ? null : $this->seances[$seance]->id,
            'purpose' => $finalite,
            'granted' => $accorde,
            'granted_at' => $instant,
            'revoked_at' => ! $accorde || $retiree ? $instant : null,
            'actor_user_id' => $user->id,
        ]);
    }
}
