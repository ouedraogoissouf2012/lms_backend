<?php

declare(strict_types=1);

namespace Tests\Feature\Classe\Fiche;

use App\Enums\InstitutionMode;
use App\Models\Program;
use App\Models\Seance;
use App\Models\SeanceUserHidden;
use App\Models\SousPeriode;
use App\Models\TrainingSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\ActsAsTenantUser;
use Tests\Concerns\BuildsEcoleIndependante;
use Tests\Concerns\ConstruitUneFicheDeClasse;
use Tests\Concerns\ValidatesAgainstOpenApi;
use Tests\TestCase;

/**
 * frontend_lms#913 (F2) : le programme d'une classe d'une école du LMS, sur un jeu dont le résultat est connu.
 *
 * L'école est à GMT+1 (Africa/Lagos). Le mardi 19 janvier 2027 à 10:20 (09:20 UTC), la sous-période « Trimestre 2 »
 * va du lundi 4 janvier au dimanche 28 mars 2027 : c'est la plage par défaut, douze semaines.
 *
 * | Séance (UTC) | semaine | statut | assiduité de l'apprenant | enregistrement |
 * |---|---|---|---|---|
 * | Cinétique, lun. 4, 07:00-09:00 | 1 | terminée | suivie (connecté en visio) | disponible, ouvert |
 * | Méiose, mar. 5, 09:00-11:00 | 1 | terminée | manquée (aucune ligne) | non diffusé |
 * | Permanence, mer. 6, 14:00-15:00, facultative | 1 | terminée | non suivie | leçon en brouillon : aucun |
 * | Philosophie, jeu. 7, 09:00-10:00 | 1 | terminée | justifiée | aucun |
 * | Minuit, dim. 10 à 23:30 (lun. 11 à 00:30 à Lagos), 2 h | 2 | terminée | manquée | aucun |
 * | Traitement, lun. 18, 09:00-10:00 | 3 | terminée | manquée | en préparation |
 * | Suites, mar. 19, 09:00-11:00, visio ouverte à 09:00 | 3 | en direct | — | — |
 * | Brassage, mer. 20 à 10:00, sans fin | 3 | à venir, fin estimée à 12:00 | — | — |
 * | Masquée, jeu. 21, 10:00-11:00, masquée par l'apprenant | 3 | absente pour lui, à venir pour la gestion | — | — |
 *
 * Charge : semaines planifiées 1, 2, 3 ; minutes non facultatives 300, 120, 360 → médiane 300 ; facultatives
 * 60, 0, 0 → 0 ; évaluations 3, 2, 2 → de 2 à 3 ; estimée (Brassage).
 *
 * Bruit jamais lu : une séance d'une autre classe, inactive, archivée, d'une autre école aux mêmes libellés, hors de
 * la plage ; une évaluation non publiée, en brouillon, d'une autre classe, hors de la plage.
 */
final class LeProgrammeDeLaClasseTest extends TestCase
{
    use ActsAsTenantUser;
    use BuildsEcoleIndependante;
    use ConstruitUneFicheDeClasse;
    use RefreshDatabase;
    use ValidatesAgainstOpenApi;

