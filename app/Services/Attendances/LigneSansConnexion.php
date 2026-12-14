<?php

declare(strict_types=1);

namespace App\Services\Attendances;

use App\Models\ESBTPAttendance;
use App\Models\Seance;
use App\Models\User;

/**
 * La ligne de présence d'un élève qui ne s'est jamais connecté à la visio, pour y poser une marque. UNE règle, lue par
 * l'appel (#1649) et par la consignation des présences calculées (#1885) : statut visio NUL, ni « connecté », ni aucun
 * autre. La ligne n'est pas enregistrée : la marque est posée par l'appelant.
 */
final class LigneSansConnexion
{
    public static function de(Seance $seance, User $eleve): ESBTPAttendance
    {
        return new ESBTPAttendance([
            'seance_id' => $seance->id,
            'user_id' => $eleve->id,
            'institution_id' => $seance->institution_id,
            'nom' => $eleve->name,
            'email' => $eleve->email,
            'status' => null,
        ]);
    }
}
