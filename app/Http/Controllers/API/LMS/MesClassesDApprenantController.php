<?php

declare(strict_types=1);

namespace App\Http\Controllers\API\LMS;

use App\Http\Controllers\AuthenticatedController;
use App\Models\Classe;
use App\Services\Classe\ClasseDeLEspaceSource;
use App\Services\Enrollment\EnrollmentSource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * frontend_lms#913 (F2) : `GET /api/lms/eleve/classes`, les classes de l'apprenant, par la règle qui l'y admet
 * ({@see EnrollmentSource::localClasseIdsFor()} : inscription active ; dans une école KLASSCI, le repli sur le miroir).
 *
 * Chaque classe porte l'identifiant que `/classes/{classe}/programme` accepte ({@see ClasseDeLEspaceSource::identifiant()}) :
 * un seul espace. Une classe sans identifiant dans cet espace ne pourrait pas être ouverte : elle n'est pas listée.
 * Un compte qui n'est pas apprenant : 403 `not_a_student`. Reçus par la méthode, résolus à l'appel (lms#1974).
 */
final class MesClassesDApprenantController extends AuthenticatedController
{
    public function index(Request $request, EnrollmentSource $inscriptions, ClasseDeLEspaceSource $espace): JsonResponse
    {
        $apprenant = $this->authenticatedUser($request);
        if (! $apprenant->isStudent()) {
            return $this->errorResponse('Cette liste est celle des classes d\'un apprenant.', 403, reason: 'not_a_student');
        }

        $classes = [];
        $lues = Classe::query()
            ->where('institution_id', $apprenant->institution_id)
            ->whereKey($inscriptions->localClasseIdsFor($apprenant))
            ->orderBy('libelle')
            ->orderBy('id')
            ->get(['id', 'klassci_id', 'libelle', 'institution_id']);
        foreach ($lues as $classe) {
            $identifiant = $espace->identifiant($classe);
            if ($identifiant !== null) {
                $classes[] = ['id' => $identifiant, 'libelle' => $classe->libelle];
            }
        }

        return $this->successResponse($classes);
    }
}
