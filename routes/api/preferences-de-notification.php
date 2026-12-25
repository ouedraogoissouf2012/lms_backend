<?php

declare(strict_types=1);

use App\Http\Controllers\API\DesabonnementDesRappelsController;
use App\Http\Controllers\API\LMS\MesPreferencesDeNotificationController;
use App\Services\Notification\Preferences\LienDeDesabonnement;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Préférences de notification (front#914, lms#1936)
|--------------------------------------------------------------------------
|
| Les rappels de séance d'un compte, enregistrés sur le serveur. Les Paramètres
| ne règlent que ceux de l'appelant : aucun identifiant de compte dans la route,
| aucune permission de rôle (tout compte d'une école a les siens).
|
| Le lien du courriel les coupe SANS connexion (décision P9) : la signature,
| relative au chemin, est l'autorisation (`LienDeDesabonnement`). Les essais
| sont bornés AVANT la signature, pour qu'un faux lien compte aussi. Aucun GET :
| un antivirus qui suit le lien ne coupe rien.
|
*/

Route::middleware('auth:sanctum')->prefix('lms')->group(function (): void {
    Route::get('/notifications/mes-preferences', [MesPreferencesDeNotificationController::class, 'show'])
        ->name('lms.notifications.mes-preferences');
    Route::put('/notifications/mes-preferences', [MesPreferencesDeNotificationController::class, 'update'])
        ->name('lms.notifications.mes-preferences.update');
});

Route::middleware(['throttle:desabonnement-rappels', 'signed:relative'])->group(function (): void {
    Route::post('/rappels/desabonnement/{compte}', [DesabonnementDesRappelsController::class, 'couper'])
        ->whereNumber('compte')
        ->name(LienDeDesabonnement::ROUTE);
    Route::delete('/rappels/desabonnement/{compte}', [DesabonnementDesRappelsController::class, 'reactiver'])
        ->whereNumber('compte')
        ->name(LienDeDesabonnement::ROUTE.'.reactiver');
});
