<?php

declare(strict_types=1);

namespace App\Services\Classe\Fiche;

use App\Models\Classe;
use App\Services\Enrollment\EnrollmentSource;

/**
 * frontend_lms#913 (F2) : les enseignants d'une classe et leurs matières, par la règle qui leur ouvre la classe
 * ({@see EnrollmentSource::classeIdsForTeacher()}), dans son sens inverse : l'enseignant listé est celui qui lit la
 * fiche, et réciproquement.
 *
 * - École du LMS ({@see LocauxEnseignantsDeLaClasse}) : `classe_matiere.enseignant_id`.
 * - École KLASSCI ({@see KlassciEnseignantsDeLaClasse}) : `matiere_enseignant`, que le miroir écrit, jamais
 *   `classe_matiere.enseignant_id`, qu'il n'écrit pas.
 *
 * Aucune photo n'existe pour un enseignant : le front affiche ses initiales (déclaré, D3).
 */
interface EnseignantsDeLaClasse
{
    /** @return list<array{id: int, nom: string, matieres: list<string>}> par nom, puis id */
    public function de(Classe $classe): array;
}
