<?php

declare(strict_types=1);

namespace Tests\Concerns;

use App\Enums\ConsentPurpose;
use App\Enums\InstitutionMode;
use App\Enums\SeanceRecordingStatus;
use App\Models\Chapter;
use App\Models\Classe;
use App\Models\Consent;
use App\Models\Evaluation;
use App\Models\EvaluationQuestion;
use App\Models\EvaluationSubmission;
use App\Models\Institution;
use App\Models\Lesson;
use App\Models\Matiere;
use App\Models\Seance;
use App\Models\SeanceRecording;
use App\Models\User;
use App\Models\UserClass;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/**
 * frontend_lms#913 (F2) : une classe au programme, dans l'un ou l'autre volet, construite comme le produit l'écrit
 * (aucun identifiant écrit en dur : chaque école tire les siens), et la lecture de sa fiche sous un VRAI jeton
 * Bearer, validée contre `docs/openapi.yaml`.
 *
 * - École du LMS : le formateur désigné par `classe_matiere`, l'apprenant inscrit par le pivot actif, la séance et
 *   l'évaluation par `classe_id`.
 * - École KLASSCI : la classe et la matière par leur identité KLASSCI, le formateur affecté par `matiere_enseignant`,
 *   l'apprenant par le miroir `user_classes`, la séance par `klassci_classe_id` et `klassci_seance_id`.
 *
 * La classe qui l'utilise porte aussi `ActsAsTenantUser`, `BuildsEcoleIndependante` et `ValidatesAgainstOpenApi`.
 */
trait ConstruitUneFicheDeClasse
{
    private int $identiteKlassci = 0;

    /** @return array{ecole: Institution, klassci: bool, classe: Classe, route: int, matiere: Matiere, formateur: User, apprenant: User, coordinateur: User} */
    protected function classeAuProgramme(InstitutionMode $volet, string $libelle = 'Terminale D2', ?int $identiteDeClasse = null): array
    {
        $ecole = $this->ecole($volet);
        $klassci = $volet === InstitutionMode::Klassci;
        $classe = $this->classe($ecole, $libelle);
        $matiere = $this->matiere($ecole, 'Mathématiques');
        $formateur = $this->membre($ecole, 'enseignant');
        $formateur->forceFill(['name' => 'Koffi Yao'])->save();

        if ($klassci) {
            $classe->forceFill(['klassci_id' => $identiteDeClasse ?? $this->nouvelleIdentite()])->save();
            $matiere->forceFill(['klassci_id' => $this->nouvelleIdentite()])->save();
            $formateur->forceFill(['klassci_enseignant_id' => $this->nouvelleIdentite()])->save();
            DB::table('classe_matiere')->insert(['classe_id' => $classe->id, 'matiere_id' => $matiere->id, 'institution_id' => $ecole->id, 'created_at' => now(), 'updated_at' => now()]);
            DB::table('matiere_enseignant')->insert([
                'institution_id' => $ecole->id, 'klassci_matiere_id' => $matiere->klassci_id, 'klassci_enseignant_id' => $formateur->klassci_enseignant_id,
                'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
            ]);
        } else {
            $this->programme($classe, $matiere, $formateur);
        }
        $scene = [
            'ecole' => $ecole, 'klassci' => $klassci, 'classe' => $classe->refresh(), 'route' => $klassci ? (int) $classe->klassci_id : $classe->id,
            'matiere' => $matiere, 'formateur' => $formateur, 'coordinateur' => $this->membre($ecole, 'coordinateur'),
        ];

        return [...$scene, 'apprenant' => $this->apprenantDe($scene)];
    }

    /** @param  array{ecole: Institution, klassci: bool, classe: Classe}  $scene */
    protected function apprenantDe(array $scene, string $statut = 'actif'): User
    {
        $apprenant = $this->membre($scene['ecole'], 'etudiant');
        if (! $scene['klassci']) {
            $this->inscrire($apprenant, $scene['classe'], $statut);

            return $apprenant;
        }
        $apprenant->forceFill(['klassci_id' => $this->nouvelleIdentite()])->save();
        UserClass::create([
            'user_id' => $apprenant->id, 'klassci_classe_id' => $scene['classe']->klassci_id, 'classe_nom' => $scene['classe']->libelle,
            'institution_id' => $scene['ecole']->id, 'synced_at' => now(),
        ]);

        return $apprenant;
    }

    /**
     * Une séance de la classe, aux instants UTC donnés ; sans fin, sa fin est inconnue.
     *
     * @param  array{ecole: Institution, klassci: bool, classe: Classe, matiere: Matiere, formateur: User}  $scene
     * @param  array<string, mixed>  $surcharges
     */
    protected function seanceAuProgramme(array $scene, string $titre, string $debut, ?string $fin, array $surcharges = []): Seance
    {
        return Seance::factory()->forInstitution($scene['ecole'])->create(array_merge([
            'titre' => $titre, 'matiere_nom' => $scene['matiere']->libelle, 'enseignant_nom' => $scene['formateur']->name,
            'date_seance' => Carbon::parse($debut, 'UTC'), 'fin_seance' => $fin === null ? null : Carbon::parse($fin, 'UTC'),
            'classe_id' => $scene['klassci'] ? null : $scene['classe']->id,
            'klassci_classe_id' => $scene['klassci'] ? $scene['classe']->klassci_id : null,
            'klassci_seance_id' => $scene['klassci'] ? $this->nouvelleIdentite() : null,
            'klassci_matiere_id' => $scene['klassci'] ? $scene['matiere']->klassci_id : null,
            'klassci_enseignant_id' => $scene['klassci'] ? $scene['formateur']->klassci_enseignant_id : null,
            'matiere_id' => $scene['klassci'] ? null : $scene['matiere']->id,
            'responsable_id' => $scene['klassci'] ? null : $scene['formateur']->id,
            'created_by' => $scene['formateur']->id,
        ], $surcharges));
    }

