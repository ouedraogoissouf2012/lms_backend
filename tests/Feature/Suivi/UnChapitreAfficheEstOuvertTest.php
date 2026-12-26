<?php

declare(strict_types=1);

namespace Tests\Feature\Suivi;

use App\Enums\InstitutionMode;
use App\Models\Chapter;
use App\Models\Classe;
use App\Models\Institution;
use App\Models\Lesson;
use App\Models\User;
use App\Models\UserClass;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\ActsAsTenantUser;
use Tests\Concerns\BuildsEcoleIndependante;
use Tests\TestCase;

/**
 * lms_backend#1968 — depuis frontend_lms#950 (#913 D1), l'écran écrit l'ouverture d'un chapitre dès
 * son affichage : `POST /chapters/{id}/time` à 0 s. La règle « chapitres non ouverts » du décrochage
 * (#1704, `ChapitresNonOuverts`) lit l'EXISTENCE de la ligne `chapter_progress`, jamais son temps : un
 * chapitre affiché, même sans une seconde enregistrée, sort des « non ouverts ».
 *
 * Vraie route d'écriture et vraie route de lecture, vrais jetons Bearer, deux volets. Une seconde école,
 * de même forme, où l'élève n'affiche rien, garde ses deux chapitres non ouverts. Seuil de l'école à
 * 10 % : un seul chapitre non ouvert sur deux reste signalé, et le test lit le compte exact.
 */
final class UnChapitreAfficheEstOuvertTest extends TestCase
{
    use ActsAsTenantUser;
    use BuildsEcoleIndependante;
    use RefreshDatabase;

    private const CLASSE_KLASSCI = 196801;

    private int $matricule = 196800;

    /** @return iterable<string, array{0: InstitutionMode}> */
    public static function volets(): iterable
    {
        yield 'école KLASSCI' => [InstitutionMode::Klassci];
        yield 'école autonome' => [InstitutionMode::Standalone];
    }

    #[DataProvider('volets')]
    public function test_un_chapitre_affiche_a_zero_seconde_sort_des_non_ouverts(InstitutionMode $volet): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-27 10:00:00', 'UTC'));
        $this->disableKlassciMiddleware();
        Cache::flush();
        $a = $this->scene($this->ecole($volet), $volet === InstitutionMode::Klassci);
        $b = $this->scene($this->ecole(InstitutionMode::Standalone), false);

        self::assertSame(['non_ouverts' => 2, 'total' => 2], $this->nonOuverts($a));

        $this->asTenant($a['eleve'])->postJson('/api/chapters/'.$a['chapitres'][0].'/time', ['time_spent_seconds' => 0])->assertOk();

        $this->assertDatabaseHas('chapter_progress', [
            'user_id' => $a['eleve']->id, 'chapter_id' => $a['chapitres'][0], 'time_spent_seconds' => 0,
        ]);
        self::assertSame(['non_ouverts' => 1, 'total' => 2], $this->nonOuverts($a), 'le chapitre affiché à 0 s est ouvert');
        self::assertSame(['non_ouverts' => 2, 'total' => 2], $this->nonOuverts($b), 'l\'autre école n\'a rien ouvert');
    }

    /**
     * La raison « chapitres non ouverts » de l'élève, lue par le coordinateur de son école.
     *
     * @param  array{route: int, coordinateur: User, eleve: User, chapitres: list<int>}  $classe
     * @return array{non_ouverts: mixed, total: mixed}|null
     */
    private function nonOuverts(array $classe): ?array
    {
        $this->nouvelleRequete();
        $reponse = $this->asTenant($classe['coordinateur'])
            ->getJson('/api/lms/classes/'.$classe['route'].'/decrochage')
            ->assertOk()
            ->assertJsonPath('data.effectif', 1);

        foreach ((array) $reponse->json('data.a_suivre') as $ligne) {
            if (! is_array($ligne) || ($ligne['compte_id'] ?? null) !== $classe['eleve']->id) {
                continue;
            }
            foreach ((array) $ligne['raisons'] as $raison) {
                if (is_array($raison) && ($raison['regle'] ?? null) === 'chapitres_non_ouverts') {
                    return ['non_ouverts' => $raison['non_ouverts'] ?? null, 'total' => $raison['total'] ?? null];
                }
            }
        }

        return null;
    }

    /**
     * Chaque lecture comme une requête neuve, ce qu'elle est en production (un processus, une requête) :
     * Laravel garde le contrôleur sur la Route, avec les dépendances résolues pour l'école de la requête
     * précédente (`Route::flushController()`, que seul Octane appelle ; #591).
     */
    private function nouvelleRequete(): void
    {
        $this->app->forgetScopedInstances();
        foreach ($this->app['router']->getRoutes() as $route) {
            $route->flushController();
        }
    }

    /**
     * Une classe d'un élève connecté aujourd'hui, une leçon publiée il y a dix jours, deux chapitres.
     *
     * @return array{route: int, coordinateur: User, eleve: User, chapitres: list<int>}
     */
    private function scene(Institution $ecole, bool $klassci): array
    {
        $ecole->forceFill(['settings' => ['decrochage' => ['part_chapitres_non_ouverts' => 10]]])->save();
        $classe = Classe::factory()->create(['institution_id' => $ecole->id, 'klassci_id' => $klassci ? self::CLASSE_KLASSCI : null]);
        $matiere = $this->matiere($ecole, 'Chimie');
        $auteur = $this->membre($ecole, 'enseignant');
        $coordinateur = $this->membre($ecole, 'coordinateur');
        $coordinateur->forceFill(['klassci_token' => $klassci ? 'jeton-coordinateur' : null])->save();
        $lecon = Lesson::factory()->create([
            'institution_id' => $ecole->id, 'classe_id' => $classe->id, 'matiere_id' => $matiere->id,
            'enseignant_id' => $auteur->id, 'status' => 'published', 'published_at' => now()->subDays(10),
        ]);
        $chapitres = [];
        foreach ([1, 2] as $ordre) {
            $chapitres[] = Chapter::factory()->create([
                'lesson_id' => $lecon->id, 'matiere_id' => $matiere->id, 'enseignant_id' => $auteur->id,
                'institution_id' => $ecole->id, 'order' => $ordre, 'content_type' => 'text',
            ])->id;
        }

        return [
            // Une école KLASSCI désigne la classe par son identifiant KLASSCI (#1704).
            'route' => $klassci ? self::CLASSE_KLASSCI : $classe->id,
            'coordinateur' => $coordinateur,
            'eleve' => $this->eleve($ecole, $classe, $klassci),
            'chapitres' => $chapitres,
        ];
    }

    /** Un élève actif, connecté aujourd'hui : par le pivot (autonome) ou par le miroir KLASSCI. */
    private function eleve(Institution $ecole, Classe $classe, bool $klassci): User
    {
        $eleve = $this->membre($ecole, 'etudiant');
        DB::table('users')->where('id', $eleve->id)->update(['last_login_at' => now()]);
        if (! $klassci) {
            $this->inscrire($eleve, $classe, 'actif');

            return $eleve;
        }
        $eleve->forceFill(['klassci_id' => ++$this->matricule, 'klassci_token' => 'jeton-klassci'])->save();
        UserClass::create([
            'user_id' => $eleve->id, 'klassci_classe_id' => self::CLASSE_KLASSCI, 'classe_nom' => $classe->libelle,
            'institution_id' => $ecole->id, 'synced_at' => now(),
        ]);

        return $eleve;
    }
}
