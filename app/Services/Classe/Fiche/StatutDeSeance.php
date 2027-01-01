<?php

declare(strict_types=1);

namespace App\Services\Classe\Fiche;

use App\Services\Seances\FenetreVisio;
use Carbon\CarbonInterface;

/**
 * frontend_lms#913 (F2) : où en est une séance du programme, pour tout lecteur.
 *
 * - `en_direct` : sa visio est ouverte et encore joignable ({@see FenetreVisio::visioEncoreActive()}), même au-delà
 *   de la fin prévue : un cours qui déborde n'est pas coupé ;
 * - sinon `a_venir` avant son début, `en_cours` jusqu'à sa fin (connue ou estimée), `terminee` ensuite.
 */
enum StatutDeSeance: string
{
    case AVenir = 'a_venir';
    case EnDirect = 'en_direct';
    case EnCours = 'en_cours';
    case Terminee = 'terminee';

    public static function de(SeanceDuProgramme $seance, CarbonInterface $maintenant): self
    {
        if (FenetreVisio::visioEncoreActive($seance->seance->visio_active === true, $seance->seance->visio_started_at, $maintenant)) {
            return self::EnDirect;
        }

        if ($maintenant->lessThan($seance->debut)) {
            return self::AVenir;
        }

        return $maintenant->lessThan($seance->fin) ? self::EnCours : self::Terminee;
    }
}