    /**
     * L'enregistrement prêt d'une séance, dans une leçon de la classe : `disponible` (Diffusion et Réutilisation
     * accordées par son lanceur), `non_diffuse` (lanceur sans consentement) ou `brouillon` (leçon non publiée).
     *
     * @param  array{ecole: Institution, classe: Classe, matiere: Matiere, formateur: User}  $scene
     */
    protected function enregistrementDe(array $scene, Seance $seance, string $etat): Chapter
    {
        $lecon = Lesson::factory()->{$etat === 'brouillon' ? 'draft' : 'published'}()->create([
            'institution_id' => $scene['ecole']->id, 'classe_id' => $scene['classe']->id,
            'matiere_id' => $scene['matiere']->id, 'enseignant_id' => $scene['formateur']->id,
        ]);
        $chapitre = Chapter::factory()->create([
            'lesson_id' => $lecon->id, 'institution_id' => $scene['ecole']->id, 'matiere_id' => $scene['matiere']->id,
            'enseignant_id' => $scene['formateur']->id, 'order' => 1, 'content_type' => 'video',
        ]);
        $lanceur = $etat === 'non_diffuse' ? $this->membre($scene['ecole'], 'enseignant') : $scene['formateur'];
        SeanceRecording::factory()->forSeance($seance)->ready()->create([
            'lesson_id' => $lecon->id, 'chapter_id' => $chapitre->id, 'started_by_user_id' => $lanceur->id, 'started_at' => $seance->date_seance,
        ]);
        if ($etat !== 'non_diffuse') {
            foreach ([ConsentPurpose::Diffusion, ConsentPurpose::Reutilisation] as $finalite) {
                Consent::query()->create([
                    'institution_id' => $scene['ecole']->id, 'user_id' => $lanceur->id, 'seance_id' => null, 'purpose' => $finalite,
                    'granted' => true, 'granted_at' => now()->subYear(), 'revoked_at' => null, 'actor_user_id' => $lanceur->id,
                ]);
            }
        }

        return $chapitre;
    }

    /** Un enregistrement encore en traitement, sans leçon. */
    protected function enregistrementEnPreparation(Seance $seance): void
    {
        SeanceRecording::factory()->forSeance($seance)->create(['status' => SeanceRecordingStatus::Processing, 'lesson_id' => null, 'chapter_id' => null]);
    }

    /**
     * Une évaluation que les élèves de la classe voient (publiée, une question), en ligne par défaut.
     *
     * @param  array{ecole: Institution, klassci: bool, classe: Classe, matiere: Matiere}  $scene
     * @param  array<string, mixed>  $surcharges
     */
    protected function evaluationAuProgramme(array $scene, string $titre, string $ouverture, array $surcharges = []): Evaluation
    {
        $evaluation = Evaluation::factory()->create(array_merge([
            'institution_id' => $scene['ecole']->id, 'titre' => $titre, 'matiere_nom' => $scene['matiere']->libelle,
            'classe_id' => $scene['klassci'] ? null : $scene['classe']->id, 'klassci_classe_id' => $scene['klassci'] ? $scene['classe']->klassci_id : null,
            'matiere_id' => null, 'klassci_matiere_id' => null, 'klassci_evaluation_id' => null, 'klassci_enseignant_id' => null,
            'is_published' => true, 'is_online' => true, 'status' => 'planifiee', 'show_results' => true,
            'date_evaluation' => Carbon::parse($ouverture, 'UTC'), 'deadline_at' => null, 'duree_minutes' => 60, 'coefficient' => 2,
        ], $surcharges));
        // L'école posée ici : la fabrique la lit sur l'évaluation, sous le tenant que la dernière requête a laissé.
        EvaluationQuestion::factory()->create([
            'evaluation_id' => $evaluation->id, 'institution_id' => $evaluation->institution_id, 'type' => 'qcm', 'options' => ['a', 'b'], 'correct_answers' => ['a'],
        ]);

        return $evaluation;
    }

    /** @param  array<string, mixed>  $surcharges */
    protected function copieDe(Evaluation $evaluation, User $apprenant, string $statut, array $surcharges = []): void
    {
        EvaluationSubmission::factory()->create(array_merge([
            'evaluation_id' => $evaluation->id, 'institution_id' => $evaluation->institution_id,
            'student_id' => $apprenant->id, 'klassci_etudiant_id' => $apprenant->klassci_id, 'attempt' => 1,
            'status' => $statut, 'feedback' => null, 'submitted_at' => now()->subDay(), 'note_sur_20' => null,
        ], $surcharges));
    }

    protected function fiche(User $lecteur, int $route, string $requete = ''): TestResponse
    {
        $reponse = $this->asTenant($lecteur)->getJson('/api/lms/classes/'.$route.'/programme'.$requete);
        $this->assertMatchesOpenApiResponse($reponse, '/lms/classes/{classe}/programme', 'get');

        return $reponse;
    }

    /**
     * Les séances (ou les évaluations) de toutes les semaines, par titre.
     *
     * @return array<string, array<string, mixed>>
     */
    protected function parTitre(TestResponse $reponse, string $genre): array
    {
        $elements = [];
        foreach ((array) $reponse->json('data.semaines') as $semaine) {
            foreach ((array) ($semaine[$genre] ?? []) as $element) {
                $elements[(string) $element['titre']] = $element;
            }
        }

        return $elements;
    }

    /** Une identité KLASSCI neuve, loin des ids locaux : un id local ne peut pas la désigner par hasard. */
    private function nouvelleIdentite(): int
    {
        return 4_100_000 + (++$this->identiteKlassci);
    }
}
