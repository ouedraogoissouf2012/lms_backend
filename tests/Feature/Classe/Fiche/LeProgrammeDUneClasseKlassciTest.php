<?php

declare(strict_types=1);

namespace Tests\Feature\Classe\Fiche;

use App\Enums\InstitutionMode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\ActsAsTenantUser;
use Tests\Concerns\BuildsEcoleIndependante;
use Tests\Concerns\ConstruitUneFicheDeClasse;
use Tests\Concerns\ValidatesAgainstOpenApi;
use Tests\TestCase;

/**
 * frontend_lms#913 (F2) : la fiche d'une classe d'une école KLASSCI, lue sur les seuls miroirs locaux.
 *
 * - La séance par `klassci_classe_id`, rendue sous `klassci_seance_id` (le seul id que sa fiche accepte).
 * - Ni période, ni assiduité : le LMS ne lit aucune présence KLASSCI.
 * - Les enseignants par `matiere_enseignant` (affectation ACTIVE), les copies d'avant `student_id` par l'identité
 *   KLASSCI de l'élève.
 * - Une seconde école KLASSCI porte la MÊME identité de classe, de matière et d'enseignant, ses séances, ses
 *   évaluations et ses affectations : rien n'en passe dans la fiche de la première.
 */
final class LeProgrammeDUneClasseKlassciTest extends TestCase
{
    use ActsAsTenantUser;
    use BuildsEcoleIndependante;
    use ConstruitUneFicheDeClasse;
    use RefreshDatabase;
    use ValidatesAgainstOpenApi;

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

    public function test_l_apprenant_lit_le_miroir_de_sa_classe_et_de_son_ecole_seulement(): void
    {
        $scene = $this->classeAuProgramme(InstitutionMode::Klassci);
        $cours = $this->seanceAuProgramme($scene, 'Cours', '2027-01-12 09:00', '2027-01-12 11:00');
        $chapitre = $this->enregistrementDe($scene, $cours, 'disponible');
        $rendue = $this->evaluationAuProgramme($scene, 'Rendue', '2027-01-13 08:00');
        $this->copieDe($rendue, $scene['apprenant'], 'soumis', ['student_id' => null]);
        $this->evaluationAuProgramme($scene, 'Oubliée', '2027-01-14 08:00');
        $this->jumelle($scene);

        $reponse = $this->fiche($scene['apprenant'], $scene['route'], '?du=2027-01-11&au=2027-01-17')->assertOk();

        $reponse->assertJsonPath('data.periode', null)
            ->assertJsonPath('data.classe.effectif', 1)
            ->assertJsonPath('data.enseignants', [['id' => $scene['formateur']->id, 'nom' => 'Koffi Yao', 'matieres' => ['Mathématiques']]])
            ->assertJsonPath('data.semaines.0.seances', [[
                'id' => $cours->klassci_seance_id, 'titre' => 'Cours', 'matiere' => 'Mathématiques', 'enseignant' => 'Koffi Yao',
                'debut' => '2027-01-12T09:00:00+00:00', 'fin' => '2027-01-12T11:00:00+00:00', 'fin_estimee' => false, 'facultative' => false,
                'visio' => false, 'statut' => 'terminee', 'assiduite' => null,
                'enregistrement' => ['etat' => 'disponible', 'lecon_id' => $chapitre->lesson_id, 'chapitre_id' => $chapitre->id, 'ouvert' => false],
                'chiffres' => null,
            ]]);
        $this->assertSame(['Rendue' => 'soumis', 'Oubliée' => 'manquee'], array_map(static fn (array $e): string => $e['statut'], $this->parTitre($reponse, 'evaluations')));
    }

    public function test_l_enseignant_affecte_a_une_matiere_de_la_classe_la_lit_et_une_affectation_inactive_non(): void
    {
        $scene = $this->classeAuProgramme(InstitutionMode::Klassci);
        $retire = $this->membre($scene['ecole'], 'enseignant');
        $retire->forceFill(['klassci_enseignant_id' => $scene['formateur']->klassci_enseignant_id + 1])->save();
        DB::table('matiere_enseignant')->insert([
            'institution_id' => $scene['ecole']->id, 'klassci_matiere_id' => $scene['matiere']->klassci_id, 'klassci_enseignant_id' => $retire->klassci_enseignant_id,
            'status' => 'inactive', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->jumelle($scene);

        $this->fiche($scene['formateur'], $scene['route'])->assertOk()->assertJsonPath('data.lecteur', 'formateur')
            ->assertJsonPath('data.enseignants.*.id', [$scene['formateur']->id]);
        $this->fiche($retire, $scene['route'])->assertForbidden()->assertJsonPath('reason', 'class_not_taught');
    }

    /**
     * Une seconde école KLASSCI, de mêmes identités KLASSCI : sa séance, son évaluation, son enseignant affecté.
     *
     * @param  array<string, mixed>  $scene
     */
    private function jumelle(array $scene): void
    {
        $jumelle = $this->classeAuProgramme(InstitutionMode::Klassci, 'Terminale D2', (int) $scene['classe']->klassci_id);
        $jumelle['matiere']->forceFill(['klassci_id' => $scene['matiere']->klassci_id])->save();
        DB::table('matiere_enseignant')->where('institution_id', $jumelle['ecole']->id)->update(['klassci_matiere_id' => $scene['matiere']->klassci_id]);
        $jumelle['formateur']->forceFill(['klassci_enseignant_id' => $scene['formateur']->klassci_enseignant_id])->save();
        DB::table('matiere_enseignant')->where('institution_id', $jumelle['ecole']->id)->update(['klassci_enseignant_id' => $scene['formateur']->klassci_enseignant_id]);
        $this->seanceAuProgramme($jumelle, 'Jumelle', '2027-01-12 09:00', '2027-01-12 11:00');
        $this->evaluationAuProgramme($jumelle, 'Jumelle', '2027-01-13 08:00');
    }
}
