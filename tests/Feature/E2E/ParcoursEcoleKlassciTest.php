<?php

declare(strict_types=1);

namespace Tests\Feature\E2E;

use App\Enums\InstitutionMode;
use App\Enums\LessonStatus;
use App\Enums\SeanceRecordingStatus;
use App\Models\Chapter;
use App\Models\Classe;
use App\Models\Institution;
use App\Models\Lesson;
use App\Models\Matiere;
use App\Models\Seance;
use App\Models\SeanceRecording;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * #1618 — le parcours d'une école KLASSCI, tel qu'il se montre en démonstration.
 *
 * KLASSCI est simulé au niveau HTTP (`Http::fake`, et `preventStrayRequests` : tout appel non prévu
 * échoue). Les vrais clients et le vrai proxy tournent donc comme en production. Chaque rôle se
 * connecte par la vraie route `/api/auth/login`, puis est servi par le jeton que cette route lui rend.
 *
 * Étapes :
 * 1. le supradmin vérifie la connexion de l'école à KLASSCI ;
 * 2. les quatre rôles se connectent par KLASSCI ;
 * 3. l'enseignant active, démarre et enregistre la visio de sa séance KLASSCI ; l'enregistrement
 *    devient un chapitre de son cours, et l'élève de la classe le lit.
 */
final class ParcoursEcoleKlassciTest extends TestCase
{
    use RefreshDatabase;

    private const KLASSCI = 'https://demo.klassci.test/api/lms';

    private const SEANCE = 90501;

    private const MATIERE = 7701;

    private const CLASSE = 3301;

    private const SECRET_WEBHOOK = 'secret-parcours-1618';

    private const EVALUATION = 6601;

    /** L'identité d'ENSEIGNANT KLASSCI du professeur (#1409), sans laquelle il ne programme rien. */
    private const IDENTITE_ENSEIGNANT = 5103;

    private const VIDEO = 'https://enregistrements.example.test/parcours-1618.mp4';

    /** Les comptes de l'école chez KLASSCI : identifiant => [id KLASSCI, rôle KLASSCI, rôle LMS attendu]. */
    private const COMPTES = [
        'admin.demo' => [9101, 'admin', 'admin'],
        'coord.demo' => [9102, 'coordinateur', 'coordinateur'],
        'prof.demo' => [9103, 'enseignant', 'enseignant'],
        'eleve.demo' => [9104, 'etudiant', 'etudiant'],
    ];

    private Institution $ecole;

    /** @var list<string> Les appels HTTP qui ne vont pas vers KLASSCI : aucun n'est prévu. */
    private array $appelsHorsKlassci = [];

    /** @var list<array<string, mixed>> Les erreurs journalisées : un service qui rend 500 y dit pourquoi. */
    private array $erreursJournalisees = [];

