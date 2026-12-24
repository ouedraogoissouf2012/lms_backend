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
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\ActsAsTenantUser;
use Tests\TestCase;

/**
 * #1917 — la case « Réutilisation » du lanceur. Sans elle, un enregistrement diffusé n'est montré
 * qu'aux élèves PRÉSENTS dans la classe le jour du cours ; avec elle, aussi à ceux arrivés après.
 *
 * Le jour d'arrivée : `date_inscription` du pivot local (à défaut sa création), ou la PREMIÈRE
 * synchronisation du miroir KLASSCI (`user_classes.created_at`, jamais `synced_at`, réécrit à chaque
 * connexion). Arrivée inconnue : pas de présence prouvée, la vidéo n'est pas montrée.
 *
 * Mêmes points d'application que la Diffusion, vrais jetons porteurs, deux volets.
 *
 * @see docs/adr/2026-12-24-1917-01-la-diffusion-se-juge-a-la-lecture.md
 */
final class LaReutilisationDeLEnseignantTest extends TestCase
{
    use ActsAsTenantUser;
    use RefreshDatabase;

    private const CLASSE_KLASSCI = 7101;

    private const CHEMIN = 'recordings/1917/video/reutilisation.mp4';

    private bool $autonome;

    private CarbonImmutable $jourDuCours;

    private Institution $ecole;

    private Classe $classe;

    private User $enseignant;

    private Lesson $lecon;

    private Chapter $avant;

    private Chapter $video;

    private Chapter $apres;

    private Seance $seance;

    private int $klassciId = 920001;

    /** @return iterable<string, array{0: string}> */
    public static function volets(): iterable
    {
        yield 'école KLASSCI' => ['klassci'];
        yield 'école autonome' => ['standalone'];
    }

    #[DataProvider('volets')]
    public function test_sans_reutilisation_seul_l_eleve_present_au_cours_voit_la_video(string $volet): void
    {
        $this->ecole($volet);
        $present = $this->eleveArrive($this->jourDuCours->subDays(10));
        $arrive = $this->eleveArrive($this->jourDuCours->addDays(2));
        $this->enregistrer(reutilisation: false);

        self::assertContains($this->video->id, $this->chapitresVusPar($present), 'l\'élève présent au cours ne voit plus la vidéo');
        self::assertNotContains($this->video->id, $this->chapitresVusPar($arrive), 'l\'élève arrivé après le cours voit la vidéo');
        $this->asTenant($arrive)->getJson("/api/chapters/{$this->video->id}")->assertNotFound();
        $this->asTenant($present)->getJson("/api/chapters/{$this->video->id}")->assertOk();
    }

    #[DataProvider('volets')]
    public function test_arrive_le_jour_meme_du_cours_l_eleve_est_present(string $volet): void
    {
        $this->ecole($volet);
        $leJourMeme = $this->eleveArrive($this->jourDuCours);
        $this->enregistrer(reutilisation: false);

        self::assertContains($this->video->id, $this->chapitresVusPar($leJourMeme));
    }

    #[DataProvider('volets')]
    public function test_avec_reutilisation_l_eleve_arrive_apres_voit_la_video(string $volet): void
    {
        $this->ecole($volet);
        $arrive = $this->eleveArrive($this->jourDuCours->addDays(2));
        $this->enregistrer(reutilisation: true);

        self::assertContains($this->video->id, $this->chapitresVusPar($arrive));
        $this->asTenant($arrive)->getJson("/api/chapters/{$this->video->id}")->assertOk();
        self::assertSame(self::CHEMIN, $this->adresseDuStatutPour($arrive));
    }

    #[DataProvider('volets')]
    public function test_sans_date_d_arrivee_la_video_n_est_pas_montree(string $volet): void
    {
        $this->ecole($volet);
        $sansDate = $this->eleveArrive(null);
        $this->enregistrer(reutilisation: false);

        self::assertNotContains($this->video->id, $this->chapitresVusPar($sansDate), 'une arrivée inconnue vaut présence');
    }

    public function test_en_ecole_autonome_la_creation_de_l_inscription_supplee_sa_date(): void
    {
        $this->ecole('standalone');
        $eleve = $this->eleveArrive(null, creeLe: $this->jourDuCours->subDays(3));
        $this->enregistrer(reutilisation: false);

        self::assertContains($this->video->id, $this->chapitresVusPar($eleve));
    }

