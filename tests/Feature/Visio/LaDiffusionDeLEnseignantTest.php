<?php

declare(strict_types=1);

namespace Tests\Feature\Visio;

use App\Enums\SeanceRecordingStatus;
use App\Models\Chapter;
use App\Models\Classe;
use App\Models\Institution;
use App\Models\KnowledgeCheck;
use App\Models\Lesson;
use App\Models\Matiere;
use App\Models\Seance;
use App\Models\SeanceRecording;
use App\Models\User;
use App\Models\UserClass;
use App\Services\Suivi\Decrochage\ChapitresNonOuverts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\ActsAsTenantUser;
use Tests\TestCase;

/**
 * #1917 — la case « Diffusion » de l'enseignant décide qui revoit l'enregistrement.
 *
 * Refusée, la vidéo n'est plus visible que de l'enseignant qui a lancé l'enregistrement et de la
 * gestion de l'école. Pour l'élève, elle disparaît partout où il atteint un chapitre : la liste, la
 * lecture, l'ordre de passage, la progression, le décrochage, l'adresse donnée par le statut.
 *
 * La Diffusion se juge à la LECTURE : un retrait masque la vidéo déjà faite, un nouvel accord la
 * rend visible. Le consentement est déposé par la route réelle, l'enregistrement est démarré par la
 * route réelle, avec de vrais jetons porteurs, sur les deux volets (KLASSCI et autonome).
 *
 * @see docs/adr/2026-12-24-1917-01-la-diffusion-se-juge-a-la-lecture.md
 */
final class LaDiffusionDeLEnseignantTest extends TestCase
{
    use ActsAsTenantUser;
    use RefreshDatabase;

    private const CLASSE_KLASSCI = 7001;

    private const CHEMIN = 'recordings/1917/video/enregistrement.mp4';

    private Institution $ecole;

    private Classe $classe;

    private User $enseignant;

    private User $eleve;

    private User $admin;

    private Lesson $lecon;

    private Chapter $avant;

    private Chapter $video;

    private Chapter $apres;

    private Seance $seance;

    /** @return iterable<string, array{0: string}> */
    public static function volets(): iterable
    {
        yield 'école KLASSCI' => ['klassci'];
        yield 'école autonome' => ['standalone'];
    }

    #[DataProvider('volets')]
    public function test_diffusion_accordee_l_eleve_voit_la_video(string $volet): void
    {
        $this->ecole($volet);
        $this->enregistrer(diffusion: true);

        self::assertContains($this->video->id, $this->chapitresVusPar($this->eleve));
        $this->asTenant($this->eleve)->getJson("/api/chapters/{$this->video->id}")->assertOk();
        self::assertSame(3, $this->asTenant($this->eleve)->getJson("/api/lessons/{$this->lecon->id}/chapter-progress")
            ->assertOk()->json('data.total_chapters'));
        self::assertSame(self::CHEMIN, $this->adresseDuStatutPour($this->eleve));
    }

    #[DataProvider('volets')]
    public function test_diffusion_refusee_la_liste_de_l_eleve_n_a_plus_la_video(string $volet): void
    {
        $this->ecole($volet);
        $this->enregistrer(diffusion: false);

        $vus = $this->chapitresVusPar($this->eleve);

        self::assertNotContains($this->video->id, $vus, 'la vidéo reste listée malgré le refus de diffusion');
        self::assertSame([$this->avant->id, $this->apres->id], $vus, 'les autres chapitres restent listés');
    }

    #[DataProvider('volets')]
    public function test_diffusion_refusee_la_video_est_introuvable_pour_l_eleve(string $volet): void
    {
        $this->ecole($volet);
        $this->enregistrer(diffusion: false);

        $this->asTenant($this->eleve)->getJson("/api/chapters/{$this->video->id}")->assertNotFound();
        $this->asTenant($this->eleve)->getJson("/api/chapters/{$this->video->id}/progress")->assertNotFound();
    }

