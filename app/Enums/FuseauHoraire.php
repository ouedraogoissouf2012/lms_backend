<?php

declare(strict_types=1);

namespace App\Enums;

use DateTimeZone;

/**
 * lms#1936 (décision P10) : le fuseau horaire d'une école, dans une liste FERMÉE. Les écoles du LMS sont en Afrique
 * de l'Ouest et centrale, sans heure d'été : GMT (Abidjan, Dakar, Ouagadougou, Bamako, Conakry, Lomé), le défaut, ou
 * GMT+1 (Cotonou, Niamey, Douala, Libreville, Kinshasa). La valeur est l'identifiant IANA, que PHP et le navigateur
 * lisent tous deux ; les libellés affichés sont ceux du front.
 */
enum FuseauHoraire: string
{
    case Gmt = 'Africa/Abidjan';
    case GmtPlusUn = 'Africa/Lagos';

    public const DEFAUT = self::Gmt;

    public function tz(): DateTimeZone
    {
        return new DateTimeZone($this->value);
    }

    /** Le fuseau écrit en toutes lettres dans un courriel (R6), comme la maquette validée le montre. */
    public function enClair(): string
    {
        return $this === self::GmtPlusUn ? 'heure de Cotonou (GMT+1)' : 'heure d’Abidjan (GMT)';
    }
}
