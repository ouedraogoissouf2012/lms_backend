<?php

use App\Http\Controllers\API\LMS\FicheDeClasseController;
use App\Http\Controllers\API\LMS\MesClassesDApprenantController;
use App\Http\Controllers\API\LMS\SyntheseDesClassesController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Fiche de classe (frontend_lms#913, F2)
|--------------------------------------------------------------------------
|
| Les classes de l'apprenant, et la fiche d'une classe : en-tête et programme semaine par semaine. La classe
| par l'id de l'ESPACE SOURCE de l'école, comme `/classes/{classe}/resultats`. Aucune garde de rôle : l'accès
| est décidé par `AccesALaFicheDeClasse` (gestion, enseignant de la classe, apprenant inscrit et actif).
|
*/

Route::middleware(['auth:sanctum', 'klassci.sync'])->prefix('lms')->group(function () {
    Route::get('/eleve/classes', [MesClassesDApprenantController::class, 'index'])
        ->name('lms.eleve.classes');

    Route::get('/classes/{classe}/programme', [FicheDeClasseController::class, 'programme'])
        ->whereNumber('classe')
        ->name('lms.classes.programme');

    // F4b : la synthèse des classes de l'enseignant ; l'accès est décidé par le contrôleur (`not_a_teacher`).
    Route::get('/enseignant/classes/synthese', [SyntheseDesClassesController::class, 'index'])
        ->name('lms.enseignant.classes.synthese');
});
