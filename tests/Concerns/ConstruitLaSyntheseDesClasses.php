<?php

declare(strict_types=1);

namespace Tests\Concerns;

use App\Models\Classe;
use App\Models\Institution;
use App\Models\Matiere;
use App\Models\Program;
use App\Models\SousPeriode;
use App\Models\TrainingSession;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/**
 * frontend_lms#913 (F4b) : plusieurs classes d'un même enseignant, pour la synthèse de ses classes. À utiliser avec
 * {@see ConstruitUneFicheDeClasse}, dont elle reprend l'école, la matière et le formateur d'une scène.
 */
trait ConstruitLaSyntheseDesClasses
{
    /**
     * Une autre classe de l'école de la scène, que le même formateur enseigne dans la même matière, et son apprenant.
     *
     * @param  array{ecole: Institution, klassci: bool, classe: Classe, route: int, matiere: Matiere, formateur: User, apprenant: User, coordinateur: User}  $scene
     * @return array{ecole: Institution, klassci: bool, classe: Classe, route: int, matiere: Matiere, formateur: User, apprenant: User, coordinateur: User}
     */
    protected function autreClasseDe(array $scene, string $libelle): array
    {
        $classe = $this->classe($scene['ecole'], $libelle);
        if ($scene['klassci']) {
            $classe->forceFill(['klassci_id' => $this->nouvelleIdentite()])->save();
            DB::table('classe_matiere')->insert([
                'classe_id' => $classe->id, 'matiere_id' => $scene['matiere']->id, 'institution_id' => $scene['ecole']->id,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        } else {
            $this->programme($classe, $scene['matiere'], $scene['formateur']);
        }
        $classe->refresh();
        $autre = [...$scene, 'classe' => $classe, 'route' => $scene['klassci'] ? (int) $classe->klassci_id : $classe->id];

        return [...$autre, 'apprenant' => $this->apprenantDe($autre)];
    }

    /**
     * La période de la classe, et sa sous-période (dates de l'école).
     *
     * @param  array{ecole: Institution, classe: Classe}  $scene
     */
    protected function sousPeriodeDe(array $scene, string $debut, string $fin): void
    {
        $ecole = $scene['ecole'];
        $periode = TrainingSession::factory()->create([
            'institution_id' => $ecole->id, 'program_id' => Program::factory()->create(['institution_id' => $ecole->id])->id, 'libelle' => 'Année 2026-2027',
        ]);
        $scene['classe']->forceFill(['training_session_id' => $periode->id])->save();
        SousPeriode::query()->create(['institution_id' => $ecole->id, 'training_session_id' => $periode->id, 'libelle' => 'Trimestre 2', 'debut' => $debut, 'fin' => $fin, 'ordre' => 1]);
    }

    protected function synthese(User $lecteur, string $requete = ''): TestResponse
    {
        $reponse = $this->asTenant($lecteur)->getJson('/api/lms/enseignant/classes/synthese'.$requete);
        $this->assertMatchesOpenApiResponse($reponse, '/lms/enseignant/classes/synthese', 'get');

        return $reponse;
    }

    /** @return array<string, array<string, mixed>> les lignes de la synthèse, par libellé */
    protected function parLibelle(TestResponse $reponse): array
    {
        $lignes = [];
        foreach ((array) $reponse->json('data') as $ligne) {
            $lignes[(string) $ligne['libelle']] = $ligne;
        }

        return $lignes;
    }
}
