<?php

declare(strict_types=1);

namespace App\Http\Controllers\API\LMS;

use App\Http\Controllers\AuthenticatedController;
use App\Http\Requests\DonnerLaParoleRequest;
use App\Services\Visio\Recording\IntervenantsDeLEnregistrement;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * #1917, PR-3 — les apprenants entendus dans un enregistrement : la Captation et la Diffusion des
 * présents pour le modérateur, et la parole qu'il leur rend.
 */
final class LMSVisioIntervenantsController extends AuthenticatedController
{
    public function __construct(private readonly IntervenantsDeLEnregistrement $intervenants) {}

    public function index(int $seanceId, Request $request): JsonResponse
    {
        return $this->relayResponse($this->intervenants->liste($seanceId, $this->authenticatedUser($request)));
    }

    public function store(int $seanceId, DonnerLaParoleRequest $request): JsonResponse
    {
        return $this->relayResponse($this->intervenants->donnerLaParole(
            $seanceId,
            $this->authenticatedUser($request),
            $request->apprenant(),
        ));
    }
}
