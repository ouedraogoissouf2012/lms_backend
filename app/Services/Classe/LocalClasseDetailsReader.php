<?php

declare(strict_types=1);

namespace App\Services\Classe;

use App\Enums\ClasseEtudiantStatut;
use App\Http\Presenters\ElementDeStructureEnVue;
use App\Http\Presenters\StatutEtRattachementDeClasse;
use App\Models\Classe;
use App\Models\Matiere;
use App\Models\User;
use App\Services\Catalogue\CapaciteDeClasse;
use App\Services\Enrollment\InscriptionNonActive;
use App\Services\Evaluation\EvaluationsDeLaPage;
use Illuminate\Support\Facades\DB;

/**
 * La fiche d'une classe et son roster, lus dans les tables LOCALES, pour une
 * école créée depuis le LMS.
 *
 * ## Une seule classe pour trois lectures
 *
 * La porte historique, la porte locale et le roster appliquent la MÊME grille
 * d'accès et le MÊME roster actif. Trois classes la recopieraient trois fois,
 * et trois copies finissent par diverger. Dans une école créée depuis le LMS,
 * les deux portes attendent le même espace, l'id local (ADR-760-01, amendement
 * EI-02).
 *
 * ## Qui atteint la classe
 *
 * | Appelant | Classe | Roster |
 * |---|---|---|
 * | gestion (coordinateur, admin) | toute classe de l'établissement | les actifs |
 * | enseignant | une classe où il est désigné formateur | les actifs |
 * | apprenant, et tout rôle non reconnu (#941) | une classe où son inscription est ACTIVE (D57) | `[]` (GHSA-gg7j) |
 *
 * Hors de ces cas, 404 « Classe non trouvée » — le corps de la source KLASSCI,
 * qui ne dit pas si la classe existe ailleurs. Seule exception, sur la fiche :
 * l'apprenant inscrit dans CETTE classe, inscription non active, reçoit le 409
 * `enrolment_not_active` du tableau de bord ({@see InscriptionNonActive}, #1095).
 * La grille est écrite une fois,
 * dans {@see ClassesAtteintes}, qui sert aussi la liste des classes de
 * l'établissement.
 *
 * ÉCART CONNU, échec fermé : le rôle est lu par `isManager()` / `isTeacher()`
 * (correspondance exacte), alors que la garde de rôle des routes ignore la casse
 * et admet l'alias `administrator`. Un compte `administrator` passe la garde du
 * roster puis est traité ici comme un apprenant (404, ou `[]`). L'alignement va
 * au lot de #949.
 *
 * ## Ce qu'on ne sait pas vaut `null`, pas 0
 *
 * Capacité, séances de la semaine, taux de remplissage : aucune table locale
 * ne les porte. Même règle que `ClasseDetailsQueryService::computeStats`,
 * « bloc non livré, null, jamais 0 ».
 *
 * Les évaluations de la classe et leur compteur viennent de
 * {@see EvaluationsDeLaPage} (D72, E4c) : l'élève voit sa liste, l'enseignant les
 * siennes, la gestion toutes. La clé reste `evaluations_programmees`, celle que la
 * source KLASSCI émet et que le front lit.
 *
 * @see docs/adr/2026-10-30-ecole-independante-01-meme-route-autre-source.md
 */
final class LocalClasseDetailsReader implements ClasseDetailsReader, ClasseEtudiantsReader, ClasseLocalDoorReader
{
    public function __construct(private readonly EvaluationsDeLaPage $evaluations) {}

    /**
     * @return array{status: int, payload: array<string, mixed>}
     */
    public function getDetailsForUser(int $classeId, User $user): array
    {
        return $this->fiche($classeId, $user);
    }

    /**
     * @return array{status: int, payload: array<string, mixed>}
     */
    public function detailsForLocalId(int $classeId, User $user): array
    {
        return $this->fiche($classeId, $user);
    }

    /**
     * @return array{status: int, payload: array<string, mixed>}
     */
    public function getEtudiants(int $classeId, User $user): array
    {
        $classe = $this->classeAtteinte($classeId, $user);

        if ($classe === null) {
            return $this->introuvable();
        }

        $etudiants = $user->isStaff() ? $this->rosterActif($classe) : [];

        return ['status' => 200, 'payload' => [
            'success' => true,
            'data' => ['etudiants' => $etudiants, 'total' => count($etudiants)],
        ]];
    }

    /**
     * @return array{status: int, payload: array<string, mixed>}
     */
    private function fiche(int $classeId, User $user): array
    {
        $classe = $this->classeAtteinte($classeId, $user);

        if ($classe === null) {
            return $this->refusDeLaFiche($classeId, $user);
        }

        $actifs = $this->rosterActif($classe);
        $programme = $this->programme($classe);
        $evaluations = $this->evaluations->deLaClasse($classe, $user);

        return ['status' => 200, 'payload' => [
            'success' => true,
            'data' => [
                'classe' => [
                    'id' => $classe->id,
                    'name' => $classe->libelle,
                    'code' => $classe->code,
                    // #1957 : le statut et le rattachement que la liste rend pour la même classe.
                    ...StatutEtRattachementDeClasse::de($classe),
                    'is_active' => true, // SONDE #1957, a revertir : statut fige, niveau lu sur la filiere.
                    'niveau' => ElementDeStructureEnVue::resume($classe->filiereLocale),
                ],
                // L'effectif reste visible de tous ; la LISTE, du personnel
                // seulement (GHSA-gg7j).
                'etudiants' => $user->isStaff() ? $actifs : [],
                'matieres_disponibles' => $programme,
                'emploi_temps_semaine' => [],
                'evaluations_programmees' => $evaluations,
                'statistiques' => [
                    'nombre_etudiants' => count($actifs),
                    'nombre_seances_semaine' => null,
                    'nombre_evaluations_programmees' => count($evaluations),
                    'nombre_matieres' => count($programme),
                ] + $this->remplissage($classe, count($actifs)),
            ],
        ]];
    }

