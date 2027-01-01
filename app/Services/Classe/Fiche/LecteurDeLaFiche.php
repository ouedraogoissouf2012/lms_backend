<?php

declare(strict_types=1);

namespace App\Services\Classe\Fiche;

/**
 * frontend_lms#913 (F2) : à quel titre un compte lit la fiche d'une classe ({@see AccesALaFicheDeClasse}).
 * Seul l'apprenant y lit ses propres statuts (assiduité, copies, enregistrements ouverts).
 *
 * Un titre de LECTURE, pas un rôle de compte : `formateur` est l'enseignant de CETTE classe, et un enseignant
 * qui n'y enseigne pas n'a aucun titre (403). Les rôles se lisent sur `Role`, jamais ici.
 */
enum LecteurDeLaFiche: string
{
    case Gestion = 'gestion';
    case Formateur = 'formateur';
    case Apprenant = 'apprenant';
}
