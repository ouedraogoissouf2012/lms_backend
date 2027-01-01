<?php

declare(strict_types=1);

namespace App\Services\Classe\Fiche;

use App\Enums\AttendanceMark;
use App\Models\User;

/**
 * frontend_lms#913 (F2) : la marque retenue d'un apprenant à des séances. Une école KLASSCI tient ses présences dans
 * KLASSCI, que le LMS ne lit pas (décision Q1 de #1683) : {@see KlassciPresencesDeLEleve} rend `null`, et la fiche ne
 * dit alors ni « suivie » ni « manquée ». Une école du LMS : {@see LocalesPresencesDeLEleve}.
 */
interface PresencesDeLEleve
{
    /**
     * @param  list<int>  $seanceIds  ids locaux
     * @return array<int, AttendanceMark>|null par séance ; `null` si l'école n'a pas de présences lisibles
     */
    public function marques(User $eleve, array $seanceIds): ?array;

    /**
     * frontend_lms#913 (F4a) : la même règle pour les élèves d'une classe, en une requête ; {@see marques()} en est le
     * cas d'un seul élève.
     *
     * @param  list<int>  $eleveIds
     * @param  list<int>  $seanceIds  ids locaux
     * @return array<int, array<int, AttendanceMark>>|null par séance puis par élève ; `null` si l'école n'a pas de
     *                                                     présences lisibles
     */
    public function marquesDesEleves(int $ecole, array $eleveIds, array $seanceIds): ?array;
}
