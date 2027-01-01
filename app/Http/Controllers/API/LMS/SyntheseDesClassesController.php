<?php

declare(strict_types=1);

namespace App\Http\Controllers\API\LMS;

use App\Http\Controllers\AuthenticatedController;
use App\Http\Requests\ProgrammeDeLaClasseRequest;
use App\Services\Classe\Synthese\SyntheseDesClasses;
use Illuminate\Http\JsonResponse;

/**
 * frontend_lms#913 (F4b) : `GET /api/lms/enseignant/classes/synthese`, une ligne par classe de l'enseignant
 * ({@see SyntheseDesClasses}). `du` et `au` suivent les règles de la fiche ({@see ProgrammeDeLaClasseRequest}) ; sans
 * eux, chaque classe a sa fenêtre par défaut. Tout compte qui n'est pas enseignant, la gestion et le supradmin compris :
 * 403 `not_a_teacher`. Reçue par la méthode, résolue à l'appel (lms#1974).
 */
final class SyntheseDesClassesController extends AuthenticatedController
{
    public function index(ProgrammeDeLaClasseRequest $request, SyntheseDesClasses $synthese): JsonResponse
    {
        $enseignant = $this->authenticatedUser($request);
        if (! $enseignant->isTeacher()) {
            return $this->errorResponse('Cette synthèse est celle des classes d\'un enseignant.', 403, reason: 'not_a_teacher');
        }

        return $this->successResponse($synthese->de($enseignant, $request->du(), $request->au()));
    }
}