    #[DataProvider('volets')]
    public function test_diffusion_refusee_la_progression_ne_compte_plus_la_video(string $volet): void
    {
        $this->ecole($volet);
        $this->enregistrer(diffusion: false);

        $progression = $this->asTenant($this->eleve)->getJson("/api/lessons/{$this->lecon->id}/chapter-progress")
            ->assertOk()->json('data');

        self::assertIsArray($progression);
        self::assertSame(2, $progression['total_chapters']);
        self::assertNotContains($this->video->id, array_column($progression['chapters'], 'chapter_id'));
    }

    #[DataProvider('volets')]
    public function test_diffusion_accordee_l_ordre_de_passage_garde_la_video(string $volet): void
    {
        $this->ecole($volet);
        $this->enregistrer(diffusion: true);

        $this->terminer($this->avant)->assertOk();
        $this->terminer($this->apres)->assertForbidden();
    }

    #[DataProvider('volets')]
    public function test_diffusion_refusee_l_ordre_de_passage_saute_la_video(string $volet): void
    {
        $this->ecole($volet);
        $this->enregistrer(diffusion: false);

        $this->terminer($this->avant)->assertOk();
        // Sans le saut, l'élève resterait bloqué derrière un chapitre qu'il ne peut pas voir.
        $this->terminer($this->apres)->assertOk();
    }

    #[DataProvider('volets')]
    public function test_diffusion_refusee_le_quiz_qui_bloque_est_celui_d_avant_la_video(string $volet): void
    {
        $this->ecole($volet, quizAvant: true);
        $this->enregistrer(diffusion: false);

        $progression = $this->asTenant($this->eleve)->getJson("/api/chapters/{$this->apres->id}/progress")
            ->assertOk()->json('data');

        self::assertIsArray($progression);
        self::assertFalse($progression['can_access']);
        self::assertIsArray($progression['blocked_by_quiz'], 'le quiz qui bloque n\'est plus nommé');
        self::assertSame($this->avant->id, $progression['blocked_by_quiz']['chapter_id']);
    }

    #[DataProvider('volets')]
    public function test_diffusion_refusee_le_statut_ne_donne_plus_l_adresse_a_l_eleve(string $volet): void
    {
        $this->ecole($volet);
        $this->enregistrer(diffusion: false);

        self::assertNull($this->adresseDuStatutPour($this->eleve));
    }

    #[DataProvider('volets')]
    public function test_un_retrait_masque_la_video_et_un_nouvel_accord_la_rend_visible(string $volet): void
    {
        $this->ecole($volet);
        $this->enregistrer(diffusion: true);
        self::assertContains($this->video->id, $this->chapitresVusPar($this->eleve));

        // Le retrait vient APRÈS le cours : dans la même seconde, une Diffusion jugée au démarrage
        // (et non à la lecture) le verrait aussi, et ce test ne distinguerait rien (sonde du 24/12).
        $this->travel(1)->hours();
        $this->consentir(diffusion: false);
        self::assertNotContains($this->video->id, $this->chapitresVusPar($this->eleve), 'le retrait ne masque pas la vidéo déjà faite');
        $this->asTenant($this->eleve)->getJson("/api/chapters/{$this->video->id}")->assertNotFound();

        $this->travel(1)->hours();
        $this->consentir(diffusion: true);
        self::assertContains($this->video->id, $this->chapitresVusPar($this->eleve), 'le nouvel accord ne rend pas la vidéo');
        $this->asTenant($this->eleve)->getJson("/api/chapters/{$this->video->id}")->assertOk();
    }

    #[DataProvider('volets')]
    public function test_un_accord_donne_apres_le_cours_rend_la_video_visible(string $volet): void
    {
        $this->ecole($volet);
        $this->enregistrer(diffusion: false);
        self::assertNotContains($this->video->id, $this->chapitresVusPar($this->eleve));

        $this->travel(1)->hours();
        $this->consentir(diffusion: true);

        self::assertContains($this->video->id, $this->chapitresVusPar($this->eleve), 'un accord postérieur au cours est ignoré');
        self::assertSame(self::CHEMIN, $this->adresseDuStatutPour($this->eleve));
    }

