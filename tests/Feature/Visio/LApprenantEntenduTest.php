<?php

declare(strict_types=1);

namespace Tests\Feature\Visio;

use App\Enums\SeanceRecordingStatus;
use App\Models\Chapter;
use App\Models\Classe;
use App\Models\ESBTPAttendance;
use App\Models\Institution;
use App\Models\Lesson;
use App\Models\Matiere;
use App\Models\Seance;
use App\Models\SeanceRecording;
use App\Models\User;
use App\Models\UserClass;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\ActsAsTenantUser;
use Tests\TestCase;

/**
 * #1917, PR-3 — un apprenant peut être ENTENDU dans l'enregistrement s'il a consenti (décision du user).
 *
 * - Le modérateur (l'enseignant de la séance, la gestion) lit la Captation et la Diffusion de chaque
 *   apprenant présent dans la visio.
 * - « Parole donnée pendant l'enregistrement » : refusée (422) sans la Captation ou sans la Diffusion de
 *   l'apprenant ; sinon l'apprenant est consigné comme INTERVENANT de l'enregistrement.
 * - Les retraits d'un intervenant comptent comme ceux du lanceur : sa Diffusion retirée masque la vidéo
 *   au groupe ; sa Réutilisation retirée la masque aux élèves arrivés après le cours.
 *
 * Vrais jetons porteurs, consentements et enregistrement par les routes réelles, deux volets.
 *
 * @see docs/adr/2026-12-24-1917-01-la-diffusion-se-juge-a-la-lecture.md
 */
final class LApprenantEntenduTest extends TestCase
{
    use ActsAsTenantUser;
    use RefreshDatabase;

    private const CLASSE_KLASSCI = 7201;

    private const CHEMIN = 'recordings/1917/video/entendu.mp4';

    private bool $autonome;

    private CarbonImmutable $jourDuCours;

    private Institution $ecole;

    private Classe $classe;

    private User $enseignant;

    private User $admin;

    private Lesson $lecon;

    private Chapter $video;

    private Seance $seance;

    private int $klassciId = 930001;

    /** @return iterable<string, array{0: string}> */
    public static function volets(): iterable
    {
        yield 'école KLASSCI' => ['klassci'];
        yield 'école autonome' => ['standalone'];
    }

    #[DataProvider('volets')]
    public function test_le_moderateur_lit_la_captation_et_la_diffusion_des_apprenants_presents(string $volet): void
    {
        $this->ecole($volet);
        $consentant = $this->apprenantDansLaVisio(captation: true, diffusion: true);
        $muet = $this->apprenantDansLaVisio(captation: true, diffusion: false);
        $absent = $this->eleveArrive($this->jourDuCours->subDays(10));
        $this->demarrer();

        $apprenants = $this->asTenant($this->enseignant)->getJson($this->url('intervenants'))->assertOk()->json('data.apprenants');
        self::assertIsArray($apprenants);
        $parCompte = array_column($apprenants, null, 'user_id');

        self::assertArrayNotHasKey($absent->id, $parCompte, 'un apprenant hors de la visio est listé');
        self::assertSame(
            ['captation' => true, 'diffusion' => true, 'peut_parler' => true],
            array_intersect_key($parCompte[$consentant->id], ['captation' => 0, 'diffusion' => 0, 'peut_parler' => 0]),
        );
        self::assertSame(
            ['captation' => true, 'diffusion' => false, 'peut_parler' => false],
            array_intersect_key($parCompte[$muet->id], ['captation' => 0, 'diffusion' => 0, 'peut_parler' => 0]),
        );
    }

    #[DataProvider('volets')]
    public function test_la_gestion_lit_aussi_la_liste_et_pas_un_apprenant(string $volet): void
    {
        $this->ecole($volet);
        $apprenant = $this->apprenantDansLaVisio(captation: true, diffusion: true);
        $this->demarrer();

        $this->asTenant($this->admin)->getJson($this->url('intervenants'))->assertOk();
        $this->asTenant($apprenant)->getJson($this->url('intervenants'))->assertForbidden();
        $this->asTenant($apprenant)->postJson($this->url('intervenants'), ['user_id' => $apprenant->id])->assertForbidden();
    }

    #[DataProvider('volets')]
    public function test_la_parole_est_refusee_sans_captation(string $volet): void
    {
        $this->ecole($volet);
        $apprenant = $this->apprenantDansLaVisio(captation: false, diffusion: true);
        $this->demarrer();

        $this->donnerLaParole($apprenant)->assertStatus(422)->assertJsonPath('reason', 'captation_absente');
        self::assertSame(0, DB::table('seance_recording_intervenants')->count());
    }

