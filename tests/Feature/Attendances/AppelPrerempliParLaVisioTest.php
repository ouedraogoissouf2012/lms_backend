<?php

declare(strict_types=1);

namespace Tests\Feature\Attendances;

use App\Enums\AttendanceMark;
use App\Enums\AttendanceOrigin;
use App\Enums\InstitutionMode;
use App\Jobs\FinalizeSeanceAttendances;
use App\Models\Classe;
use App\Models\ConnexionVisio;
use App\Models\ESBTPAttendance;
use App\Models\Institution;
use App\Models\Seance;
use App\Models\User;
use App\Services\Attendances\PresenceRetenue;
use App\Services\Roster\RosterAuthorityFactory;
use App\Services\Visio\AttendanceLifecycleService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Psr\Log\NullLogger;
use Tests\Concerns\ActsAsTenantUser;
use Tests\Concerns\BuildsEcoleIndependante;
use Tests\TestCase;

/**
 * #1885 lot 2 (ARRÊT 1 validé le 13/12) — l'appel arrive pré-rempli par le temps CUMULÉ en visio, et les présences
 * calculées sont écrites à la finalisation.
 *
 * Le défaut fermé : sans marque, `PresenceRetenue` comptait PRÉSENTE toute ligne connectée, quel que soit le temps
 * passé ; le seuil du lot 1 ne touchait donc ni les rapports ni le tableau de bord.
 *
 * Classe de cinq, visio réelle de 08:00 à 09:00 (60 min), seuil 50 % :
 * - Awa, toute la visio : 100 %, présente ;
 * - Brice, 08:00 → 08:30 : 50 % pile, présent ;
 * - Chantal, 08:00 → 08:29 : 48 %, absente, alors qu'elle s'est connectée ;
 * - Dédé, 08:10 → 09:00 : 83 %, entré plus de 5 min après le démarrage, en retard ;
 * - Eli, jamais connecté : absent.
 *
 * Jeton Bearer RÉEL, par `asTenant()`.
 */
final class AppelPrerempliParLaVisioTest extends TestCase
{
    use ActsAsTenantUser;
    use BuildsEcoleIndependante;
    use RefreshDatabase;

    private Institution $ecole;

    private User $enseignant;

    private Seance $seance;

