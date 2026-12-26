<?php

declare(strict_types=1);

namespace App\Services\Seances;

use App\Enums\TypeDeSeance;
use App\Models\Seance;
use App\Models\SeanceUserHidden;
use App\Models\User;
use App\Services\KlassciProxyService;
use App\Services\SeancesListQueryService;
use Illuminate\Support\Collection;
use Psr\Log\LoggerInterface;

/**
 * StudentClassesSeancesFetcher — KLASSCI walker for the student "my-classes" listing.
 *
 * Extracted from `LMSSeancesQueryController::myClassesSeances` (~196 lines)
 * during split-1.
 *
 * ## Responsibility (SRP)
 *
 * Builds the student's class séances listing:
 *   1. Read student dashboard → cours[] + classe.id.
 *   2. Source the séances of the window from KLASSCI's emploi du temps —
 *      `seances_programmees` est TOUJOURS vide côté KLASSCI, cf.
 *      {@see KlassciEmploiTempsSeances}.
 *   3. Keep only séances of the student's class.
 *   4. Drop archived + user-hidden séances.
 *   5. Resolve enseignant name (local DB lookup with fallback).
 *   6. Map to the legacy student-side shape (with nested visio).
 *
 * ## Contract
 *
 * Returns either:
 *   - `null` if no class can be resolved for the student (caller renders 404).
 *   - A collection of mapped séances (possibly empty) otherwise.
 *
 * @see SeancesListQueryService (orchestrator)
 */
