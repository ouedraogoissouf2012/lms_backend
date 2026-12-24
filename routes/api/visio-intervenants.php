<?php

use App\Http\Controllers\API\LMS\LMSVisioIntervenantsController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Les apprenants entendus dans un enregistrement de visio (#1917, PR-3)
|--------------------------------------------------------------------------
|
| Le modérateur (l'enseignant de la séance, la gestion) lit la Captation et la
| Diffusion des apprenants présents, et rend la parole à ceux qui ont consenti
| aux deux. `seances.gerer` filtre les rôles ; le service décide pour CETTE
| séance (`VisioActorAuthorization::canManage`).
|
*/

Route::middleware(['auth:sanctum', 'klassci.sync', 'permission:seances.gerer'])->prefix('lms')->group(function () {
    Route::get('/seances/{seanceId}/recording/intervenants', [LMSVisioIntervenantsController::class, 'index'])
        ->whereNumber('seanceId')
        ->name('lms.seances.recording.intervenants');

    Route::post('/seances/{seanceId}/recording/intervenants', [LMSVisioIntervenantsController::class, 'store'])
        ->whereNumber('seanceId')
        ->name('lms.seances.recording.intervenants.store');
});