    #[DataProvider('volets')]
    public function test_la_parole_est_refusee_sans_diffusion(string $volet): void
    {
        $this->ecole($volet);
        $apprenant = $this->apprenantDansLaVisio(captation: true, diffusion: false);
        $this->demarrer();

        $this->donnerLaParole($apprenant)->assertStatus(422)->assertJsonPath('reason', 'diffusion_absente');
        self::assertSame(0, DB::table('seance_recording_intervenants')->count());
    }

    #[DataProvider('volets')]
    public function test_la_parole_donnee_consigne_l_intervenant(string $volet): void
    {
        $this->ecole($volet);
        $apprenant = $this->apprenantDansLaVisio(captation: true, diffusion: true);
        $this->demarrer();

        $this->donnerLaParole($apprenant)->assertCreated();
        $this->donnerLaParole($apprenant)->assertOk();

        $lignes = DB::table('seance_recording_intervenants')->get();
        self::assertCount(1, $lignes, 'une seconde parole double l\'intervenant');
        self::assertSame($apprenant->id, (int) $lignes[0]->user_id);
        self::assertSame($this->enseignant->id, (int) $lignes[0]->granted_by_user_id);
        self::assertSame($this->enregistrement()->id, (int) $lignes[0]->seance_recording_id);
    }

    #[DataProvider('volets')]
    public function test_la_parole_n_est_donnee_qu_a_un_apprenant_de_la_visio_pendant_l_enregistrement(string $volet): void
    {
        $this->ecole($volet);
        $absent = $this->eleveArrive($this->jourDuCours->subDays(10));
        $this->consentir($absent, captation: true, diffusion: true);
        $present = $this->apprenantDansLaVisio(captation: true, diffusion: true);

        $this->donnerLaParole($present)->assertStatus(409)->assertJsonPath('reason', 'aucun_enregistrement_en_cours');

        $this->demarrer();
        $this->donnerLaParole($absent)->assertStatus(422)->assertJsonPath('reason', 'hors_de_la_visio');
    }

    #[DataProvider('volets')]
    public function test_un_collegue_ne_donne_pas_la_parole(string $volet): void
    {
        $this->ecole($volet);
        $apprenant = $this->apprenantDansLaVisio(captation: true, diffusion: true);
        $this->demarrer();
        $collegue = User::factory()->teacher()->for($this->ecole)->create(['klassci_id' => null, 'klassci_enseignant_id' => null]);

        $this->asTenant($collegue)->postJson($this->url('intervenants'), ['user_id' => $apprenant->id])->assertForbidden();
        $this->asTenant($collegue)->getJson($this->url('intervenants'))->assertForbidden();
    }

    #[DataProvider('volets')]
    public function test_un_intervenant_qui_retire_sa_diffusion_masque_la_video_au_groupe(string $volet): void
    {
        $this->ecole($volet);
        $intervenant = $this->apprenantDansLaVisio(captation: true, diffusion: true);
        $camarade = $this->eleveArrive($this->jourDuCours->subDays(10));
        $this->demarrer();
        $this->donnerLaParole($intervenant)->assertCreated();
        $this->terminer();
        self::assertContains($this->video->id, $this->chapitresVusPar($camarade));

        $this->travel(1)->hours();
        $this->consentir($intervenant, captation: true, diffusion: false);

        self::assertNotContains($this->video->id, $this->chapitresVusPar($camarade), 'le retrait de l\'intervenant est ignoré');
        self::assertNull($this->adresseDuStatutPour($camarade));
        self::assertContains($this->video->id, $this->chapitresVusPar($this->enseignant));
        self::assertContains($this->video->id, $this->chapitresVusPar($this->admin));
    }

    #[DataProvider('volets')]
    public function test_un_intervenant_qui_retire_sa_reutilisation_masque_la_video_aux_arrivants(string $volet): void
    {
        $this->ecole($volet);
        $intervenant = $this->apprenantDansLaVisio(captation: true, diffusion: true, reutilisation: true);
        $present = $this->eleveArrive($this->jourDuCours->subDays(10));
        $arrive = $this->eleveArrive($this->jourDuCours->addDays(2));
        $this->demarrer();
        $this->donnerLaParole($intervenant)->assertCreated();
        $this->terminer();
        self::assertContains($this->video->id, $this->chapitresVusPar($arrive));

        $this->travel(1)->hours();
        $this->consentir($intervenant, captation: true, diffusion: true, reutilisation: false);

        self::assertNotContains($this->video->id, $this->chapitresVusPar($arrive), 'le retrait de réutilisation de l\'intervenant est ignoré');
        self::assertContains($this->video->id, $this->chapitresVusPar($present), 'l\'élève présent au cours perd la vidéo');
    }

