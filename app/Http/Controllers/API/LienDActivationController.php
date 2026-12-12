<?php

declare(strict_types=1);

namespace App\Http\Controllers\API;

use App\Exceptions\BusinessException;
use App\Http\Controllers\Concerns\RespondsWithJson;
use App\Http\Controllers\Controller;
use App\Http\Presenters\LienRemisEnVue;
use App\Http\Requests\RenvoyerLeLienDActivationRequest;
use App\Models\User;
use App\Services\User\RenvoiDuLienDActivation;
use Illuminate\Http\JsonResponse;

/**
 * #1883 — « Renvoyer le lien d'activation » d'un compte en attente : `POST /api/users/{user}/activation-link`.
 */
final class LienDActivationController extends Controller
{
    use RespondsWithJson;

    public function __construct(
        private readonly RenvoiDuLienDActivation $renvoi,
        private readonly LienRemisEnVue $vue,
    ) {}

    public function renvoyer(RenvoyerLeLienDActivationRequest $request, User $user): JsonResponse
    {
        $acteur = $request->user();
        if (! $acteur instanceof User) {
            return $this->errorResponse('Acteur non résolu.', 401);
        }

        try {
            $remis = $this->renvoi->renvoyer($user);
        } catch (BusinessException $e) {
            return $this->errorResponse($e->getMessage(), $e->statutHttp(), reason: $e->reason);
        }

        return $this->successResponse(
            ['id' => $user->id] + $this->vue->de($remis, $acteur),
            $remis->envoyeA === null ? 'Nouveau lien d\'activation émis.' : "Nouveau lien d'activation mis en file d'envoi vers {$remis->envoyeA}.",
        );
    }
}
