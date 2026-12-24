<?php

declare(strict_types=1);

namespace Tests\Feature\Visio;

use App\Models\Classe;
use App\Models\ESBTPAttendance;
use App\Models\Institution;
use App\Models\Seance;
use App\Models\User;
use App\Models\UserClass;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\ActsAsTenantUser;
use Tests\TestCase;

/**
 * #1917, PR-5 — le statut de l'enregistrement sert au client modérateur ce qu'il doit appliquer.
 *
 * - La politique de captation, lue dans `config/visio.php`, et ses consignes pour la durée de
 *   l'enregistrement : couper d'office micros et caméras des apprenants (modération Jitsi), faire
 *   suivre l'enseignant par l'enregistreur (`setFollowMe`, `recorderOnly`). Rien n'est écrit en dur
 *   côté front : changer la configuration change les consignes servies.
 * - Au seul modérateur : les apprenants présents qui peuvent parler (Captation ET Diffusion).
 *   Le consentement d'un apprenant n'est pas montré à ses camarades.
 *
 * Le statut (`GET`), le démarrage et l'arrêt servent la même forme. Vrais jetons, deux volets.
 */
final class LaPolitiqueDeCaptationServieTest extends TestCase
{
    use ActsAsTenantUser;
    use RefreshDatabase;

    private const CLASSE_KLASSCI = 7301;

    private bool $autonome;

    private Institution $ecole;

    private Classe $classe;

    private User $enseignant;

    private Seance $seance;

    private int $klassciId = 940001;

    /** @return iterable<string, array{0: string}> */
    public static function volets(): iterable
    {
        yield 'école KLASSCI' => ['klassci'];
        yield 'école autonome' => ['standalone'];
    }

    #[DataProvider('volets')]
    public function test_le_statut_sert_la_politique_et_ses_consignes(string $volet): void
    {
        $this->ecole($volet);
        $eleve = $this->eleve();

        $politique = $this->statutPour($eleve)->json('data.politique');

        self::assertSame([
            'capture_teacher_view' => true,
            'capture_screen_share' => true,
            'capture_learner_tiles' => false,
            'capture_learner_audio' => false,
            'pendant_l_enregistrement' => [
                'couper_micros_apprenants' => true,
                'couper_cameras_apprenants' => true,
                'enregistreur_suit_l_enseignant' => true,
            ],
        ], $politique);
    }

    #[DataProvider('volets')]
    public function test_les_consignes_suivent_la_configuration(string $volet): void
    {
        $this->ecole($volet);
        $eleve = $this->eleve();
        config(['visio.recording.capture_learner_audio' => true, 'visio.recording.capture_learner_tiles' => true]);

        $consignes = $this->statutPour($eleve)->json('data.politique.pendant_l_enregistrement');

        self::assertSame([
            'couper_micros_apprenants' => false,
            'couper_cameras_apprenants' => false,
            'enregistreur_suit_l_enseignant' => false,
        ], $consignes);
    }

    #[DataProvider('volets')]
    public function test_le_moderateur_recoit_les_apprenants_qui_peuvent_parler(string $volet): void
    {
        $this->ecole($volet);
        $peutParler = $this->eleveDansLaVisio(captation: true, diffusion: true);
        $sansDiffusion = $this->eleveDansLaVisio(captation: true, diffusion: false);
        $absent = $this->eleve();
        $this->consentir($absent, captation: true, diffusion: true);

        $demarrage = $this->asTenant($this->enseignant)->postJson($this->url('start'))->assertOk();
        self::assertSame([$peutParler->id], $demarrage->json('data.apprenants_pouvant_parler'));
        self::assertIsArray($demarrage->json('data.politique'), 'le démarrage ne sert pas la politique');

        self::assertSame([$peutParler->id], $this->statutPour($this->enseignant)->json('data.apprenants_pouvant_parler'));
        $admin = User::factory()->for($this->ecole)->create(['role' => 'admin']);
        self::assertSame([$peutParler->id], $this->statutPour($admin)->json('data.apprenants_pouvant_parler'));
        self::assertNotContains($sansDiffusion->id, $this->statutPour($this->enseignant)->json('data.apprenants_pouvant_parler'));
    }