    /** @var array<string, mixed> */
    private array $scene;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2027-01-19 09:20:00', 'UTC'));
        $this->disableKlassciMiddleware();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_l_apprenant_lit_ses_seances_semaine_par_semaine_avec_son_assiduite_et_ses_enregistrements(): void
    {
        $this->jeu();

        $reponse = $this->fiche($this->scene['apprenant'], $this->scene['route'])->assertOk();

        $reponse->assertJsonPath('data.fuseau', 'Africa/Lagos')
            ->assertJsonPath('data.fenetre', ['du' => '2027-01-04', 'au' => '2027-03-28'])
            ->assertJsonPath('data.periode.sous_periode', ['libelle' => 'Trimestre 2', 'debut' => '2027-01-04', 'fin' => '2027-03-28'])
            ->assertJsonCount(12, 'data.semaines')
            ->assertJsonPath('data.semaines.0.debut', '2027-01-04')->assertJsonPath('data.semaines.0.fin', '2027-01-10')
            ->assertJsonPath('data.enseignants', [['id' => $this->scene['formateur']->id, 'nom' => 'Koffi Yao', 'matieres' => ['Mathématiques']]]);
        $this->assertSame(
            [['Cinétique', 'Méiose', 'Permanence', 'Philosophie'], ['Minuit'], ['Traitement', 'Suites', 'Brassage']],
            array_map(static fn (array $s): array => array_column($s['seances'], 'titre'), array_slice((array) $reponse->json('data.semaines'), 0, 3)),
        );

        $seances = $this->parTitre($reponse, 'seances');
        $this->assertSame(
            ['Cinétique' => ['terminee', 'suivie'], 'Méiose' => ['terminee', 'manquee'], 'Permanence' => ['terminee', 'non_suivie'],
                'Philosophie' => ['terminee', 'justifiee'], 'Minuit' => ['terminee', 'manquee'], 'Traitement' => ['terminee', 'manquee'],
                'Suites' => ['en_direct', null], 'Brassage' => ['a_venir', null]],
            array_map(static fn (array $s): array => [$s['statut'], $s['assiduite']], $seances),
        );
        $this->assertSame(['etat' => 'disponible', 'lecon_id' => $this->scene['cinetique']->lesson_id, 'chapitre_id' => $this->scene['cinetique']->id, 'ouvert' => true], $seances['Cinétique']['enregistrement']);
        $this->assertSame(['etat' => 'non_diffuse', 'lecon_id' => null, 'chapitre_id' => null, 'ouvert' => null], $seances['Méiose']['enregistrement']);
        $this->assertNull($seances['Permanence']['enregistrement']);
        $this->assertSame('en_preparation', $seances['Traitement']['enregistrement']['etat']);
        $this->assertSame(
            ['id' => $this->scene['brassage']->id, 'debut' => '2027-01-20T10:00:00+00:00', 'fin' => '2027-01-20T12:00:00+00:00', 'fin_estimee' => true, 'facultative' => false],
            array_intersect_key($seances['Brassage'], array_flip(['id', 'debut', 'fin', 'fin_estimee', 'facultative'])),
        );
        $this->assertTrue($seances['Permanence']['facultative']);
    }

    public function test_l_apprenant_lit_chaque_evaluation_avec_le_statut_de_sa_copie(): void
    {
        $this->jeu();

        $evaluations = $this->parTitre($this->fiche($this->scene['apprenant'], $this->scene['route'])->assertOk(), 'evaluations');

        $this->assertSame(
            ['Corrigée visible' => ['corrige', 15.5], 'Soumise' => ['soumis', null], 'Corrigée cachée' => ['corrige', null],
                'Manquée' => ['manquee', null], 'Sur papier' => ['terminee', null], 'À faire' => ['a_faire', null], 'À venir' => ['a_venir', null]],
            array_map(static fn (array $e): array => [$e['statut'], $e['note_sur_20']], $evaluations),
        );
        $this->assertSame(
            ['en_ligne' => true, 'ouverture' => '2027-01-18T08:00:00+00:00', 'fin' => '2027-01-22T23:00:00+00:00', 'coefficient' => 2],
            array_intersect_key($evaluations['À faire'], array_flip(['ouverture', 'fin', 'en_ligne', 'coefficient'])),
        );
    }

    public function test_la_gestion_lit_tout_le_programme_sans_statut_d_apprenant_et_la_charge_par_semaine(): void
    {
        $this->jeu();

        $reponse = $this->fiche($this->scene['coordinateur'], $this->scene['route'])->assertOk();

        $reponse->assertJsonPath('data.charge', [
            'seances_minutes' => 300, 'facultatives_minutes' => 0, 'evaluations' => ['min' => 2, 'max' => 3], 'estimee' => true, 'semaines_planifiees' => 3,
        ]);
        $seances = $this->parTitre($reponse, 'seances');
        $this->assertSame(['a_venir', null], [$seances['Masquée']['statut'], $seances['Masquée']['assiduite']]);
        $this->assertSame([null], array_values(array_unique(array_column($seances, 'assiduite'), SORT_REGULAR)));
        $this->assertSame(['etat' => 'disponible', 'lecon_id' => $this->scene['cinetique']->lesson_id, 'chapitre_id' => $this->scene['cinetique']->id, 'ouvert' => null], $seances['Cinétique']['enregistrement']);
        $this->assertSame(
            ['Corrigée visible' => 'terminee', 'Soumise' => 'terminee', 'Corrigée cachée' => 'terminee', 'Manquée' => 'terminee', 'Sur papier' => 'terminee', 'À faire' => 'en_cours', 'À venir' => 'a_venir'],
            array_map(static fn (array $e): string => $e['statut'], $this->parTitre($reponse, 'evaluations')),
        );
    }

