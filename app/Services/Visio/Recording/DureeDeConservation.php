<?php

declare(strict_types=1);

namespace App\Services\Visio\Recording;

use App\Support\Config\LecteurDEntiers;

/**
 * La durée de conservation d'un enregistrement de visio, en jours : UNE source (#1918).
 *
 * `config/recordings.php` (`retention_days`) la fixe. La purge (`recordings:purge`, `SeanceRecordingsPolicy`) et ce
 * que le front affiche (`retention_days` de `SeanceRecording::toRecordingPayload` et de l'état inactif de
 * `RecordingStateCache`) la lisent ici. Avant, l'écran disait 365 en dur, quelle que soit la durée réellement purgée.
 *
 * Statique : le modèle, qui sert la charge utile, ne reçoit pas d'injection. La règle de lecture est celle de la
 * purge ({@see LecteurDEntiers::positif()}) : une valeur absente, nulle, négative ou illisible donne un an.
 */
final class DureeDeConservation
{
    public const JOURS_PAR_DEFAUT = 365;

    public static function jours(): int
    {
        return (new LecteurDEntiers)->positif(config('recordings.retention_days'), self::JOURS_PAR_DEFAUT);
    }
}