    private function ecole(string $volet): void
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
        $this->admin = User::factory()->for($this->ecole)->create(['role' => 'admin']);
        $this->lecon();
        $this->seance = Seance::factory()->forInstitution($this->ecole)->visioActive()->create([
            'created_by' => $this->enseignant->id,
            'klassci_enseignant_id' => null,
            'classe_id' => $this->autonome ? $this->classe->id : null,
            'klassci_classe_id' => $this->autonome ? null : self::CLASSE_KLASSCI,
            'date_seance' => $this->jourDuCours->setTime(9, 0),
        ]);
        // Le lanceur accorde tout : seuls les consentements des apprenants sont en jeu ici.
        $this->consentir($this->enseignant, captation: true, diffusion: true, reutilisation: true);
    }

    private function lecon(): void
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
        $this->video = Chapter::factory()->create([
            'lesson_id' => $this->lecon->id,
            'matiere_id' => $matiere->id,
            'enseignant_id' => $this->enseignant->id,
            'institution_id' => $this->ecole->id,
            'order' => 1,
            'content_type' => 'video',
            'video_provider' => 'jibri',
            'video_url' => self::CHEMIN,
        ]);
    }

    /** Un élève de la classe, arrivé ce jour-là. */
    private function eleveArrive(CarbonImmutable $jour): User
    {
        $eleve = User::factory()->for($this->ecole)->create([
            'role' => 'etudiant',
            'klassci_id' => $this->autonome ? null : $this->klassciId++,
            'klassci_token' => $this->autonome ? null : 'jeton-klassci',
        ]);

        if ($this->autonome) {
            $this->classe->etudiants()->attach($eleve->id, ['statut' => 'actif', 'date_inscription' => $jour->toDateString()]);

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

    /** Un élève présent au cours, qui a déposé ses consentements et qui est connecté à la visio. */
    private function apprenantDansLaVisio(bool $captation, bool $diffusion, bool $reutilisation = false): User
    {
        $apprenant = $this->eleveArrive($this->jourDuCours->subDays(10));
        $this->consentir($apprenant, $captation, $diffusion, $reutilisation);

        ESBTPAttendance::query()->create([
            'seance_id' => $this->seance->id,
            'user_id' => $apprenant->id,
            'institution_id' => $this->ecole->id,
            'joined_at' => now(),
            'last_seen_at' => now(),
            'status' => 'connected',
            'is_observer' => false,
        ]);

        return $apprenant;
    }

    private function consentir(User $compte, bool $captation, bool $diffusion, bool $reutilisation = false): void
    {
        $this->asTenant($compte)->postJson('/api/lms/visio/consent', [
            'captation' => $captation,
            'diffusion' => $diffusion,
            'reutilisation' => $reutilisation,
        ])->assertOk();
    }

    private function demarrer(): void
    {
        $this->asTenant($this->enseignant)->postJson($this->url('start'))->assertOk();
    }

    /** L'enregistrement s'arrête, la chaîne Jibri le rattache au chapitre. */
    private function terminer(): void
    {
        $this->asTenant($this->enseignant)->postJson($this->url('stop'))->assertOk();
        $this->enregistrement()->update([
            'status' => SeanceRecordingStatus::Ready,
            'recording_url' => self::CHEMIN,
            'lesson_id' => $this->lecon->id,
            'chapter_id' => $this->video->id,
            'processed_at' => now(),
        ]);
        Cache::flush();
    }

    private function enregistrement(): SeanceRecording
    {
        return SeanceRecording::withoutGlobalScope('institution')->where('seance_id', $this->seance->id)->firstOrFail();
    }

    private function donnerLaParole(User $apprenant): TestResponse
    {
        return $this->asTenant($this->enseignant)->postJson($this->url('intervenants'), ['user_id' => $apprenant->id]);
    }

    private function url(string $suffixe): string
    {
        return "/api/lms/seances/{$this->seance->id}/recording/{$suffixe}";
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
}