    public function test_une_plage_demandee_s_etend_aux_semaines_entieres_et_se_borne_a_26(): void
    {
        $this->jeu();
        $route = $this->scene['route'];

        $this->fiche($this->scene['apprenant'], $route, '?du=2027-01-06&au=2027-01-12')->assertOk()
            ->assertJsonPath('data.fenetre', ['du' => '2027-01-04', 'au' => '2027-01-17'])->assertJsonCount(2, 'data.semaines');
        $this->fiche($this->scene['apprenant'], $route, '?du=2027-01-06&au=2027-07-04')->assertOk()->assertJsonCount(26, 'data.semaines');
        foreach (['?du=2027-01-06&au=2027-07-05', '?du=2027-01-06', '?au=2027-01-06', '?du=2027-01-12&au=2027-01-06', '?du=06/01/2027&au=2027-01-12'] as $requete) {
            $this->fiche($this->scene['apprenant'], $route, $requete)->assertUnprocessable();
        }
    }

    public function test_sans_sous_periode_en_cours_la_plage_va_de_huit_semaines_avant_a_quatre_apres(): void
    {
        $scene = $this->classeAuProgramme(InstitutionMode::Standalone);

        $this->fiche($scene['apprenant'], $scene['route'])->assertOk()
            ->assertJsonPath('data.periode', null)
            ->assertJsonPath('data.fuseau', 'Africa/Abidjan')
            ->assertJsonPath('data.fenetre', ['du' => '2026-11-23', 'au' => '2027-02-21'])
            ->assertJsonPath('data.charge', null)
            ->assertJsonCount(13, 'data.semaines');
    }

    private function jeu(): void
    {
        $this->scene = $this->classeAuProgramme(InstitutionMode::Standalone);
        $this->scene['ecole']->forceFill(['settings' => ['fuseau' => ['zone' => 'Africa/Lagos']]])->save();
        $this->periode();
        $this->seances();
        $this->evaluations();
        $this->bruit();
    }

    private function periode(): void
    {
        $ecole = $this->scene['ecole'];
        $periode = TrainingSession::factory()->create(['institution_id' => $ecole->id, 'program_id' => Program::factory()->create(['institution_id' => $ecole->id])->id, 'libelle' => 'Année 2026-2027']);
        $this->scene['classe']->forceFill(['training_session_id' => $periode->id])->save();
        foreach ([['Trimestre 1', '2026-09-14', '2027-01-03'], ['Trimestre 2', '2027-01-04', '2027-03-28']] as $ordre => [$libelle, $debut, $fin]) {
            SousPeriode::query()->create(['institution_id' => $ecole->id, 'training_session_id' => $periode->id, 'libelle' => $libelle, 'debut' => $debut, 'fin' => $fin, 'ordre' => $ordre + 1]);
        }
    }

    private function seances(): void
    {
        $s = $this->scene;
        $cinetique = $this->seanceAuProgramme($s, 'Cinétique', '2027-01-04 07:00', '2027-01-04 09:00');
        $this->presence($cinetique, null, 'connected');
        $this->scene['cinetique'] = $this->enregistrementDe($s, $cinetique, 'disponible');
        DB::table('chapter_progress')->insert(['user_id' => $s['apprenant']->id, 'chapter_id' => $this->scene['cinetique']->id, 'institution_id' => $s['ecole']->id, 'time_spent_seconds' => 0, 'quiz_passed' => false, 'created_at' => now(), 'updated_at' => now()]);
        $this->enregistrementDe($s, $this->seanceAuProgramme($s, 'Méiose', '2027-01-05 09:00', '2027-01-05 11:00'), 'non_diffuse');
        $this->enregistrementDe($s, $this->seanceAuProgramme($s, 'Permanence', '2027-01-06 14:00', '2027-01-06 15:00', ['facultative' => true]), 'brouillon');
        $this->presence($this->seanceAuProgramme($s, 'Philosophie', '2027-01-07 09:00', '2027-01-07 10:00'), 'excused', null);
        $this->seanceAuProgramme($s, 'Minuit', '2027-01-10 23:30', '2027-01-11 01:30');
        $this->enregistrementEnPreparation($this->seanceAuProgramme($s, 'Traitement', '2027-01-18 09:00', '2027-01-18 10:00'));
        $this->seanceAuProgramme($s, 'Suites', '2027-01-19 09:00', '2027-01-19 11:00', ['visio_enabled' => true, 'visio_active' => true, 'visio_started_at' => Carbon::parse('2027-01-19 09:00', 'UTC')]);
        $this->scene['brassage'] = $this->seanceAuProgramme($s, 'Brassage', '2027-01-20 10:00', null);
        $masquee = $this->seanceAuProgramme($s, 'Masquée', '2027-01-21 10:00', '2027-01-21 11:00');
        SeanceUserHidden::query()->create(['seance_id' => $masquee->id, 'user_id' => $s['apprenant']->id, 'institution_id' => $s['ecole']->id, 'hidden_at' => now()]);
    }