    #[DataProvider('volets')]
    public function test_la_gestion_et_le_lanceur_voient_toujours(string $volet): void
    {
        $this->ecole($volet);
        $this->enregistrer(diffusion: false);

        foreach ([$this->enseignant, $this->admin] as $compte) {
            self::assertContains($this->video->id, $this->chapitresVusPar($compte), "{$compte->role} : la vidéo n'est plus listée");
            $this->asTenant($compte)->getJson("/api/chapters/{$this->video->id}")->assertOk();
            self::assertSame(self::CHEMIN, $this->adresseDuStatutPour($compte), "{$compte->role} : l'adresse n'est plus donnée");
        }
    }

    #[DataProvider('volets')]
    public function test_sans_ecole_le_decrochage_ne_compte_plus_la_video(string $volet): void
    {
        $this->ecole($volet);
        $this->enregistrer(diffusion: false);
        // Le décrochage se calcule hors de toute requête : aucun établissement courant ne filtre.
        $this->app['auth']->forgetGuards();
        $this->app->forgetScopedInstances();

        $mesure = $this->app->make(ChapitresNonOuverts::class)->de($this->classe, collect([$this->eleve]), now());

        self::assertSame([$this->eleve->id => 2], $mesure['totaux'], 'un chapitre que l\'élève ne voit pas compte comme non ouvert');
    }

    #[DataProvider('volets')]
    public function test_sans_ecole_le_decrochage_compte_la_video_diffusee(string $volet): void
    {
        $this->ecole($volet);
        $this->enregistrer(diffusion: true);
        $this->app['auth']->forgetGuards();
        $this->app->forgetScopedInstances();

        $mesure = $this->app->make(ChapitresNonOuverts::class)->de($this->classe, collect([$this->eleve]), now());

        self::assertSame([$this->eleve->id => 3], $mesure['totaux']);
    }

    public function test_le_demarrage_consigne_qui_a_lance_l_enregistrement(): void
    {
        $this->ecole('standalone');
        $this->enregistrer(diffusion: true);

        $this->assertDatabaseHas('seance_recordings', [
            'seance_id' => $this->seance->id,
            'started_by_user_id' => $this->enseignant->id,
        ]);
    }

    private function ecole(string $volet, bool $quizAvant = false): void
    {
        $this->disableKlassciMiddleware();
        Cache::flush();
        $autonome = $volet === 'standalone';

        $this->ecole = $autonome ? Institution::factory()->standalone()->create() : Institution::factory()->create();
        $this->classe = Classe::factory()->create([
            'institution_id' => $this->ecole->id,
            'klassci_id' => $autonome ? null : self::CLASSE_KLASSCI,
        ]);
        $this->enseignant = User::factory()->teacher()->for($this->ecole)->create(['klassci_id' => null, 'klassci_enseignant_id' => null]);
        $this->admin = User::factory()->for($this->ecole)->create(['role' => 'admin']);
        $this->eleve = $this->eleveInscrit($autonome);
        $this->lecon($quizAvant);
        $this->seance = Seance::factory()->forInstitution($this->ecole)->visioActive()->create([
            'created_by' => $this->enseignant->id,
            'klassci_enseignant_id' => null,
            'classe_id' => $autonome ? $this->classe->id : null,
            'klassci_classe_id' => $autonome ? null : self::CLASSE_KLASSCI,
        ]);
    }