    #[DataProvider('volets')]
    public function test_un_apprenant_ne_voit_pas_les_consentements_de_ses_camarades(string $volet): void
    {
        $this->ecole($volet);
        $camarade = $this->eleveDansLaVisio(captation: true, diffusion: true);
        $eleve = $this->eleveDansLaVisio(captation: false, diffusion: false);

        $donnees = $this->statutPour($eleve)->json('data');

        self::assertIsArray($donnees);
        self::assertArrayHasKey('apprenants_pouvant_parler', $donnees);
        self::assertNull($donnees['apprenants_pouvant_parler'], 'un apprenant lit qui peut parler parmi ses camarades');
        self::assertStringNotContainsString((string) $camarade->email, (string) json_encode($donnees));
    }

    #[DataProvider('volets')]
    public function test_l_arret_sert_aussi_la_politique(string $volet): void
    {
        $this->ecole($volet);
        $this->asTenant($this->enseignant)->postJson($this->url('start'))->assertOk();

        $arret = $this->asTenant($this->enseignant)->postJson($this->url('stop'))->assertOk();

        self::assertTrue($arret->json('data.politique.pendant_l_enregistrement.couper_micros_apprenants'));
        self::assertSame([], $arret->json('data.apprenants_pouvant_parler'));
    }

    private function ecole(string $volet): void
    {
        $this->disableKlassciMiddleware();
        Cache::flush();
        $this->autonome = $volet === 'standalone';

        $this->ecole = $this->autonome ? Institution::factory()->standalone()->create() : Institution::factory()->create();
        $this->classe = Classe::factory()->create([
            'institution_id' => $this->ecole->id,
            'klassci_id' => $this->autonome ? null : self::CLASSE_KLASSCI,
        ]);
        $this->enseignant = User::factory()->teacher()->for($this->ecole)->create(['klassci_id' => null, 'klassci_enseignant_id' => null]);
        $this->seance = Seance::factory()->forInstitution($this->ecole)->visioActive()->create([
            'created_by' => $this->enseignant->id,
            'klassci_enseignant_id' => null,
            'classe_id' => $this->autonome ? $this->classe->id : null,
            'klassci_classe_id' => $this->autonome ? null : self::CLASSE_KLASSCI,
        ]);
        $this->consentir($this->enseignant, captation: true, diffusion: true);
    }

    private function eleve(): User
    {
        $eleve = User::factory()->for($this->ecole)->create([
            'role' => 'etudiant',
            'klassci_id' => $this->autonome ? null : $this->klassciId++,
            'klassci_token' => $this->autonome ? null : 'jeton-klassci',
        ]);

        if ($this->autonome) {
            $this->classe->etudiants()->attach($eleve->id, ['statut' => 'actif', 'date_inscription' => now()->subDays(10)->toDateString()]);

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

    private function eleveDansLaVisio(bool $captation, bool $diffusion): User
    {
        $eleve = $this->eleve();
        $this->consentir($eleve, $captation, $diffusion);
        ESBTPAttendance::query()->create([
            'seance_id' => $this->seance->id,
            'user_id' => $eleve->id,
            'institution_id' => $this->ecole->id,
            'joined_at' => now(),
            'last_seen_at' => now(),
            'status' => 'connected',
            'is_observer' => false,
        ]);

        return $eleve;
    }

    private function consentir(User $compte, bool $captation, bool $diffusion): void
    {
        $this->asTenant($compte)->postJson('/api/lms/visio/consent', [
            'captation' => $captation,
            'diffusion' => $diffusion,
            'reutilisation' => false,
        ])->assertOk();
    }

    private function statutPour(User $compte): TestResponse
    {
        return $this->asTenant($compte)->getJson("/api/lms/seances/{$this->seance->id}/recording")->assertOk();
    }

    private function url(string $suffixe): string
    {
        return "/api/lms/seances/{$this->seance->id}/recording/{$suffixe}";
    }
}