    /** @var array<string, User> */
    private array $eleves = [];

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-13 10:00:00');
        $this->disableKlassciMiddleware();
        $this->ecole = $this->ecole();
        [$this->enseignant, $this->seance, $this->eleves] = $this->classeEnVisio($this->ecole);
    }

    public function test_la_lecture_rend_le_calcul_de_chaque_eleve_sans_rien_ecrire(): void
    {
        $data = $this->asTenant($this->enseignant)->getJson($this->url())->assertOk()->json('data');

        self::assertSame(50, $data['seuil_presence']);
        $calcul = [];
        foreach ($data['eleves'] as $eleve) {
            $calcul[$eleve['nom']] = $eleve['presence_calculee']['mark'];
        }
        self::assertSame(['Awa' => 'present', 'Brice' => 'present', 'Chantal' => 'absent', 'Dédé' => 'late', 'Eli' => 'absent'], $calcul);
        self::assertSame(
            ['mark' => 'absent', 'pourcentage' => 48, 'minutes' => 29, 'minutes_base' => 60, 'base' => 'reelle', 'provisoire' => false],
            $data['eleves'][2]['presence_calculee'],
        );
        self::assertSame(0, ESBTPAttendance::query()->withoutGlobalScopes()->whereNotNull('mark')->count(), 'Lire n écrit rien.');
    }

    public function test_pendant_la_visio_le_calcul_est_provisoire(): void
    {
        Carbon::setTestNow('2026-12-13 08:30:00');
        $this->seance->forceFill(['visio_ended_at' => null])->save();

        $eleves = $this->asTenant($this->enseignant)->getJson($this->url())->assertOk()->json('data.eleves');

        self::assertSame([true], array_values(array_unique(array_column(array_column($eleves, 'presence_calculee'), 'provisoire'))));
        self::assertSame('prevue', $eleves[0]['presence_calculee']['base']);
    }

    public function test_sans_visio_demarree_rien_n_est_calcule_mais_le_seuil_est_dit(): void
    {
        $this->seance->forceFill(['visio_started_at' => null, 'visio_ended_at' => null])->save();

        $data = $this->asTenant($this->enseignant)->getJson($this->url())->assertOk()->json('data');

        self::assertSame(50, $data['seuil_presence']);
        self::assertSame([null], array_values(array_unique(array_column($data['eleves'], 'presence_calculee'), SORT_REGULAR)));
    }

    /** Le client n'envoie jamais d'origine : le serveur la décide, en comparant à SON calcul. */
    public function test_l_origine_est_visio_si_la_marque_egale_le_calcul_sinon_deleguee(): void
    {
        $this->appel([['Awa', 'present'], ['Chantal', 'present'], ['Eli', 'absent']])->assertOk();

        self::assertSame(AttendanceOrigin::Visio, $this->ligne('Awa')->origin, 'Validée telle que calculée.');
        self::assertSame(AttendanceOrigin::Delegated, $this->ligne('Chantal')->origin, 'Corrigée à la main.');
        self::assertSame(AttendanceOrigin::Visio, $this->ligne('Eli')->origin);
        self::assertSame($this->enseignant->id, $this->ligne('Awa')->delegated_by_id, 'Qui a validé reste connu.');
    }

    public function test_un_calcul_provisoire_ne_donne_jamais_l_origine_visio(): void
    {
        Carbon::setTestNow('2026-12-13 08:45:00');
        $this->seance->forceFill(['visio_ended_at' => null])->save();
        $calcule = $this->asTenant($this->enseignant)->getJson($this->url())->json('data.eleves.0.presence_calculee.mark');

        $this->appel([['Awa', $calcule]])->assertOk();

        self::assertSame(AttendanceOrigin::Delegated, $this->ligne('Awa')->origin);
    }

    public function test_la_finalisation_ecrit_les_presences_calculees_et_ferme_le_defaut(): void
    {
        self::assertTrue(PresenceRetenue::estPresente($this->ligne('Chantal')), 'Le défaut : connectée = présente.');

        $this->finaliser();

        foreach (['Awa' => 'present', 'Brice' => 'present', 'Chantal' => 'absent', 'Dédé' => 'late', 'Eli' => 'absent'] as $nom => $marque) {
            $ligne = $this->ligne($nom);
            self::assertSame($marque, $ligne->mark?->value, $nom);
            self::assertSame(AttendanceOrigin::Visio, $ligne->origin, $nom);
            self::assertNull($ligne->delegated_by_id, $nom);
        }
        self::assertFalse(PresenceRetenue::estPresente($this->ligne('Chantal')), 'Sous le seuil : absente.');
        self::assertNull($this->ligne('Eli')->status, 'Jamais connecté : aucun statut visio.');
        self::assertNotNull($this->seance->fresh()?->presences_consignees_at);
    }

    public function test_une_marque_de_l_appel_l_emporte_sur_le_calcul(): void
    {
        $this->appel([['Chantal', 'present']])->assertOk();

        $this->finaliser();

        self::assertSame(AttendanceMark::Present, $this->ligne('Chantal')->mark);
        self::assertSame(AttendanceOrigin::Delegated, $this->ligne('Chantal')->origin);
    }

    public function test_une_seance_n_est_consignee_qu_une_fois(): void
    {
        $this->finaliser();
        $this->ecole->forceFill(['settings' => ['presence' => ['seuil_pourcentage' => 100]]])->save();
        ESBTPAttendance::query()->withoutGlobalScopes()->where('user_id', $this->eleves['Eli']->id)->delete();

        $this->finaliser();

        self::assertSame(AttendanceMark::Present, $this->ligne('Brice')->mark, 'Un nouveau seuil ne réécrit pas le passé.');
        self::assertSame(0, ESBTPAttendance::query()->withoutGlobalScopes()->where('user_id', $this->eleves['Eli']->id)->count());
    }

    public function test_une_ecole_klassci_n_ecrit_rien(): void
    {
        $klassci = $this->ecole(InstitutionMode::Klassci);
        [, $seance, $eleves] = $this->classeEnVisio($klassci);

        $this->finaliser();

        self::assertSame(0, ESBTPAttendance::query()->withoutGlobalScopes()->where('seance_id', $seance->id)->whereNotNull('mark')->count());
        self::assertNull($seance->fresh()?->presences_consignees_at);
        self::assertNull($this->ligneDe($seance, $eleves['Chantal'])->mark);
        self::assertSame(AttendanceMark::Absent, $this->ligne('Chantal')->mark, 'L école autonome, elle, est consignée.');
    }

    /** Deux écoles finalisées ensemble : chacune ses élèves, ses lignes et son seuil. */
    public function test_les_ecoles_restent_separees(): void
    {
        $autre = $this->ecole();
        $autre->forceFill(['settings' => ['presence' => ['seuil_pourcentage' => 40]]])->save();
        [, $seance, $eleves] = $this->classeEnVisio($autre);

        $this->finaliser();

        self::assertSame(AttendanceMark::Present, $this->ligneDe($seance, $eleves['Chantal'])->mark, '48 % ≥ 40 %.');
        self::assertSame(AttendanceMark::Absent, $this->ligne('Chantal')->mark, '48 % < 50 %.');
        self::assertSame([$autre->id], ESBTPAttendance::query()->withoutGlobalScopes()->where('seance_id', $seance->id)
            ->distinct()->pluck('institution_id')->all());
    }

    /** @return array{0: User, 1: Seance, 2: array<string, User>} */
    private function classeEnVisio(Institution $ecole): array
    {
        $classe = $this->classe($ecole, 'Terminale A '.$ecole->id);
        $enseignant = $this->membre($ecole, 'enseignant');
        $seance = $this->seanceEnVisio($ecole, $classe, $enseignant);
        $eleves = [];
        $connexions = ['Awa' => ['08:00', '09:00'], 'Brice' => ['08:00', '08:30'], 'Chantal' => ['08:00', '08:29'], 'Dédé' => ['08:10', '09:00'], 'Eli' => null];
        foreach ($connexions as $nom => $intervalle) {
            $eleve = $this->membre($ecole, 'etudiant');
            $eleve->forceFill(['name' => $nom])->save();
            $this->inscrire($eleve, $classe, 'actif');
            if ($intervalle !== null) {
                $this->connecter($seance, $eleve, ...$intervalle);
            }
            $eleves[$nom] = $eleve;
        }

        return [$enseignant, $seance, $eleves];
    }

    private function seanceEnVisio(Institution $ecole, Classe $classe, User $auteur): Seance
    {
        return Seance::factory()->for($ecole)->create([
            'date_seance' => '2026-12-13 08:00:00',
            'fin_seance' => '2026-12-13 09:00:00',
            'visio_started_at' => '2026-12-13 08:00:00',
            'visio_ended_at' => '2026-12-13 09:00:00',
            'classe_id' => $classe->id,
            'created_by' => $auteur->id,
            'klassci_seance_id' => null,
            'klassci_classe_id' => null,
            'klassci_enseignant_id' => null,
            'is_active' => true,
        ]);
    }

    private function connecter(Seance $seance, User $eleve, string $entree, string $sortie): void
    {
        ESBTPAttendance::factory()->create([
            'seance_id' => $seance->id,
            'user_id' => $eleve->id,
            'institution_id' => $seance->institution_id,
            'status' => 'disconnected',
            'joined_at' => '2026-12-13 '.$entree.':00',
            'left_at' => '2026-12-13 '.$sortie.':00',
        ]);
        ConnexionVisio::query()->create([
            'institution_id' => $seance->institution_id,
            'seance_id' => $seance->id,
            'user_id' => $eleve->id,
            'entree_at' => '2026-12-13 '.$entree.':00',
            'sortie_at' => '2026-12-13 '.$sortie.':00',
        ]);
    }

    /** Le job, hors du tenant de la requête précédente : comme en production. */
    private function finaliser(): void
    {
        $this->app->forgetScopedInstances();
        (new FinalizeSeanceAttendances)->handle(new NullLogger, app(AttendanceLifecycleService::class), app(RosterAuthorityFactory::class));
    }

    /** @param  list<array{0: string, 1: string}>  $marques */
    private function appel(array $marques): TestResponse
    {
        return $this->asTenant($this->enseignant)->putJson($this->url(), [
            'marques' => array_map(fn (array $m): array => ['user_id' => $this->eleves[$m[0]]->id, 'mark' => $m[1]], $marques),
        ]);
    }

    private function url(): string
    {
        return '/api/lms/seances/'.$this->seance->id.'/appel';
    }

    private function ligne(string $nom): ESBTPAttendance
    {
        return $this->ligneDe($this->seance, $this->eleves[$nom]);
    }

    private function ligneDe(Seance $seance, User $eleve): ESBTPAttendance
    {
        return ESBTPAttendance::query()->withoutGlobalScopes()
            ->where('seance_id', $seance->id)->where('user_id', $eleve->id)->firstOrFail();
    }
}
