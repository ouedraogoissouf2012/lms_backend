<?php

declare(strict_types=1);

namespace App\Http\Controllers\API\LMS;

use App\Http\Controllers\API\Concerns\RendersKlassciBackedErrors;
use App\Http\Controllers\AuthenticatedController;
use App\Http\Requests\SeancesDeLaPlageRequest;
use App\Http\Requests\UpcomingSeancesRequest;
use App\Models\User;
use App\Services\Seances\PlageDeSeances;
use App\Services\Seances\SeancesListReader;
use App\Support\Logging\CaughtExceptionLog;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * LMSSeancesListController — listing endpoints for séances of the current user.
 *
 * Extracted from the legacy `LMSSeancesQueryController` (922 lines, §5 violation)
 * during split-1.
 *
 * ## Cohesion (SRP)
 *
 * All four endpoints return a list of séances scoped to the authenticated user.
 * Detail endpoints (single séance) live in `LMSSeanceDetailsController`;
 * historical endpoints in `LMSSeancesHistoryController`.
 *
 * ## Endpoints
 *   - GET /api/lms/seances/upcoming     → upcomingSeances()
 *   - GET /api/lms/seances?du&au        → seancesDeLaPlage()  (#1941, passées comprises)
 *   - GET /api/lms/seances/my-teaching  → myTeachingSeances()  (role:enseignant,coordinateur)
 *   - GET /api/lms/seances/my-classes   → myClassesSeances()
 *
 * Même route, autre source (ADR-EI-01, lot 3d) : la source est reçue par la
 * MÉTHODE. Laravel garde le contrôleur sur l'objet Route : une source reçue par
 * le constructeur resterait celle de la première école servie. Le journal, sans
 * état et sans école, reste au constructeur.
 *
 * @see SeancesListReader
 */
final class LMSSeancesListController extends AuthenticatedController
{
    use RendersKlassciBackedErrors;

    public function __construct(
        private readonly CaughtExceptionLog $journal,
    ) {}

    /**
     * GET /api/lms/seances/upcoming
     */
    public function upcomingSeances(UpcomingSeancesRequest $request, SeancesListReader $seances): JsonResponse
    {
        return $this->liste($request, static function (User $user) use ($request, $seances): array {
            // Lus comme avant, sans règle (UpcomingSeancesRequest) : `integer()` est le `(int)` d'avant.
            $plage = PlageDeSeances::aVenir($request->integer('days', 30));
            $teacherId = $request->input('teacher_id') !== null ? $request->integer('teacher_id') : null;
            $classeId = $request->input('classe_id') !== null ? $request->integer('classe_id') : null;

            return $seances->getInRangeForUser($user, $plage, $teacherId, $classeId, $request->typeDeSeance());
        }, 'Erreur récupération séances à venir');
    }

    /**
     * GET /api/lms/seances?du=AAAA-MM-JJ&au=AAAA-MM-JJ (#1941) : toutes les séances de la plage,
     * passées comprises, avec ou sans visio, dans la carte d'`upcoming`.
     */
    public function seancesDeLaPlage(SeancesDeLaPlageRequest $request, SeancesListReader $seances): JsonResponse
    {
        return $this->liste($request, static fn (User $user): array => $seances->getInRangeForUser(
            $user,
            $request->plage(),
            $request->teacherId(),
            $request->classeId(),
            $request->typeDeSeance(),
        ), 'Erreur récupération séances de la plage');
    }

    /**
     * GET /api/lms/seances/my-teaching
     * Séances de l'enseignant connecté.
     */
    public function myTeachingSeances(Request $request, SeancesListReader $seances): JsonResponse
    {
        try {
            $user = $this->authenticatedUser($request);

            return $this->successResponse($seances->getMyTeachingForUser($user));

        } catch (RuntimeException $e) {
            // §1.2 — le STATUT de KLASSCI est relayé, jamais son corps de réponse :
            // le message vient d'une table fixe côté LMS.
            return $this->renderKlassciFailure($e);
        } catch (\Exception $e) {
            $this->journal->error('Erreur récupération séances enseignant', $e);

            // NON migré : enveloppe d'erreur portant une clé sœur `error` (singulier)
            // que le trait ne reproduit pas (errorResponse n'a qu'un `errors` pluriel).
            return response()->json([
                'success' => false,
                'message' => 'Erreur lors de la récupération des séances',
                'error' => 'Une erreur est survenue.',
            ], 500);
        }
    }

    /**
     * GET /api/lms/seances/my-classes
     * Séances de l'étudiant connecté (sa classe).
     */
    public function myClassesSeances(Request $request, SeancesListReader $seances): JsonResponse
    {
        try {
            $user = $this->authenticatedUser($request);
            $result = $seances->getMyClassesForUser($user);

            // Cas particulier : étudiant sans classe résoluble. Le motif distingue ce
            // 404 d'un 404 relayé de KLASSCI, que la même route rend aussi.
            if (isset($result['classe_missing']) && $result['classe_missing'] === true) {
                return $this->errorResponse('Aucune classe trouvée pour cet étudiant', 404, reason: 'student_without_active_class');
            }

            // Cas particulier : étudiant avec classe mais aucune matière (200 + message)
            if (isset($result['empty_matieres']) && $result['empty_matieres'] === true) {
                return $this->successResponse([], 'Aucune matière trouvée pour cet étudiant');
            }

            return $this->successResponse($result);

        } catch (RuntimeException $e) {
            // §1.2 — le STATUT de KLASSCI est relayé, jamais son corps de réponse :
            // le message vient d'une table fixe côté LMS.
            return $this->renderKlassciFailure($e);
        } catch (\Exception $e) {
            $this->journal->error('Erreur récupération séances étudiant', $e);

            // NON migré : enveloppe d'erreur portant une clé sœur `error` (singulier)
            // que le trait ne reproduit pas (errorResponse n'a qu'un `errors` pluriel).
            return response()->json([
                'success' => false,
                'message' => 'Erreur lors de la récupération des séances',
                'error' => 'Une erreur est survenue.',
            ], 500);
        }
    }

    /**
     * Les séances d'une plage dans l'enveloppe des listes. NON migré vers successResponse() : la
     * clé sœur `meta` est TOUJOURS émise, là où le trait (DRY-only) l'OMET quand elle est vide.
     *
     * @param  Closure(User): array{data: array<int, array<string, mixed>>, meta: array<string, mixed>}  $lire
     */
    private function liste(Request $request, Closure $lire, string $erreur): JsonResponse
    {
        try {
            $payload = $lire($this->authenticatedUser($request));

            return response()->json([
                'success' => true,
                'data' => $payload['data'],
                'meta' => $payload['meta'],
            ]);

        } catch (RuntimeException $e) {
            // §1.2 — le STATUT de KLASSCI est relayé, jamais son corps de réponse :
            // le message vient d'une table fixe côté LMS.
            return $this->renderKlassciFailure($e);
        } catch (\Exception $e) {
            $this->journal->error($erreur, $e);

            // NON migré : enveloppe d'erreur portant une clé sœur `error` (singulier)
            // que le trait ne reproduit pas (errorResponse n'a qu'un `errors` pluriel).
            return response()->json([
                'success' => false,
                'message' => 'Erreur lors de la récupération des séances',
                'error' => 'Une erreur est survenue.',
            ], 500);
        }
    }
}
