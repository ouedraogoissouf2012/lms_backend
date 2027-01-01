<?php

declare(strict_types=1);

namespace Tests\Feature\Visio;

use App\Enums\ConsentPurpose;
use App\Enums\InstitutionMode;
use App\Models\Chapter;
use App\Models\Classe;
use App\Models\Consent;
use App\Models\Institution;
use App\Models\Lesson;
use App\Models\Seance;
use App\Models\SeanceRecording;
use App\Models\SeanceRecordingIntervenant;
use App\Models\User;
use App\Models\UserClass;
use Carbon\Carbon;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\ActsAsTenantUser;
use Tests\Concerns\BuildsEcoleIndependante;
use Tests\TestCase;

/**
 * frontend_lms#913 (F1) — la règle de diffusion des enregistrements (#1917) se lit EN LOT : les lectures
 * d'une classe dont un seul chapitre est un enregistrement (un apprenant entendu) sont celles d'une classe
 * dont les six chapitres le sont (deux apprenants entendus chacun, six lanceurs, six séances).
 *
 * Avant F1, chaque enregistrement ajoutait sa lecture des apprenants entendus, celle du jour de sa séance
 * et une lecture des consentements par compte et par finalité : jusqu'à 2 × (1 + intervenants) + 2.
 *
 * Mesure (mémoire du projet, #1206) : horloge figée, une requête de chauffe, puis les seuls `select`,
 * listes `in (…)` normalisées, triés. Les chapitres sont six dans les deux scènes : seul le nombre
 * d'enregistrements et d'apprenants entendus change. Vrais jetons ; une seconde école, de même forme,
 * existe pendant chaque mesure ; les deux volets.
 */
final class LaRegleDeDiffusionSeLitEnLotTest extends TestCase
{
    use ActsAsTenantUser;
    use BuildsEcoleIndependante;
    use RefreshDatabase;

    private const CHAPITRES = 6;

    private const CHEMIN = 'recordings/913/video/enregistrement.mp4';

    private const CLASSE_KLASSCI = 913001;

    /** Le dernier matricule KLASSCI donné : chaque élève du miroir a le sien. */
    private int $matricule = 913100;

    /** @return iterable<string, array{0: InstitutionMode}> */
    public static function volets(): iterable
    {
        yield 'école KLASSCI' => [InstitutionMode::Klassci];
        yield 'école autonome' => [InstitutionMode::Standalone];
    }

    #[DataProvider('volets')]
    public function test_le_decrochage_lit_autant_pour_un_enregistrement_que_pour_six(InstitutionMode $volet): void
    {
        $lecture = function (array $scene): TestResponse {
            $reponse = $this->withToken($scene['jetonCoordinateur'])->getJson('/api/lms/classes/'.$scene['classeDeLaRoute'].'/decrochage');
            $reponse->assertOk()->assertJsonPath('data.effectif', 3);

            return $reponse;
        };

        $this->compare($this->selectsDe($this->scene($volet, 1, 1), $lecture), $this->selectsDe($this->scene($volet, self::CHAPITRES, 2), $lecture));
    }

    #[DataProvider('volets')]
    public function test_la_liste_des_chapitres_de_l_eleve_lit_autant_pour_un_enregistrement_que_pour_six(InstitutionMode $volet): void
    {
        $lecture = function (array $scene): TestResponse {
            $reponse = $this->withToken($scene['jetonEleve'])->getJson('/api/lessons/'.$scene['lecon']->id.'/chapters')->assertOk();
            // Diffusion sans Réutilisation, élève arrivé après le cours : chaque enregistrement lui est masqué.
            self::assertCount(self::CHAPITRES - $scene['enregistrements'], (array) $reponse->json('data'));

            return $reponse;
        };

        $this->compare($this->selectsDe($this->scene($volet, 1, 1), $lecture), $this->selectsDe($this->scene($volet, self::CHAPITRES, 2), $lecture));
    }