    /** @var list<mixed> Les notes que KLASSCI a reçues. */
    private array $notesRecues = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.visio.webhook_secret' => self::SECRET_WEBHOOK, 'queue.default' => 'sync']);
        $this->ecole = Institution::factory()->create([
            'slug' => 'demo-klassci',
            'is_active' => true,
            'mode' => InstitutionMode::Klassci,
            'klassci_api_url' => self::KLASSCI,
        ]);
        Event::listen(MessageLogged::class, function (MessageLogged $message): void {
            if (in_array($message->level, ['error', 'critical', 'alert', 'emergency'], true)) {
                $this->erreursJournalisees[] = ['message' => $message->message] + $message->context;
            }
        });
        Http::preventStrayRequests();
        Http::fake(fn (Request $requete) => $this->klassci($requete));
    }

    public function test_1_le_supradmin_verifie_la_connexion_de_l_ecole_a_klassci(): void
    {
        $supradmin = User::factory()->create(['institution_id' => null, 'role' => 'supradmin']);

        $this->withToken($supradmin->createToken('parcours')->plainTextToken)
            ->postJson("/api/admin/institutions/{$this->ecole->id}/test-connection")
            ->assertOk()
            ->assertJsonPath('success', true);
    }

    public function test_2_les_quatre_roles_se_connectent_par_klassci(): void
    {
        foreach (self::COMPTES as $identifiant => [, , $roleLms]) {
            $connexion = $this->connecter($identifiant);

            $connexion->assertOk()->assertJsonPath('data.user.role', $roleLms);
            $this->avecLeJeton($connexion)->getJson('/api/auth/me')->assertOk();
        }
    }

    public function test_3_l_enseignant_enregistre_sa_seance_et_l_eleve_lit_le_chapitre(): void
    {
        $prof = $this->connecter('prof.demo')->assertOk();
        $eleve = $this->connecter('eleve.demo')->assertOk();
        $lecon = $this->leconDuProf($this->compte('prof.demo'));

        $this->gestes($prof, ['activate-visio', 'start-visio']);
        // #1881 : l'activation par la vraie route range l'identité d'ENSEIGNANT du professeur, pas son compte.
        self::assertSame(self::IDENTITE_ENSEIGNANT, (int) Seance::query()->where('klassci_seance_id', self::SEANCE)->value('klassci_enseignant_id'));
        // L'écran recueille le consentement de l'enseignant à la captation AVANT d'enregistrer.
        $consentement = $this->avecLeJeton($prof)->postJson('/api/lms/visio/consent', ['captation' => true, 'diffusion' => true, 'reutilisation' => true]);
        self::assertTrue($consentement->isSuccessful(), $this->diagnostic('visio/consent', $consentement));
        $this->gestes($prof, ['recording/start', 'recording/stop']);

        $enregistrement = SeanceRecording::query()
            ->where('seance_id', Seance::query()->where('klassci_seance_id', self::SEANCE)->value('id'))
            ->latest('id')->firstOrFail();
        self::assertSame(SeanceRecordingStatus::Processing, $enregistrement->status);

        $this->fournisseurAnnonce($enregistrement)->assertStatus(202);

        $enregistrement->refresh();
        self::assertNotNull($enregistrement->chapter_id, $this->pourquoiSansChapitre($enregistrement, $lecon));
        $chapitre = Chapter::query()->findOrFail($enregistrement->chapter_id);
        self::assertSame($lecon->id, $chapitre->lesson_id);
        $this->avecLeJeton($eleve)->getJson("/api/chapters/{$chapitre->id}")
            ->assertOk()
            ->assertJsonPath('data.video_url', self::VIDEO);
    }

    /** @param  list<string>  $gestes  les gestes de l'enseignant sur sa séance, dans l'ordre de l'écran */
    private function gestes(TestResponse $prof, array $gestes): void
    {
        foreach ($gestes as $geste) {
            $reponse = $this->avecLeJeton($prof)->postJson('/api/lms/seances/'.self::SEANCE."/{$geste}");
            self::assertSame(200, $reponse->status(), $this->diagnostic($geste, $reponse));
        }
    }

    /**
     * Pourquoi l'enregistrement n'a pas de chapitre : son statut et son motif (le résolveur ne journalise
     * qu'un warning, que ce test ne collecte pas), l'espace KLASSCI de la séance, et le cours attendu.
     */
    private function pourquoiSansChapitre(SeanceRecording $enregistrement, Lesson $lecon): string
    {
        $seance = Seance::query()->withoutGlobalScopes()->find($enregistrement->seance_id);

        return 'Enregistrement sans chapitre : '.json_encode([
            'statut' => $enregistrement->status->value,
            'motif' => $enregistrement->error_message,
            'seance' => $seance?->only(['institution_id', 'klassci_matiere_id', 'klassci_classe_id', 'klassci_enseignant_id', 'matiere_id', 'classe_id']),
            'cours' => $lecon->only(['institution_id', 'matiere_id', 'classe_id', 'enseignant_id']),
            'enseignant' => User::query()->withoutGlobalScopes()->find($lecon->enseignant_id)?->only(['id', 'klassci_enseignant_id']),
        ], JSON_UNESCAPED_UNICODE);
    }

    /** Le geste, la réponse, et les erreurs journalisées pendant la requête. */
    private function diagnostic(string $geste, TestResponse $reponse): string
    {
        $erreurs = array_map(
            static fn (array $e): array => array_intersect_key($e, array_flip(['message', 'exception_class', 'error'])),
            $this->erreursJournalisees,
        );

        return "{$geste} : ".$reponse->getContent().'
Erreurs journalisées : '.json_encode($erreurs, JSON_UNESCAPED_UNICODE);
    }

    public function test_4_une_evaluation_va_de_sa_creation_aux_notes_dans_klassci(): void
    {
        $prof = $this->connecter('prof.demo')->assertOk();
        $eleve = $this->connecter('eleve.demo')->assertOk();

        $creation = $this->avecLeJeton($prof)->postJson('/api/evaluations', [
            'klassci_evaluation_id' => self::EVALUATION,
            'klassci_matiere_id' => self::MATIERE,
            'klassci_classe_id' => self::CLASSE,
            'titre' => 'Devoir de démonstration',
            'type' => 'qcm',
            'duree_minutes' => 30,
            'date_evaluation' => now()->toDateTimeString(),
            'questions' => [['question' => 'Deux plus deux ?', 'type' => 'qcm', 'points' => 20, 'options' => ['4', '5'], 'correct_answers' => ['4']]],
        ]);
        self::assertSame(201, $creation->status(), $this->diagnostic('création', $creation));
        $id = (int) $creation->json('data.id');
        $question = (int) $creation->json('data.questions.0.id');

        $this->appel($prof, "/api/evaluations/{$id}/publish", 'publication');
        $this->appel($eleve, "/api/evaluations/{$id}/start", 'démarrage par l\'élève');
        $this->appel($eleve, "/api/evaluations/{$id}/submit", 'remise par l\'élève', ['answers' => [(string) $question => '4']], 201);
        $this->appel($prof, "/api/evaluations/{$id}/sync-klassci", 'envoi des notes vers KLASSCI');

        self::assertNotSame([], $this->notesRecues, 'KLASSCI a reçu les notes de l\'évaluation.');
    }

    /** @param  array<string, mixed>  $corps */
    private function appel(TestResponse $compte, string $route, string $geste, array $corps = [], int $attendu = 200): void
    {
        $reponse = $this->avecLeJeton($compte)->postJson($route, $corps);
        self::assertSame($attendu, $reponse->status(), $this->diagnostic($geste, $reponse));
    }

    /**
     * Chaque requête de production repart d'instances neuves. Un test, lui, garde le même
     * conteneur : sans cet oubli, une résolution mémoïsée par une requête précédente (le
     * `KlassciConfigResolver`, `scoped`, résolu SANS utilisateur pendant le login) servirait
     * à la suivante, ce qui n'arrive jamais en production.
     */
    private function nouvelleRequete(): void
    {
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();
        $this->app->forgetScopedInstances();
    }

    private function connecter(string $identifiant): TestResponse
    {
        $this->nouvelleRequete();

        return $this->postJson('/api/auth/login', ['username' => $identifiant, 'password' => 'mot-de-passe-demo']);
    }

    private function avecLeJeton(TestResponse $connexion): static
    {
        $this->nouvelleRequete();

        return $this->withToken((string) $connexion->json('data.token'));
    }

    private function compte(string $identifiant): User
    {
        return User::withoutGlobalScopes()->where('klassci_id', self::COMPTES[$identifiant][0])->firstOrFail();
    }

    /** Le cours publié de l'enseignant, dans la matière et la classe de sa séance KLASSCI. */
    private function leconDuProf(User $prof): Lesson
    {
        // #1629 : la connexion de l'enseignant a synchronisé sa matière KLASSCI dans son école.
        $matiere = Matiere::query()->withoutGlobalScopes()->where('institution_id', $this->ecole->id)->where('klassci_id', self::MATIERE)->first();
        self::assertNotNull($matiere, 'La connexion de l\'enseignant a synchronisé sa matière KLASSCI.');
        // #1233 : la connexion de l'élève donne à sa classe KLASSCI un miroir local (SyncUserClasses, file synchrone
        // ici). La recréer violait l'unicité (klassci_id, école) : le cours se range dans la classe synchronisée.
        $classe = Classe::query()->withoutGlobalScopes()->where('institution_id', $this->ecole->id)->where('klassci_id', self::CLASSE)->first();
        self::assertNotNull($classe, 'La connexion de l\'élève a synchronisé sa classe KLASSCI.');

        return Lesson::factory()->create([
            'institution_id' => $this->ecole->id,
            'matiere_id' => $matiere->id,
            'classe_id' => $classe->id,
            'enseignant_id' => $prof->id,
            'status' => LessonStatus::Published,
        ]);
    }

    private function fournisseurAnnonce(SeanceRecording $enregistrement): TestResponse
    {
        $this->nouvelleRequete();
        $corps = ['recording_id' => $enregistrement->id, 'url' => self::VIDEO, 'provider' => 'external'];
        $horodatage = (string) time();
        $brut = json_encode($corps, JSON_THROW_ON_ERROR);

        return $this->postJson('/api/webhooks/visio/recording-ready', $corps, [
            'X-Visio-Signature' => 'sha256='.hash_hmac('sha256', $horodatage."\nparcours-1618\n".$brut, self::SECRET_WEBHOOK),
            'X-Visio-Timestamp' => $horodatage,
            'X-Visio-Nonce' => 'parcours-1618',
        ]);
    }

    protected function tearDown(): void
    {
        self::assertSame([], $this->appelsHorsKlassci, 'Appels HTTP hors de KLASSCI, non simulés.');
        parent::tearDown();
    }

    /** KLASSCI simulé : chaque appel du LMS reçoit la réponse que KLASSCI lui donnerait. */
    private function klassci(Request $requete): mixed
    {
        if (! str_starts_with($requete->url(), self::KLASSCI)) {
            $this->appelsHorsKlassci[] = $requete->method().' '.$requete->url();

            return Http::response(['parcours' => 'appel non simulé'], 599);
        }
        $chemin = substr($requete->url(), strlen(self::KLASSCI));
        $chemin = (string) strtok($chemin, '?');

        return match (true) {
            $chemin === '' || $chemin === '/' => Http::response(['success' => true], 200),
            $chemin === '/auth/check-user' => Http::response(['success' => true, 'data' => ['found' => true]], 200),
            $chemin === '/auth/login' => $this->klassciConnecte($requete),
            $chemin === '/me/teacher-dashboard' => Http::response(['success' => true, 'data' => ['matieres' => [self::matiereKlassci()]]], 200),
            $chemin === '/matieres' => Http::response(['success' => true, 'data' => [self::matiereKlassci()]], 200),
            $chemin === '/emploi-temps' => Http::response(['success' => true, 'data' => [self::seanceKlassci()]], 200),
            $chemin === '/classes' => Http::response(['success' => true, 'data' => [['id' => self::CLASSE, 'libelle' => 'BTS 1 Démo']]], 200),
            $chemin === '/evaluations/'.self::EVALUATION.'/notes' => $this->klassciRecoitLesNotes($requete),
            $chemin === '/me/dashboard' => Http::response(['success' => true, 'data' => ['classe' => ['id' => self::CLASSE, 'name' => 'BTS 1 Démo']]], 200),
            default => Http::response(['success' => true, 'data' => []], 200),
        };
    }

    private function klassciRecoitLesNotes(Request $requete): mixed
    {
        $notes = $requete->data()['notes'] ?? [];
        $this->notesRecues = array_merge($this->notesRecues, is_array($notes) ? array_values($notes) : []);

        return Http::response(['success' => true, 'data' => ['saved_count' => is_array($notes) ? count($notes) : 0]], 200);
    }

    private function klassciConnecte(Request $requete): mixed
    {
        $identifiant = (string) ($requete->data()['username'] ?? '');
        if (! isset(self::COMPTES[$identifiant])) {
            return Http::response(['success' => false, 'message' => 'Identifiants invalides'], 401);
        }
        [$id, $role] = self::COMPTES[$identifiant];

        return Http::response(['success' => true, 'data' => [
            'user' => ['id' => $id, 'email' => $identifiant.'@demo-klassci.test', 'name' => ucfirst($identifiant), 'role' => $role]
                + ($role === 'enseignant' ? ['enseignant_id' => self::IDENTITE_ENSEIGNANT] : []),
            'token' => 'jeton-klassci-'.$id,
        ], 'meta' => []], 200);
    }

    /** @return array<string, mixed> */
    private static function matiereKlassci(): array
    {
        return ['id' => self::MATIERE, 'nom' => 'Génie civil'];
    }

    /** @return array<string, mixed> La séance du jour, en cours : la visio peut démarrer. */
    private static function seanceKlassci(): array
    {
        return [
            'id' => self::SEANCE,
            'matiere' => self::matiereKlassci(),
            'classe' => ['id' => self::CLASSE, 'libelle' => 'BTS 1 Démo'],
            'programmation' => [
                'date_seance' => now()->format('Y-m-d'),
                'heure_debut' => now()->subMinutes(5)->format('Y-m-d H:i:s'),
                'heure_fin' => now()->addHour()->format('Y-m-d H:i:s'),
            ],
            'enseignant' => ['id' => self::COMPTES['prof.demo'][0]],
        ];
    }
}