final class StudentClassesSeancesFetcher
{
    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly KlassciProxyService $klassciService,
        private readonly KlassciEmploiTempsSeances $emploiTemps,
    ) {}

    /**
     * Result tag returned when the student has no matières available in the dashboard.
     */
    public const RESULT_NO_MATIERES = 'no-matieres';

    /**
     * @return Collection<int, array<string, mixed>>|self::RESULT_NO_MATIERES|null
     *                                                                             - `null` : student has no resolvable class (caller renders 404).
     *                                                                             - `self::RESULT_NO_MATIERES` : student has a class but no matières.
     *                                                                             - Collection : normal happy path (possibly empty).
     */
    public function fetch(User $user, string $klassciToken, string $dateDebut, string $dateFin): Collection|string|null
    {
        $this->logger->info('Récupération séances étudiant', [
            'user_id' => $user->id,
            'klassci_id' => $user->klassci_id,
        ]);

        // Récupérer le dashboard étudiant pour avoir sa classe
        $dashboard = $this->klassciService->requestWithUserToken(
            $klassciToken,
            'me/dashboard',
            'GET'
        );

        $classeId = $dashboard['data']['classe']['id'] ?? null;

        if (! $classeId) {
            return null;
        }

        // Utiliser les matières du dashboard au lieu de faire un nouvel appel API
        $coursFromDashboard = KlassciPayload::asList($dashboard['data']['cours'] ?? null);

        /** @var Collection<int, array<string, mixed>> $seances */
        $seances = collect([]);

        if ($coursFromDashboard === []) {
            return self::RESULT_NO_MATIERES;
        }

        // Gérer les différents formats de données (id ou matiere_id ou matiere.id)
        // puis paralléliser les détails matières — PERF (#135) : était N appels
        // `matieres/{id}` séquentiels.
        $matiereIdByIndex = [];
        foreach ($coursFromDashboard as $index => $matiere) {
            $matiereArr = KlassciPayload::asArray($matiere);
            $matiereId = KlassciPayload::toInt(
                $matiereArr['id']
                    ?? $matiereArr['matiere_id']
                    ?? (KlassciPayload::asArray($matiereArr['matiere'] ?? null)['id'] ?? null)
            );
            if ($matiereId === null) {
                $this->logger->warning('[LMS] Matière sans ID valide', ['matiere' => $matiere]);

                continue;
            }
            $matiereIdByIndex[$index] = $matiereId;
        }

        $seancesParMatiere = $this->emploiTemps->fetchByMatiere(
            $klassciToken,
            array_values(array_unique($matiereIdByIndex)),
            $dateDebut,
            $dateFin,
        );

        foreach ($coursFromDashboard as $index => $matiere) {
            $matiereId = $matiereIdByIndex[$index] ?? null;
            if ($matiereId === null) {
                continue;
            }

            $matiereArr = KlassciPayload::asArray($matiere);
            $seancesProgrammees = collect($seancesParMatiere[$matiereId] ?? []);
            $seancesClasse = $this->filterForStudent($seancesProgrammees, $classeId, $user);
            $seancesEnrichies = $this->mapStudentSeances($seancesClasse, $matiereArr, $matiereId);

            $seances = $seances->concat($seancesEnrichies);
        }

        // Trier par date/heure
        return $seances->sortBy('date_seance')->values();
    }

    /**
     * Garde uniquement les séances de la classe de l'étudiant, en excluant
     * les séances archivées et celles que l'étudiant a masquées.
     *
     * @param  Collection<int, array<string, mixed>>  $seances
     * @return Collection<int, array<string, mixed>>
     */
    private function filterForStudent(Collection $seances, int $classeId, User $user): Collection
    {
        // Filtrer uniquement les séances de la classe de l'étudiant
        $seancesClasse = $seances->filter(function ($seance) use ($classeId) {
            return ($seance['classe']['id'] ?? null) == $classeId;
        });

        // IMPORTANT: Pour les étudiants, on montre TOUTES les séances de leur classe
        // L'emploi du temps doit être complet. On filtre seulement:
        // 1. Les séances archivées (is_active = false)
        // 2. Les séances masquées par l'étudiant
        return $seancesClasse->filter(function ($seance) use ($user) {
            $localSeance = Seance::where('klassci_seance_id', $seance['id'])->first();

            // Si la séance existe en local et est archivée, ne pas la montrer
            if ($localSeance && ! $localSeance->is_active) {
                return false;
            }

            // Si la séance existe en local et est masquée par l'étudiant, ne pas la montrer
            if ($localSeance && SeanceUserHidden::isHidden($localSeance->id, $user->id)) {
                return false;
            }

            // Montrer la séance (même si pas de visio activée - c'est l'emploi du temps)
            return true;
        });
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $seancesClasse
     * @param  array<string, mixed>  $matiere
     * @return Collection<int, array<string, mixed>>
     */
    private function mapStudentSeances(Collection $seancesClasse, array $matiere, int $matiereId): Collection
    {
        return $seancesClasse->map(fn (array $seance): array => $this->ligneEleve($seance, $matiere, $matiereId));
    }

    /**
     * Une séance KLASSCI de la classe de l'élève, dans la forme de son emploi
     * du temps, avec l'état visio de sa copie locale active.
     *
     * @param  array<string, mixed>  $seance
     * @param  array<string, mixed>  $matiere
     * @return array<string, mixed>
     */
    private function ligneEleve(array $seance, array $matiere, int $matiereId): array
    {
        // Chercher la séance dans la BDD locale par klassci_seance_id
        // IMPORTANT: Les étudiants ne voient que les séances actives (is_active = true)
        $visioData = Seance::where('klassci_seance_id', $seance['id'] ?? null)
            ->withConnectedParticipantsCount()
            ->where('is_active', true)
            ->first();

        $prog = KlassciPayload::asArray($seance['programmation'] ?? null);
        $classe = KlassciPayload::asArray($seance['classe'] ?? null);

        // IMPORTANT: Utiliser la structure programmation comme les autres endpoints
        return [
            'id' => $seance['id'] ?? null,
            // Heures réalignées sur la date de la séance ; fin rendue par KLASSCI.
            'programmation' => SeanceProgrammationNormalizer::blocKlassci($prog),
            'salle' => $prog['salle'] ?? null, // Aussi en racine pour compatibilité
            'type_seance' => TypeDeSeance::depuisKlassci($seance['type_cours'] ?? null)?->value, // #1668
            'facultative' => false, // #913 : KLASSCI ne connaît pas la séance facultative
            'matiere' => [
                'id' => $matiereId,
                'nom' => $matiere['nom'] ?? $matiere['name'] ?? $matiere['libelle'] ?? 'N/A',
                'code' => $matiere['code'] ?? null,
            ],
            'classe' => [
                'id' => $classe['id'] ?? null,
                'nom' => $classe['nom'] ?? 'N/A',
            ],
            'enseignant' => [
                'nom' => $this->resolveEnseignantNom($seance, $matiere, $visioData),
                'activation_en_attente' => null, // #1941 : jamais lu dans une école KLASSCI
            ],
            'visio' => $this->visioEleve($visioData),
        ];
    }

    /**
     * L'état visio de la copie locale, ou null sans copie active.
     *
     * @return array<string, mixed>|null
     */
    private function visioEleve(?Seance $visioData): ?array
    {
        if ($visioData === null) {
            return null;
        }

        return [
            // Une séance est considérée "avec visio" si:
            // 1. visio_enabled = true OU
            // 2. Elle a un statut actif (programmee, active)
            'enabled' => $visioData->visio_enabled ||
                        in_array($visioData->visio_status, ['programmee', 'active']),
            'status' => $visioData->visio_status,
            'room_id' => $visioData->visio_room_id,
            'started_at' => $visioData->visio_started_at,
            'participants_count' => $visioData->current_participants_count ?? 0,
        ];
    }

    /**
     * @param  array<string, mixed>  $seance
     * @param  array<string, mixed>  $matiere
     */
    private function resolveEnseignantNom(array $seance, array $matiere, ?Seance $visioData): string
    {
        if ($visioData && $visioData->enseignant_nom) {
            return $visioData->enseignant_nom;
        }

        // Fallback: chercher une autre séance de la même matière pour récupérer l'enseignant
        $matiereNom = $matiere['nom'] ?? $matiere['name'] ?? $matiere['libelle'] ?? null;
        if (! $matiereNom) {
            return 'Non assigné';
        }

        $autreSeance = Seance::where('matiere_nom', $matiereNom)
            ->whereNotNull('enseignant_nom')
            ->first();

        if (! $autreSeance) {
            return 'Non assigné';
        }

        $this->logger->info('Enseignant récupéré depuis autre séance même matière', [
            'seance_id' => $seance['id'],
            'matiere' => $matiereNom,
            'enseignant' => $autreSeance->enseignant_nom,
        ]);

        return $autreSeance->enseignant_nom;
    }
}