    private function eleveInscrit(bool $autonome): User
    {
        $eleve = User::factory()->for($this->ecole)->create([
            'role' => 'etudiant',
            'klassci_id' => $autonome ? null : 910001,
            'klassci_token' => $autonome ? null : 'jeton-klassci',
        ]);

        if ($autonome) {
            $this->classe->etudiants()->attach($eleve->id, ['statut' => 'actif']);

            return $eleve;
        }

        UserClass::create([
            'user_id' => $eleve->id,
            'klassci_classe_id' => self::CLASSE_KLASSCI,
            'classe_nom' => $this->classe->libelle,
            'institution_id' => $this->ecole->id,
            'synced_at' => now(),
        ]);

        return $eleve;
    }

    private function lecon(bool $quizAvant): void
    {
        $matiere = Matiere::factory()->create(['institution_id' => $this->ecole->id]);
        $this->lecon = Lesson::factory()->create([
            'institution_id' => $this->ecole->id,
            'classe_id' => $this->classe->id,
            'matiere_id' => $matiere->id,
            'enseignant_id' => $this->enseignant->id,
            'status' => 'published',
            // Publiée depuis plus de 7 jours : le décrochage la compte.
            'published_at' => now()->subDays(10),
        ]);

        $this->avant = $this->chapitre(1, ['content_type' => $quizAvant ? 'quiz' : 'text']);
        $this->video = $this->chapitre(2, ['content_type' => 'video', 'video_provider' => 'jibri', 'video_url' => self::CHEMIN]);
        $this->apres = $this->chapitre(3, ['content_type' => 'text']);

        if ($quizAvant) {
            KnowledgeCheck::factory()->required()->create(['chapter_id' => $this->avant->id, 'institution_id' => $this->ecole->id]);
        }
    }

    /** @param array<string, mixed> $attributs */
    private function chapitre(int $ordre, array $attributs): Chapter
    {
        return Chapter::factory()->create([
            'lesson_id' => $this->lecon->id,
            'matiere_id' => $this->lecon->matiere_id,
            'enseignant_id' => $this->enseignant->id,
            'institution_id' => $this->ecole->id,
            'order' => $ordre,
            ...$attributs,
        ]);
    }

    /** L'enseignant consent par la route réelle, puis démarre et arrête l'enregistrement de sa séance. */
    private function enregistrer(bool $diffusion): void
    {
        $this->consentir($diffusion);
        $this->asTenant($this->enseignant)->postJson("/api/lms/seances/{$this->seance->id}/recording/start")->assertOk();
        $this->asTenant($this->enseignant)->postJson("/api/lms/seances/{$this->seance->id}/recording/stop")->assertOk();

        // La fin de la chaîne Jibri (import, rattachement) : la vidéo est prête, et rattachée au chapitre.
        SeanceRecording::withoutGlobalScope('institution')->where('seance_id', $this->seance->id)->firstOrFail()->update([
            'status' => SeanceRecordingStatus::Ready,
            'recording_url' => self::CHEMIN,
            'lesson_id' => $this->lecon->id,
            'chapter_id' => $this->video->id,
            'processed_at' => now(),
        ]);
        Cache::flush();
    }

    private function consentir(bool $diffusion): void
    {
        $this->asTenant($this->enseignant)->postJson('/api/lms/visio/consent', [
            'captation' => true,
            'diffusion' => $diffusion,
            'reutilisation' => false,
        ])->assertOk();
    }

    /** @return list<int> */
    private function chapitresVusPar(User $compte): array
    {
        $chapitres = $this->asTenant($compte)->getJson("/api/lessons/{$this->lecon->id}/chapters")->assertOk()->json('data');
        self::assertIsArray($chapitres);

        return array_map(static fn (mixed $id): int => is_numeric($id) ? (int) $id : 0, array_column($chapitres, 'id'));
    }

    private function adresseDuStatutPour(User $compte): mixed
    {
        return $this->asTenant($compte)->getJson("/api/lms/seances/{$this->seance->id}/recording")
            ->assertOk()->json('data.recording.url');
    }

    private function terminer(Chapter $chapitre): TestResponse
    {
        return $this->asTenant($this->eleve)->postJson("/api/chapters/{$chapitre->id}/complete", ['time_spent_seconds' => 60]);
    }
}
