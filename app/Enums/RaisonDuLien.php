<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * #1883 — pourquoi un lien d'activation part : il choisit le texte du courriel, rien d'autre.
 *
 * - `ouverture_ecole` : le titulaire d'une école que le supradmin vient de valider (#1620) ;
 * - `compte_cree` : un compte créé par l'école, à la main ou par import, ou redemandé (« Renvoyer le lien »,
 *   « Mot de passe oublié » sur un compte en attente).
 */
enum RaisonDuLien: string
{
    case OuvertureDEcole = 'ouverture_ecole';
    case CompteCree = 'compte_cree';
}
