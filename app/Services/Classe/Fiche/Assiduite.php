<?php

declare(strict_types=1);

namespace App\Services\Classe\Fiche;

use App\Enums\AttendanceMark;
use App\Services\Attendances\PresenceRetenue;

/**
 * frontend_lms#913 (F2) : ce que la fiche dit à l'apprenant de sa présence à une séance terminée, depuis la marque
 * retenue ({@see PresenceRetenue}). Décision du user (25/12) : une séance FACULTATIVE à laquelle il n'est pas venu
 * n'est jamais « manquée », elle est `non_suivie`.
 */
enum Assiduite: string
{
    case Suivie = 'suivie';
    case Manquee = 'manquee';
    case NonSuivie = 'non_suivie';
    case Justifiee = 'justifiee';

    public static function depuis(AttendanceMark $marque, bool $facultative): self
    {
        return match ($marque) {
            AttendanceMark::Present, AttendanceMark::Late => self::Suivie,
            AttendanceMark::Excused => self::Justifiee,
            AttendanceMark::Absent => $facultative ? self::NonSuivie : self::Manquee,
        };
    }
}