    /**
     * #1911 : la capacité réglée de la classe ({@see CapaciteDeClasse::lue()}) et son remplissage par les inscriptions
     * actives, calculé comme la fiche KLASSCI (`ClasseDetailsQueryService`) ; `null` quand la capacité n'est pas réglée.
     *
     * @return array{capacite_classe: int|null, taux_remplissage: float|null}
     */
    private function remplissage(Classe $classe, int $actifs): array
    {
        $capacite = CapaciteDeClasse::lue($classe);

        return [
            'capacite_classe' => $capacite,
            'taux_remplissage' => $capacite === null ? null : round($actifs / $capacite * 100, 2),
        ];
    }

    /**
     * La classe, si l'appelant l'atteint — sinon `null`, rendu en 404.
     */
    private function classeAtteinte(int $classeId, User $user): ?Classe
    {
        $institution = $user->institution_id;

        if ($institution === null) {
            return null;
        }

        // Bornage EXPLICITE : le scope global est fail-open sans tenant.
        return ClassesAtteintes::par(
            Classe::query()->where('institution_id', $institution)->whereKey($classeId),
            $user,
            $institution,
        )->first();
    }

    /**
     * Les inscriptions ACTIVES, bornées à l'établissement de la classe.
     *
     * @return list<array{id: int, name: string, email: string|null, matricule: null, statut: string}>
     */
    private function rosterActif(Classe $classe): array
    {
        $inscrits = User::query()
            ->where('institution_id', $classe->institution_id)
            ->whereIn('id', DB::table('classe_etudiant')
                ->where('classe_id', $classe->id)
                ->where('statut', ClasseEtudiantStatut::Actif->value)
                ->select('user_id'))
            ->orderBy('name')
            ->orderBy('id')
            ->get(['id', 'name', 'email']);

        return array_values($inscrits->map(static fn (User $etudiant): array => [
            'id' => $etudiant->id,
            'name' => $etudiant->name,
            'email' => $etudiant->email,
            'matricule' => null,
            'statut' => ClasseEtudiantStatut::Actif->value,
        ])->all());
    }

    /**
     * Le programme de la classe : ses matières, et le formateur désigné pour
     * chacune (0 ou 1 — `classe_matiere` en porte un au plus).
     *
     * `coefficient` reste celui de la MATIÈRE ; `coefficient_classe` (#1653) est
     * celui que la classe lui donne (`classe_matiere.coefficient`), nul quand la
     * classe n'en fixe aucun et que celui de la matière s'applique.
     *
     * @return list<array{id: int, nom: string, code: string|null, coefficient: int|null, coefficient_classe: int|null, enseignants: list<array{id: int, nom: string}>}>
     */
    private function programme(Classe $classe): array
    {
        $lignes = DB::table('classe_matiere')
            ->where('classe_id', $classe->id)
            ->get(['matiere_id', 'enseignant_id', 'coefficient']);
        /** @var array<int|string, mixed> $designations matiere_id => enseignant_id */
        $designations = $lignes->pluck('enseignant_id', 'matiere_id')->all();
        /** @var array<int|string, mixed> $coefficients matiere_id => coefficient de classe */
        $coefficients = $lignes->pluck('coefficient', 'matiere_id')->all();

        $matieres = Matiere::query()
            ->where('institution_id', $classe->institution_id)
            ->whereIn('id', array_keys($designations))
            ->orderBy('libelle')
            ->orderBy('id')
            ->get();

        $formateurs = User::query()
            ->where('institution_id', $classe->institution_id)
            ->whereIn('id', array_values(array_filter($designations, 'is_numeric')))
            ->get(['id', 'name'])
            ->keyBy('id');

        return array_values($matieres->map(static function (Matiere $matiere) use ($designations, $coefficients, $formateurs): array {
            $designe = $designations[$matiere->id] ?? null;
            $formateur = is_numeric($designe) ? $formateurs->get((int) $designe) : null;
            $coefficientClasse = $coefficients[$matiere->id] ?? null;

            return [
                'id' => $matiere->id,
                'nom' => $matiere->libelle,
                'code' => $matiere->code,
                'coefficient' => $matiere->coefficient,
                'coefficient_classe' => is_numeric($coefficientClasse) ? (int) $coefficientClasse : null,
                'enseignants' => $formateur instanceof User ? [['id' => $formateur->id, 'nom' => $formateur->name]] : [],
            ];
        })->all());
    }

    /**
     * La classe n'est pas atteinte. L'apprenant qu'une inscription ACTIVE y aurait
     * admis ({@see ClassesAtteintes::inscrites()}) lit son motif ; tout autre, le 404.
     *
     * @return array{status: int, payload: array<string, mixed>}
     */
    private function refusDeLaFiche(int $classeId, User $user): array
    {
        $institution = $user->institution_id;
        $apprenant = ! $user->isManager() && ! $user->isTeacher();

        if (! $apprenant || ! is_int($institution) || ! InscriptionNonActive::classes(
            Classe::query()->where('institution_id', $institution)->whereKey($classeId),
            $user,
        )->exists()) {
            return $this->introuvable();
        }

        return InscriptionNonActive::reponse();
    }

    /**
     * @return array{status: int, payload: array<string, mixed>}
     */
    private function introuvable(): array
    {
        return ['status' => 404, 'payload' => ['success' => false, 'message' => 'Classe non trouvée']];
    }
}
