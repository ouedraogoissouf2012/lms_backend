<?php

declare(strict_types=1);

namespace App\Services\Rappels\Fiche;

use App\Models\Seance;

/**
 * lms#1936 (R6) : l'identifiant de la séance dans l'adresse de sa fiche (`/seances/{id}` du front), celui de l'ESPACE
 * d'identifiants de l'école (#869) : le volet le choisit, par `RosterAuthorityFactory` seul.
 */
interface IdentifiantDeLaFiche
{
    public function de(Seance $seance): int;
}
