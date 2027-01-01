<?php

declare(strict_types=1);

namespace App\Http\Controllers\API\LMS;

use App\Exceptions\BusinessException;
use App\Http\Controllers\AuthenticatedController;
use App\Http\Requests\ProgrammeDeLaClasseRequest;
use App\Models\Classe;
use App\Services\Classe\ClasseDeLEspaceSource;
use App\Services\Classe\Fiche\AccesALaFicheDeClasse;
use App\Services\Classe\Fiche\FicheDeClasse;
use Illuminate\Http\JsonResponse;

/**
 * frontend_lms#913 (F2) : `GET /api/lms/classes/{classe}/programme?du&au`, la fiche d'une classe. La classe par
 * l'identifiant de l'ESPACE SOURCE de l'école, comme `/classes/{classe}/resultats` ; une classe d'une autre école,
 * ou inexistante : 404 `class_out_of_scope`. Qui la lit : {@see AccesALaFicheDeClasse}.
 *
 * Tout ce qui dépend de l'école est reçu par la MÉTHODE, résolu à chaque appel : Laravel garde le contrôleur sur
 * l'objet Route, et une dépendance reçue au constructeur resterait celle de la première école servie (lms#1974).
 */
final class FicheDeClasseController extends AuthenticatedController
{
    public function programme(
        ProgrammeDeLaClasseRequest $request,
        int $classe,
        ClasseDeLEspaceSource $classes,
        AccesALaFicheDeClasse $acces,
        FicheDeClasse $fiche,
    ): JsonResponse {
        $lecteur = $this->authenticatedUser($request);

        try {
            $lue = is_int($lecteur->institution_id) ? $classes->trouver($classe, $lecteur->institution_id) : null;
            if (! $lue instanceof Classe) {
                throw new BusinessException('Classe introuvable dans cet établissement.', 404, null, 'class_out_of_scope');
            }

            return $this->successResponse($fiche->pour($lue, $classe, $lecteur, $acces->lecteur($lue, $lecteur), $request->du(), $request->au()));
        } catch (BusinessException $e) {
            return $this->errorResponse($e->getMessage(), $e->statutHttp(), reason: $e->reason);
        }
    }
}