    /**
     * @param  list<string>  $petit
     * @param  list<string>  $grand
     */
    private function compare(array $petit, array $grand): void
    {
        self::assertNotEmpty(preg_grep('/from [`"]?consents[`"]?/i', $grand), 'la mesure ne passe pas par la règle de diffusion');
        self::assertSame($petit, $grand, sprintf(
            "1 enregistrement : %d lectures ; %d : %d.\nEn plus avec %d : %s\nEn moins avec %d : %s",
            count($petit), self::CHAPITRES, count($grand), self::CHAPITRES, $this->ecart($grand, $petit), self::CHAPITRES, $this->ecart($petit, $grand),
        ));
    }

    /**
     * Les `select` de la seconde lecture (la première chauffe les caches), listes `in (…)` normalisées, triés.
     *
     * @param  array{classeDeLaRoute: int, lecon: Lesson, jetonCoordinateur: string, jetonEleve: string, enregistrements: int}  $scene
     * @param  callable(array{classeDeLaRoute: int, lecon: Lesson, jetonCoordinateur: string, jetonEleve: string, enregistrements: int}): TestResponse  $lecture
     * @return list<string>
     */
    private function selectsDe(array $scene, callable $lecture): array
    {
        $lecture($scene);
        $this->app['auth']->forgetGuards();

        $requetes = [];
        DB::listen(static function (QueryExecuted $requete) use (&$requetes): void {
            $requetes[] = $requete->sql;
        });
        $lecture($scene);
        // `DB::listen` ne se retire pas : la liste est figée au moment de la mesure.
        $mesure = $requetes;

        $selects = array_values(array_map(
            static fn (string $sql): string => (string) preg_replace('/ in \([^)]*\)/i', ' in (…)', $sql),
            array_filter($mesure, static fn (string $sql): bool => stripos(ltrim($sql), 'select') === 0),
        ));
        sort($selects);

        return $selects;
    }

    /**
     * Les requêtes de `$a` absentes de `$b`, multiplicité comprise.
     *
     * @param  list<string>  $a
     * @param  list<string>  $b
     */
    private function ecart(array $a, array $b): string
    {
        $reste = array_count_values($b);
        $ecart = [];
        foreach ($a as $sql) {
            if (($reste[$sql] ?? 0) > 0) {
                $reste[$sql]--;
            } else {
                $ecart[] = $sql;
            }
        }

        return $ecart === [] ? '(rien)' : implode(' | ', $ecart);
    }

    /**
     * Une classe de trois élèves, une leçon de six chapitres vidéo, dont `$enregistrements` sont des
     * enregistrements, chacun d'un lanceur et d'une séance à lui, avec `$intervenants` élèves entendus.
     * Une seconde école, autonome, de même forme, existe à côté.
     *
     * @return array{classeDeLaRoute: int, lecon: Lesson, jetonCoordinateur: string, jetonEleve: string, enregistrements: int}
     */
    private function scene(InstitutionMode $volet, int $enregistrements, int $intervenants): array
    {
        $this->travelTo(Carbon::parse('2026-12-20 10:00:00', 'UTC'));
        $this->disableKlassciMiddleware();
        Cache::flush();
        $this->classeEnregistree($this->ecole(InstitutionMode::Standalone), false, $enregistrements, $intervenants);

        return $this->classeEnregistree($this->ecole($volet), $volet === InstitutionMode::Klassci, $enregistrements, $intervenants);
    }

