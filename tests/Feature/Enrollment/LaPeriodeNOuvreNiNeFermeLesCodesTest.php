<?php

declare(strict_types=1);

namespace Tests\Feature\Enrollment;

use App\Enums\InstitutionMode;
use App\Enums\TrainingSessionStatus;
use App\Models\Classe;
use App\Models\Institution;
use App\Models\TrainingSession;
use App\Models\User;
use Database\Factories\TrainingSessionFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\ActsAsTenantUser;
use Tests\Concerns\PreparesClasseWithCode;
use Tests\TestCase;

/**
 * #1977 — décision du user du 01/01/2027 (frontend_lms#921) : un code d'inscription n'est refusé
 * QUE si la classe est archivée ou pleine, comme son statut depuis #1911. La Période de la classe ne
 * décide plus rien : close, en brouillon, supprimée ou hors de sa fenêtre d'inscription, elle laisse
 * le code ouvert. Remplace `PeriodeCloseFermeLesCodesTest` (#897) et `FenetreDInscriptionParCodeTest`
 * (#1208), qui disaient le contraire.
 *
 * Les deux portes (ADR-803-03) : l'anonyme, par l'en-tête de l'école, et l'authentifiée, par un VRAI
 * jeton Bearer. Les deux volets : une école autonome reçoit ; une école KLASSCI refuse tout code, sa
 * liste des apprenants venant de KLASSCI. Deux écoles : un code ne sert que dans la sienne.
 */
final class LaPeriodeNOuvreNiNeFermeLesCodesTest extends TestCase
{
    use ActsAsTenantUser;
    use PreparesClasseWithCode;
    use RefreshDatabase;

    /** L'anonyme crée un compte à activer (202) ; l'authentifiée inscrit le compte du jeton (201). */
    private const ACCEPTE = ['anonyme' => 202, 'authentifiee' => 201];

    /** @return iterable<string, array{0: string, 1: callable(): TrainingSessionFactory, 2: bool}> */
    public static function periodes(): iterable
    {
        $portes = ['porte anonyme' => 'anonyme', 'porte authentifiée' => 'authentifiee'];
        $periodes = [
            'annulée' => [static fn () => TrainingSession::factory()->inscriptionsOuvertes()->state(['status' => TrainingSessionStatus::Annulee]), false],
            'clôturée' => [static fn () => TrainingSession::factory()->inscriptionsOuvertes()->state(['status' => TrainingSessionStatus::Cloturee]), false],
            'archivée' => [static fn () => TrainingSession::factory()->inscriptionsOuvertes()->state(['status' => TrainingSessionStatus::Archivee]), false],
            'purgée' => [static fn () => TrainingSession::factory()->inscriptionsOuvertes()->state(['status' => TrainingSessionStatus::Purgee]), false],
            'en brouillon' => [static fn () => TrainingSession::factory()->inscriptionsOuvertes(), false],
            'publiée, fenêtre pas encore ouverte' => [static fn () => TrainingSession::factory()->publiee()->inscriptionsAVenir(), false],
            'publiée, fenêtre fermée' => [static fn () => TrainingSession::factory()->publiee()->inscriptionsCloses(), false],
            'clôturée puis supprimée' => [static fn () => TrainingSession::factory()->inscriptionsCloses()->state(['status' => TrainingSessionStatus::Cloturee]), true],
            'témoin : publiée dans sa fenêtre' => [static fn () => TrainingSession::factory()->publiee()->inscriptionsOuvertes(), false],
        ];
        foreach ($portes as $nomPorte => $porte) {
            foreach ($periodes as $nomPeriode => [$fabrique, $supprimee]) {
                yield "{$nomPorte}, période {$nomPeriode}" => [$porte, $fabrique, $supprimee];
            }
        }
    }

    /** @param callable(): TrainingSessionFactory $fabrique */
    #[DataProvider('periodes')]
    public function test_la_periode_de_la_classe_ne_ferme_plus_son_code(string $porte, callable $fabrique, bool $supprimee): void
    {
        [$ecole, $code, $classe] = $this->classeAvecCode();
        $this->rattacher($classe, $ecole, $fabrique(), $supprimee);

        $this->inscrire($porte, $ecole, $code)->assertStatus(self::ACCEPTE[$porte])->assertJsonPath('success', true);
        self::assertSame(1, $this->adhesions($classe));
    }