    public function test_en_ecole_klassci_la_premiere_synchronisation_compte_pas_la_derniere(): void
    {
        $this->ecole('klassci');
        $eleve = $this->eleveArrive($this->jourDuCours->subDays(10));
        // Il s'est reconnecté après le cours : `synced_at` est réécrit à chaque connexion.
        DB::table('user_classes')->where('user_id', $eleve->id)->update(['synced_at' => $this->jourDuCours->addDays(3)]);
        $this->enregistrer(reutilisation: false);

        self::assertContains($this->video->id, $this->chapitresVusPar($eleve), 'la dernière synchronisation a été prise pour l\'arrivée');
    }

    #[DataProvider('volets')]
    public function test_sans_reutilisation_le_statut_ne_donne_l_adresse_qu_au_present(string $volet): void
    {
        $this->ecole($volet);
        $present = $this->eleveArrive($this->jourDuCours->subDays(10));
        $arrive = $this->eleveArrive($this->jourDuCours->addDays(2));
        $this->enregistrer(reutilisation: false);

        self::assertSame(self::CHEMIN, $this->adresseDuStatutPour($present));
        self::assertNull($this->adresseDuStatutPour($arrive));
    }

    #[DataProvider('volets')]
    public function test_sans_reutilisation_l_ordre_de_passage_saute_la_video_pour_l_arrive(string $volet): void
    {
        $this->ecole($volet);
        $present = $this->eleveArrive($this->jourDuCours->subDays(10));
        $arrive = $this->eleveArrive($this->jourDuCours->addDays(2));
        $this->enregistrer(reutilisation: false);

        $this->terminer($arrive, $this->avant)->assertOk();
        $this->terminer($arrive, $this->apres)->assertOk();
        $this->terminer($present, $this->avant)->assertOk();
        $this->terminer($present, $this->apres)->assertForbidden();
    }

    #[DataProvider('volets')]
    public function test_sans_reutilisation_le_quiz_qui_bloque_l_arrive_est_celui_d_avant_la_video(string $volet): void
    {
        $this->ecole($volet, quizAvant: true);
        $arrive = $this->eleveArrive($this->jourDuCours->addDays(2));
        $this->enregistrer(reutilisation: false);

        $progression = $this->asTenant($arrive)->getJson("/api/chapters/{$this->apres->id}/progress")->assertOk()->json('data');

        self::assertIsArray($progression);
        self::assertIsArray($progression['blocked_by_quiz'], 'le quiz qui bloque n\'est plus nommé');
        self::assertSame($this->avant->id, $progression['blocked_by_quiz']['chapter_id']);
    }

    #[DataProvider('volets')]
    public function test_sans_reutilisation_la_progression_est_propre_a_chaque_eleve(string $volet): void
    {
        $this->ecole($volet);
        $present = $this->eleveArrive($this->jourDuCours->subDays(10));
        $arrive = $this->eleveArrive($this->jourDuCours->addDays(2));
        $this->enregistrer(reutilisation: false);

        self::assertSame(3, $this->totalDeChapitres($present));
        self::assertSame(2, $this->totalDeChapitres($arrive));
    }

    #[DataProvider('volets')]
    public function test_sans_ecole_le_decrochage_compte_les_chapitres_de_chaque_eleve(string $volet): void
    {
        $this->ecole($volet);
        $present = $this->eleveArrive($this->jourDuCours->subDays(10));
        $arrive = $this->eleveArrive($this->jourDuCours->addDays(2));
        $this->enregistrer(reutilisation: false);
        $this->app['auth']->forgetGuards();
        $this->app->forgetScopedInstances();

        $mesure = $this->app->make(ChapitresNonOuverts::class)->de($this->classe, collect([$present, $arrive]), now());

        self::assertSame([$present->id => 3, $arrive->id => 2], $mesure['totaux']);
    }

    #[DataProvider('volets')]
    public function test_un_retrait_de_reutilisation_masque_la_video_a_l_arrive(string $volet): void
    {
        $this->ecole($volet);
        $arrive = $this->eleveArrive($this->jourDuCours->addDays(2));
        $this->enregistrer(reutilisation: true);
        self::assertContains($this->video->id, $this->chapitresVusPar($arrive));

        $this->travel(1)->hours();
        $this->consentir(reutilisation: false);

        self::assertNotContains($this->video->id, $this->chapitresVusPar($arrive), 'le retrait de la réutilisation est ignoré');
    }

