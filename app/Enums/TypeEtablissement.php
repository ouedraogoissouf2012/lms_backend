<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Le type d'établissement que déclare une demande d'ouverture d'école (#1976, frontend_lms#865 E01).
 *
 * Liste courte décidée par le user le 01/01/2027. Le libellé affiché appartient à l'écran ; la valeur est le
 * contrat :
 *
 *   - `universite_ou_grande_ecole` : Université ou grande école ;
 *   - `superieur_prive` : Établissement d'enseignement supérieur privé (BTS, licence) ;
 *   - `lycee_ou_college` : Lycée ou collège ;
 *   - `centre_de_formation_professionnelle` : Centre de formation professionnelle ;
 *   - `autre` : Autre (préciser). La précision est alors exigée (`type_etablissement_precision`).
 *
 * Les demandes déposées avant #1976 n'ont pas de type : la colonne reste nulle pour elles, et l'écran du
 * supradmin l'affiche « non renseigné ».
 */
enum TypeEtablissement: string
{
    case UniversiteOuGrandeEcole = 'universite_ou_grande_ecole';
    case SuperieurPrive = 'superieur_prive';
    case LyceeOuCollege = 'lycee_ou_college';
    case CentreDeFormationProfessionnelle = 'centre_de_formation_professionnelle';
    case Autre = 'autre';
}