    /** @return array{classeDeLaRoute: int, lecon: Lesson, jetonCoordinateur: string, jetonEleve: string, enregistrements: int} */
    private function classeEnregistree(Institution $ecole, bool $klassci, int $enregistrements, int $intervenants): array
    {
        $classe = Classe::factory()->create([
            'institution_id' => $ecole->id,
            'klassci_id' => $klassci ? self::CLASSE_KLASSCI : null,
        ]);
        $matiere = $this->matiere($ecole, 'Histoire');
        $formateur = $this->membre($ecole, 'enseignant');
        $eleves = [$this->eleve($classe, $klassci), $this->eleve($classe, $klassci), $this->eleve($classe, $klassci)];
        $coordinateur = $this->membre($ecole, 'coordinateur');
        $coordinateur->forceFill(['klassci_token' => $klassci ? 'jeton-coordinateur' : null])->save();

        $lecon = Lesson::factory()->create([
            'institution_id' => $ecole->id, 'classe_id' => $classe->id, 'matiere_id' => $matiere->id,
            'enseignant_id' => $formateur->id, 'status' => 'published', 'published_at' => now()->subDays(10),
        ]);
        for ($ordre = 1; $ordre <= self::CHAPITRES; $ordre++) {
            $chapitre = Chapter::factory()->create([
                'lesson_id' => $lecon->id, 'matiere_id' => $matiere->id, 'enseignant_id' => $formateur->id,
                'institution_id' => $ecole->id, 'order' => $ordre,
                'content_type' => 'video', 'video_provider' => 'jibri', 'video_url' => self::CHEMIN,
            ]);
            if ($ordre <= $enregistrements) {
                $this->enregistrement($classe, $lecon, $chapitre, array_slice($eleves, 0, $intervenants), $klassci);
            }
        }

        return [
            // Une école KLASSCI désigne la classe par son identifiant KLASSCI (#1704).
            'classeDeLaRoute' => $klassci ? self::CLASSE_KLASSCI : $classe->id,
            'lecon' => $lecon,
            'jetonCoordinateur' => $this->tokenFor($coordinateur),
            'jetonEleve' => $this->tokenFor($eleves[2]),
            'enregistrements' => $enregistrements,
        ];
    }

    /**
     * Un lanceur à lui, une séance à lui il y a douze jours : la Diffusion (globale et propre à la séance)
     * sans la Réutilisation ; chaque apprenant entendu accorde les deux.
     *
     * @param  list<User>  $entendus
     */
    private function enregistrement(Classe $classe, Lesson $lecon, Chapter $chapitre, array $entendus, bool $klassci): void
    {
        $ecole = Institution::query()->findOrFail($classe->institution_id);
        $lanceur = $this->membre($ecole, 'enseignant');
        $seance = Seance::factory()->forInstitution($ecole)->create([
            'created_by' => $lanceur->id,
            'klassci_enseignant_id' => null,
            'classe_id' => $klassci ? null : $classe->id,
            'klassci_classe_id' => $klassci ? self::CLASSE_KLASSCI : null,
            'date_seance' => now()->subDays(12)->toDateString(),
        ]);
        $recording = SeanceRecording::factory()->forSeance($seance)->ready()->create([
            'lesson_id' => $lecon->id, 'chapter_id' => $chapitre->id, 'recording_url' => self::CHEMIN,
            'started_by_user_id' => $lanceur->id, 'started_at' => now()->subDays(12),
        ]);

        $this->consent($lanceur, ConsentPurpose::Diffusion, true, null);
        $this->consent($lanceur, ConsentPurpose::Diffusion, true, $seance);
        $this->consent($lanceur, ConsentPurpose::Reutilisation, false, null);
        foreach ($entendus as $entendu) {
            SeanceRecordingIntervenant::query()->create([
                'institution_id' => $ecole->id, 'seance_recording_id' => $recording->id,
                'user_id' => $entendu->id, 'granted_by_user_id' => $lanceur->id,
            ]);
            $this->consent($entendu, ConsentPurpose::Diffusion, true, null);
            $this->consent($entendu, ConsentPurpose::Reutilisation, true, null);
        }
    }

    private function consent(User $compte, ConsentPurpose $finalite, bool $accorde, ?Seance $seance): void
    {
        Consent::query()->create([
            'institution_id' => $compte->institution_id, 'user_id' => $compte->id, 'seance_id' => $seance?->id,
            'purpose' => $finalite, 'granted' => $accorde, 'granted_at' => now()->subDays(30),
            'revoked_at' => $accorde ? null : now()->subDays(30), 'actor_user_id' => $compte->id,
        ]);
    }

    /** Un élève actif de la classe, arrivé aujourd'hui : par le pivot (autonome) ou le miroir KLASSCI. */
    private function eleve(Classe $classe, bool $klassci): User
    {
        $ecole = Institution::query()->findOrFail($classe->institution_id);
        $eleve = $this->membre($ecole, 'etudiant');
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