    private function ecole(string $volet, bool $quizAvant = false): void
    {
        $this->disableKlassciMiddleware();
        Cache::flush();
        $this->autonome = $volet === 'standalone';
        $this->jourDuCours = CarbonImmutable::now()->subDays(20)->startOfDay();

        $this->ecole = $this->autonome ? Institution::factory()->standalone()->create() : Institution::factory()->create();
        $this->classe = Classe::factory()->create([
            'institution_id' => $this->ecole->id,
            'klassci_id' => $this->autonome ? null : self::CLASSE_KLASSCI,
        ]);
        $this->enseignant = User::factory()->teacher()->for($this->ecole)->create(['klassci_id' => null, 'klassci_enseignant_id' => null]);
        $this->lecon($quizAvant);
        $this->seance = Seance::factory()->forInstitution($this->ecole)->visioActive()->create([
            'created_by' => $this->enseignant->id,
            'klassci_enseignant_id' => null,
            'classe_id' => $this->autonome ? $this->classe->id : null,
            'klassci_classe_id' => $this->autonome ? null : self::CLASSE_KLASSCI,
            'date_seance' => $this->jourDuCours->setTime(9, 0),
        ]);
    }

    /** Un élève de la classe, arrivé ce jour-là ; `null` : sans date d'arrivée. */
    private function eleveArrive(?CarbonImmutable $jour, ?CarbonImmutable $creeLe = null): User
    {
        $eleve = User::factory()->for($this->ecole)->create([
            'role' => 'etudiant',
            'klassci_id' => $this->autonome ? null : $this->klassciId++,
            'klassci_token' => $this->autonome ? null : 'jeton-klassci',
        ]);

        if ($this->autonome) {
            $this->classe->etudiants()->attach($eleve->id, ['statut' => 'actif', 'date_inscription' => $jour?->toDateString()]);
            DB::table('classe_etudiant')->where('user_id', $eleve->id)->update(['created_at' => $creeLe, 'updated_at' => $creeLe]);

            return $eleve;
        }

        UserClass::create([
            'user_id' => $eleve->id,
            'klassci_classe_id' => self::CLASSE_KLASSCI,
            'classe_nom' => $this->classe->libelle,
            'institution_id' => $this->ecole->id,
            'synced_at' => now(),
        ]);
        DB::table('user_classes')->where('user_id', $eleve->id)->update(['created_at' => $jour]);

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
            'published_at' => now()->subDays(30),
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

    /** L'enseignant accorde la Diffusion, choisit la Réutilisation, puis enregistre sa séance. */
    private function enregistrer(bool $reutilisation): void
    {
        $this->consentir($reutilisation);
        $this->asTenant($this->enseignant)->postJson("/api/lms/seances/{$this->seance->id}/recording/start")->assertOk();
        $this->asTenant($this->enseignant)->postJson("/api/lms/seances/{$this->seance->id}/recording/stop")->assertOk();

        SeanceRecording::withoutGlobalScope('institution')->where('seance_id', $this->seance->id)->firstOrFail()->update([
            'status' => SeanceRecordingStatus::Ready,
            'recording_url' => self::CHEMIN,
            'lesson_id' => $this->lecon->id,
            'chapter_id' => $this->video->id,
            'processed_at' => now(),
        ]);
        Cache::flush();
    }

    private function consentir(bool $reutilisation): void
    {
        $this->asTenant($this->enseignant)->postJson('/api/lms/visio/consent', [
            'captation' => true,
            'diffusion' => true,
            'reutilisation' => $reutilisation,
        ])->assertOk();
    }

    /** @return list<int> */
    private function chapitresVusPar(User $compte): array
    {
        $chapitres = $this->asTenant($compte)->getJson("/api/lessons/{$this->lecon->id}/chapters")->assertOk()->json('data');
        self::assertIsArray($chapitres);

        return array_map(static fn (mixed $id): int => is_numeric($id) ? (int) $id : 0, array_column($chapitres, 'id'));
    }

    private function totalDeChapitres(User $eleve): mixed
    {
        return $this->asTenant($eleve)->getJson("/api/lessons/{$this->lecon->id}/chapter-progress")
            ->assertOk()->json('data.total_chapters');
    }

    private function adresseDuStatutPour(User $compte): mixed
    {
        return $this->asTenant($compte)->getJson("/api/lms/seances/{$this->seance->id}/recording")
            ->assertOk()->json('data.recording.url');
    }

    private function terminer(User $eleve, Chapter $chapitre): TestResponse
    {
        return $this->asTenant($eleve)->postJson("/api/chapters/{$chapitre->id}/complete", ['time_spent_seconds' => 60]);
    }
}
