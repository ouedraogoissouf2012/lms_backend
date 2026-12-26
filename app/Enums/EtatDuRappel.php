<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * lms#1936 (R6) — où en est UN rappel de séance (un destinataire, un palier, un début visé).
 *
 *     en_file ──la tâche remet le courriel──▶ envoye
 *             ├─la tâche relit et renonce (MotifDuRappel)──▶ abandonne
 *             └─le relais refuse, dernier essai──▶ echec
 *
 * `envoye` veut dire « remis au service d'envoi », comme pour un lien d'activation (`EtatDeLEnvoi`) : le LMS ne sait
 * pas si le courriel est arrivé, et ne le prétend pas.
 */
enum EtatDuRappel: string
{
    case EnFile = 'en_file';
    case Envoye = 'envoye';
    case Echec = 'echec';
    case Abandonne = 'abandonne';

    /**
     * Les états qui ont pris, ou prendront, un courriel de l'offre du jour : le plafond les compte. Un rappel abandonné
     * n'est jamais parti ; un échec est compté, faute de savoir si le relais l'a décompté.
     *
     * @return list<string>
     */
    public static function auPlafond(): array
    {
        return [self::EnFile->value, self::Envoye->value, self::Echec->value];
    }
}