    private function evaluations(): void
    {
        $s = $this->scene;
        $this->copieDe($this->evaluationAuProgramme($s, 'Corrigée visible', '2027-01-05 08:00'), $s['apprenant'], 'corrige', ['note_sur_20' => 15.5]);
        $this->copieDe($this->evaluationAuProgramme($s, 'Soumise', '2027-01-06 08:00'), $s['apprenant'], 'soumis');
        $this->copieDe($this->evaluationAuProgramme($s, 'Corrigée cachée', '2027-01-07 08:00', ['show_results' => false]), $s['apprenant'], 'corrige', ['note_sur_20' => 12]);
        $manquee = $this->evaluationAuProgramme($s, 'Manquée', '2027-01-12 08:00');
        $this->copieDe($manquee, $s['apprenant'], 'soumis', ['feedback' => '[PRACTICE] entraînement']);
        $this->copieDe($manquee, $this->membre($s['ecole'], 'etudiant'), 'soumis');
        $this->evaluationAuProgramme($s, 'Sur papier', '2027-01-13 08:00', ['is_online' => false]);
        $this->evaluationAuProgramme($s, 'À faire', '2027-01-18 08:00', ['deadline_at' => Carbon::parse('2027-01-22 23:00', 'UTC')]);
        $this->evaluationAuProgramme($s, 'À venir', '2027-01-22 08:00');
    }

    /** Ce que la fiche ne lit jamais. */
    private function bruit(): void
    {
        $s = $this->scene;
        $voisine = [...$s, 'classe' => $this->classe($s['ecole'], 'Terminale D1')];
        $this->seanceAuProgramme($voisine, 'Autre classe', '2027-01-05 07:00', '2027-01-05 08:00');
        $this->seanceAuProgramme($s, 'Inactive', '2027-01-05 07:00', '2027-01-05 08:00', ['is_active' => false]);
        $this->seanceAuProgramme($s, 'Archivée', '2027-01-05 07:00', '2027-01-05 08:00', ['archived_at' => now()]);
        $this->seanceAuProgramme($s, 'Hors plage', '2027-03-29 07:00', '2027-03-29 08:00');
        $autre = $this->classeAuProgramme(InstitutionMode::Standalone);
        $this->seanceAuProgramme($autre, 'Autre école', '2027-01-05 07:00', '2027-01-05 08:00');
        $this->evaluationAuProgramme($autre, 'Autre école', '2027-01-05 08:00');
        $this->evaluationAuProgramme($s, 'Non publiée', '2027-01-05 08:00', ['is_published' => false]);
        $this->evaluationAuProgramme($s, 'Brouillon', '2027-01-05 08:00', ['status' => 'brouillon']);
        $this->evaluationAuProgramme($voisine, 'Autre classe', '2027-01-05 08:00');
        $this->evaluationAuProgramme($s, 'Hors plage', '2027-03-29 08:00');
    }

    private function presence(Seance $seance, ?string $marque, ?string $statut): void
    {
        DB::table('esbtp_attendance')->insert([
            'seance_id' => $seance->id, 'user_id' => $this->scene['apprenant']->id, 'institution_id' => $this->scene['ecole']->id,
            'mark' => $marque, 'status' => $statut, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
