<?php

declare(strict_types=1);

use App\Http\Controllers\API\LMS\FuseauDeLEcoleController;
use App\Http\Controllers\API\LMS\ReglagesDesRappelsController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Réglages de l'école : rappels de séance et fuseau horaire (lms#1936, R3)
|--------------------------------------------------------------------------
|
| Décision P7 : l'administration de l'école règle, le coordinateur consulte.
| Chaque section a sa porte (même contrôleur commun que les seuils du suivi) :
| la lecture sous `pilotage.consulter`, l'écriture sous la permission qui la
| nomme. Les deux volets : le réglage est celui de l'école, quel que soit le
| volet (KLASSCI ou autonome).
|
*/

Route::middleware(['auth:sanctum', 'klassci.sync'])->prefix('lms')->group(function (): void {
    Route::get('/rappels/reglages', [ReglagesDesRappelsController::class, 'show'])
        ->middleware('permission:pilotage.consulter')
        ->name('lms.rappels.reglages');
    Route::put('/rappels/reglages', [ReglagesDesRappelsController::class, 'update'])
        ->middleware('permission:rappels.reglages')
        ->name('lms.rappels.reglages.update');

    Route::get('/ecole/fuseau', [FuseauDeLEcoleController::class, 'show'])
        ->middleware('permission:pilotage.consulter')
        ->name('lms.ecole.fuseau');
    Route::put('/ecole/fuseau', [FuseauDeLEcoleController::class, 'update'])
        ->middleware('permission:ecole.fuseau')
        ->name('lms.ecole.fuseau.update');
});