    /** Deux écoles, chacune sa classe sous une Période close : un code ne sert que dans la sienne. */
    #[DataProvider('portes')]
    public function test_deux_ecoles_chaque_code_reste_dans_la_sienne(string $porte): void
    {
        [$ecoleA, $codeA, $classeA] = $this->classeAvecCode();
        $this->rattacher($classeA, $ecoleA, $this->close(), false);
        [$ecoleB, $codeB, $classeB] = $this->classeAvecCode();
        $this->rattacher($classeB, $ecoleB, $this->close(), false);
        self::assertNotSame($codeA, $codeB, 'Tirage identique : le test ne mesurerait rien.');

        $this->inscrire($porte, $ecoleB, $codeA, 'b@test.ci')->assertNotFound();
        self::assertSame(0, $this->adhesions($classeA) + $this->adhesions($classeB));

        $this->inscrire($porte, $ecoleA, $codeA, 'a@test.ci')->assertStatus(self::ACCEPTE[$porte]);
        $this->inscrire($porte, $ecoleB, $codeB, 'b@test.ci')->assertStatus(self::ACCEPTE[$porte]);
        self::assertSame([1, 1], [$this->adhesions($classeA), $this->adhesions($classeB)]);
        self::assertSame(
            [$ecoleA->id, $ecoleB->id],
            [User::query()->withoutGlobalScopes()->where('email', 'a@test.ci')->value('institution_id'), User::query()->withoutGlobalScopes()->where('email', 'b@test.ci')->value('institution_id')],
        );
    }

    /** Ce qui refuse encore : la classe archivée, par le MÊME 404 qu'un code inconnu, Période close ou non. */
    #[DataProvider('portes')]
    public function test_une_classe_archivee_refuse_comme_un_code_inconnu(string $porte): void
    {
        [$ecole, $code, $classe] = $this->classeAvecCode();
        $this->rattacher($classe, $ecole, $this->close(), false);
        $classe->forceFill(['archivee_le' => now()])->save();

        $archivee = $this->inscrire($porte, $ecole, $code)->assertNotFound();
        self::assertSame($this->inscrire($porte, $ecole, 'ZZZZZZ')->json(), $archivee->json());
        self::assertSame(0, $this->adhesions($classe));
    }

    /** Ce qui refuse encore : la classe pleine, 409 `class_full` (#914), Période close ou non. */
    #[DataProvider('portes')]
    public function test_une_classe_pleine_refuse_par_class_full(string $porte): void
    {
        [$ecole, $code, $classe] = $this->classeAvecCode();
        $this->rattacher($classe, $ecole, $this->close(), false);
        $classe->forceFill(['effectif' => 1])->save();
        $classe->etudiants()->attach($this->apprenant($ecole, 'deja@test.ci')->id, [
            'statut' => 'actif', 'date_inscription' => now()->toDateString(), 'institution_id' => $ecole->id,
        ]);

        $this->inscrire($porte, $ecole, $code)->assertStatus(409)->assertJsonPath('reason', 'class_full');
        self::assertSame(1, $this->adhesions($classe));
    }

    /** Le volet KLASSCI ne change pas : la liste des apprenants vient de KLASSCI, aucun code n'ouvre rien. */
    #[DataProvider('portes')]
    public function test_en_ecole_klassci_le_code_reste_refuse(string $porte): void
    {
        [$ecole, $code, $classe] = $this->classeAvecCode();
        $this->rattacher($classe, $ecole, $this->close(), false);
        $ecole->forceFill(['mode' => InstitutionMode::Klassci])->save();

        $this->inscrire($porte, $ecole, $code)->assertNotFound();
        self::assertSame(0, $this->adhesions($classe));
    }

    /** @return iterable<string, array{0: string}> */
    public static function portes(): iterable
    {
        yield 'porte anonyme' => ['anonyme'];
        yield 'porte authentifiée' => ['authentifiee'];
    }

    // ───────────────────────── fixtures

    private function close(): TrainingSessionFactory
    {
        return TrainingSession::factory()->inscriptionsCloses()->state(['status' => TrainingSessionStatus::Cloturee]);
    }

    private function rattacher(Classe $classe, Institution $ecole, TrainingSessionFactory $fabrique, bool $supprimee): void
    {
        $periode = $fabrique->create(['institution_id' => $ecole->id]);
        if ($supprimee) {
            $periode->delete();
        }
        $classe->forceFill(['training_session_id' => $periode->id])->save();
    }

    private function adhesions(Classe $classe): int
    {
        return DB::table('classe_etudiant')->where('classe_id', $classe->id)->where('statut', 'actif')->count();
    }

    /** @return TestResponse<JsonResponse> */
    private function inscrire(string $porte, Institution $ecole, string $code, string $email = 'awa@test.ci'): TestResponse
    {
        if ($porte === 'authentifiee') {
            // Le même compte d'un essai à l'autre : un refus puis une inscription, pas deux comptes.
            $apprenant = User::query()->withoutGlobalScopes()->where('institution_id', $ecole->id)->where('email', $email)->first()
                ?? $this->apprenant($ecole, $email);

            return $this->asTenant($apprenant)->postJson('/api/me/inscriptions', ['code' => $code]);
        }

        return $this->anonyme()->postJson('/api/inscriptions', [
            'code' => $code,
            'nom' => 'Awa Kabore',
            'email' => $email,
            'password' => 'mot-de-passe-choisi',
            'password_confirmation' => 'mot-de-passe-choisi',
        ], ['X-Institution' => (string) $ecole->slug]);
    }
}
