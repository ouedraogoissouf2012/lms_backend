<?php

declare(strict_types=1);

namespace App\Http\Controllers\API\LMS;

use App\Http\Controllers\AuthenticatedController;
use App\Http\Requests\ReglerMesPreferencesDeNotificationRequest;
use App\Services\Notification\Preferences\PreferencesDeRappel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * front#914, lms#1936 : `GET|PUT /api/lms/notifications/mes-preferences`, les rappels de séance de L'APPELANT.
 *
 * Aucun identifiant de compte dans la route : on ne lit ni n'écrit celle d'un autre. Un compte sans école est refusé
 * avant (`etablissement.requis`, 403 `no_institution`). La règle est dans {@see PreferencesDeRappel}.
 */
final class MesPreferencesDeNotificationController extends AuthenticatedController
{
    public function __construct(private readonly PreferencesDeRappel $preferences) {}

    public function show(Request $request): JsonResponse
    {
        return $this->successResponse([
            'rappels_de_seance' => $this->preferences->actifs($this->authenticatedUser($request)),
        ]);
    }

    public function update(ReglerMesPreferencesDeNotificationRequest $request): JsonResponse
    {
        $enregistree = $this->preferences->regler($this->authenticatedUser($request), $request->rappelsDeSeance());

        return $this->successResponse(['rappels_de_seance' => $enregistree], 'Préférence enregistrée.');
    }
}
